<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Tests\TwoFactor;

use Doctrine\ORM\Events;
use Doctrine\ORM\NonUniqueResultException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Silverback\ApiComponentsBundle\Command\UserResetTwoFactorCommand;
use Silverback\ApiComponentsBundle\Helper\User\UserMailer;
use Silverback\ApiComponentsBundle\Repository\User\UserRepositoryInterface;
use Silverback\ApiComponentsBundle\Security\AdminRoles;
use Silverback\ApiComponentsBundle\Security\Voter\UserManagementVoter;
use Silverback\ApiComponentsBundle\TwoFactor\Action\ResetAction;
use Silverback\ApiComponentsBundle\TwoFactor\EventListener\PasswordChangeListener;
use Silverback\ApiComponentsBundle\TwoFactor\TwoFactorReset;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;

#[CoversClass(TwoFactorReset::class)]
#[CoversClass(ResetAction::class)]
#[CoversClass(UserResetTwoFactorCommand::class)]
#[CoversClass(PasswordChangeListener::class)]
final class ResetFlowTest extends TestCase
{
    use TwoFactorHarnessTrait;

    /** @var list<array{mixed, string, array<string, mixed>}> */
    private array $logs = [];
    /** @var list<string> */
    private array $emailed = [];

    protected function setUp(): void
    {
        $this->setUpTwoFactor();
    }

    public function test_a_reset_turns_two_factor_off_expires_every_session_logs_and_emails(): void
    {
        [$user] = $this->enrolledUser();
        $stamp = $user->getTwoFactorStamp();

        $this->reset()->reset($user, 'admin');

        $stored = $this->entityManager->find($user::class, $user->getId());
        self::assertFalse($stored->isTwoFactorEnabled());
        self::assertSame(0, $this->store->recoveryCodeCount($stored));
        self::assertGreaterThan($stamp, $stored->getTwoFactorStamp());
        self::assertSame(['user'], $this->expiredSessions);
        self::assertSame([['notice', 'Two-factor sign-in was reset for {username} by {by}.', ['username' => 'user', 'by' => 'admin']]], $this->logs);
        self::assertSame(['user'], $this->emailed);
    }

    public function test_the_reset_endpoint_needs_a_user_admin_who_can_manage_the_user(): void
    {
        [$user] = $this->enrolledUser();
        $id = (string) $user->getId();
        $admin = $this->persistUser('admin');

        self::assertSame(401, $this->action(true, true)($id)->getStatusCode());
        $this->signInWithSession($admin);
        $notAdmin = $this->action(false, true)($id);
        self::assertSame(['403', 'user_admin_required'], [(string) $notAdmin->getStatusCode(), self::body($notAdmin)['reason']]);
        self::assertSame(404, $this->action(true, true)('0198c1f0-0000-7000-8000-000000000000')->getStatusCode());
        $cannot = $this->action(true, false)($id);
        self::assertSame(['403', 'cannot_manage_user'], [(string) $cannot->getStatusCode(), self::body($cannot)['reason']]);
        self::assertSame([], $this->emailed);

        self::assertSame(204, $this->action(true, true)($id)->getStatusCode());
        self::assertSame('admin', $this->logs[0][2]['by']);
    }

    public function test_the_reset_endpoint_also_reaches_a_disabled_user(): void
    {
        [$user] = $this->enrolledUser();
        $user->setEnabled(false);
        $this->entityManager->flush();
        $this->signInWithSession($this->persistUser('admin'));

        self::assertSame(204, $this->action(true, true)((string) $user->getId())->getStatusCode());
    }

    public function test_the_command_resets_by_username_only(): void
    {
        [$user] = $this->enrolledUser();
        $users = $this->createStub(UserRepositoryInterface::class);
        $users->method('loadUserByIdentifier')->willReturnCallback(static fn (string $identifier) => match ($identifier) {
            ' USER ', 'user@example.com' => $user,
            'twice' => throw new NonUniqueResultException(),
            default => null,
        });
        $tester = new CommandTester(new UserResetTwoFactorCommand($users, $this->reset()));

        self::assertSame(Command::FAILURE, $tester->execute(['username' => 'nobody']));
        self::assertStringContainsString('No user has the username "nobody".', $tester->getDisplay());
        self::assertSame(Command::FAILURE, $tester->execute(['username' => 'twice']));
        self::assertSame(Command::FAILURE, $tester->execute(['username' => 'user@example.com']));
        self::assertSame([], $this->emailed);
        self::assertSame(Command::SUCCESS, $tester->execute(['username' => ' USER ']));
        self::assertStringContainsString('Two-factor sign-in was reset for "user".', $tester->getDisplay());
        self::assertSame('the console', $this->logs[0][2]['by']);
    }

    public function test_a_password_change_bumps_the_stamp_and_nothing_else_does(): void
    {
        $this->entityManager->getEventManager()->addEventListener([Events::onFlush], new PasswordChangeListener());
        $user = $this->persistUser();
        $stamp = $user->getTwoFactorStamp();

        $user->setUsername('renamed');
        $this->entityManager->flush();
        self::assertSame($stamp, $this->reloadedStamp($user));

        $user = $this->entityManager->find($user::class, $user->getId());
        $user->setPassword('new-hash');
        $this->entityManager->flush();
        self::assertSame($stamp + 1, $this->reloadedStamp($user));
    }

    private function reloadedStamp(\Silverback\ApiComponentsBundle\Entity\User\AbstractUser $user): int
    {
        $this->entityManager->clear();

        return $this->entityManager->find($user::class, $user->getId())->getTwoFactorStamp();
    }

    private function action(bool $isUserAdmin, bool $canManage): ResetAction
    {
        $authorization = $this->createStub(AuthorizationCheckerInterface::class);
        $authorization->method('isGranted')->willReturnCallback(static fn (string $attribute): bool => match ($attribute) {
            AdminRoles::USER_ADMIN => $isUserAdmin,
            UserManagementVoter::MANAGE_USER => $canManage,
        });

        return new ResetAction($this->requests, $authorization, $this->reset());
    }

    private function reset(): TwoFactorReset
    {
        $mailer = $this->createStub(UserMailer::class);
        $mailer->method('sendTwoFactorResetEmail')->willReturnCallback(function ($user): bool {
            $this->emailed[] = $user->getUsername();

            return true;
        });
        $logger = new class($this->logs) extends AbstractLogger {
            /** @param list<array{mixed, string, array<string, mixed>}> $records */
            public function __construct(private array &$records)
            {
            }

            public function log($level, \Stringable|string $message, array $context = []): void
            {
                $this->records[] = [$level, (string) $message, $context];
            }
        };

        return new TwoFactorReset($this->store, $this->sessions, $mailer, $this->codeLimiter, $logger);
    }
}
