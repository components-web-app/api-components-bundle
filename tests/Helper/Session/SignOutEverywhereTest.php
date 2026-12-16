<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Tests\Helper\Session;

use PHPUnit\Framework\TestCase;
use Silverback\ApiComponentsBundle\Helper\AuditLog\AuditLog;
use Silverback\ApiComponentsBundle\Helper\Session\SignOutEverywhere;
use Silverback\ApiComponentsBundle\Helper\TwoFactor\SecretBox;
use Silverback\ApiComponentsBundle\Helper\TwoFactor\TwoFactorStore;
use Silverback\ApiComponentsBundle\Mcp\SignIn\AllowedHosts;
use Silverback\ApiComponentsBundle\Mcp\SignIn\Connections;
use Silverback\ApiComponentsBundle\Mcp\SignIn\Entity\AssistantConnection;
use Silverback\ApiComponentsBundle\Mcp\SignIn\SignInUrls;
use Silverback\ApiComponentsBundle\Repository\TwoFactor\TwoFactorPasskeyRepository;
use Silverback\ApiComponentsBundle\Repository\TwoFactor\TwoFactorRecoveryCodeRepository;
use Silverback\ApiComponentsBundle\Security\AdminRoles;
use Silverback\ApiComponentsBundle\Security\UserChecker;
use Silverback\ApiComponentsBundle\Tests\Functional\TestBundle\Entity\User;
use Silverback\ApiComponentsBundle\Tests\Security\AttemptCounterDatabase;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\Role\RoleHierarchy;

final class SignOutEverywhereTest extends TestCase
{
    use SessionDatabaseTrait;

    protected function setUp(): void
    {
        $this->setUpSessionDatabase();
    }

    public function test_every_session_assistant_and_two_factor_proof_of_the_user_ends_and_it_is_recorded(): void
    {
        $user = $this->persistUser('editor', ['ROLE_CMS_ADMIN']);
        $other = $this->persistUser('other', ['ROLE_CMS_ADMIN']);
        $this->persistRefreshToken($user, 'one');
        $this->persistRefreshToken($user, 'two');
        $this->persistRefreshToken($other, 'others');
        $this->persistConnection($user);
        $this->persistConnection($other);
        $stamp = $user->getTwoFactorStamp();

        $this->signOutEverywhere(true)->signOut($user);

        self::assertSame(['one' => true, 'others' => false, 'two' => true], array_map(static fn (array $session): bool => $session['expired'], $this->sessions()));
        self::assertSame([(string) $other->getId()], array_map('strval', $this->entityManager->getConnection()->fetchFirstColumn('SELECT user_id FROM _acb_assistant_connection')));
        $this->entityManager->clear();
        self::assertSame($stamp + 1, $this->entityManager->find(User::class, $user->getId())?->getTwoFactorStamp());
        self::assertSame(
            [[AuditLog::ASSISTANT_DISCONNECTED, Connections::REASON_SIGNED_OUT_EVERYWHERE], [AuditLog::SIGN_OUT_EVERYWHERE, null]],
            array_map(static fn (array $row): array => [$row['event'], $row['reason']], $this->auditRows()),
        );
    }

    public function test_without_assistants_sessions_and_two_factor_proof_still_end(): void
    {
        $user = $this->persistUser('editor');
        $this->persistRefreshToken($user, 'one');

        $this->signOutEverywhere(false)->signOut($user);

        self::assertTrue($this->sessions()['one']['expired']);
        self::assertSame([[AuditLog::SIGN_OUT_EVERYWHERE, AuditLog::SUCCESS, '/users/' . $user->getId()]], array_map(static fn (array $row): array => [$row['event'], $row['outcome'], $row['target_iri']], $this->auditRows()));
    }

    private function signOutEverywhere(bool $withAssistants): SignOutEverywhere
    {
        $connections = $withAssistants ? new Connections(
            $this->entityManager,
            $this->clock,
            new AllowedHosts($this->entityManager, ['claude.ai']),
            new UserChecker(),
            new RoleHierarchy(AdminRoles::HIERARCHY),
            new SignInUrls($this->createStub(UrlGeneratorInterface::class), 'https://api.example.com', 'https://www.example.com', '/_cwa/connect'),
            $this->auditLog,
        ) : null;

        return new SignOutEverywhere($this->storage, new TwoFactorStore($this->entityManager, new TwoFactorRecoveryCodeRepository(AttemptCounterDatabase::registry($this->entityManager)), new TwoFactorPasskeyRepository(AttemptCounterDatabase::registry($this->entityManager)), new SecretBox(bin2hex(random_bytes(16))), $this->clock, bin2hex(random_bytes(16))), $this->auditLog, $connections);
    }

    private function persistConnection(User $user): void
    {
        $this->entityManager->persist(new AssistantConnection($user, 'Claude', 'claude.ai', 'claude.ai', 'https://claude.ai/callback', 'https://api.example.com/_api/mcp', $this->clock->now()));
        $this->entityManager->flush();
    }
}
