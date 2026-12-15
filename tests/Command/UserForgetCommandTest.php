<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Tests\Command;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Silverback\ApiComponentsBundle\Command\UserForgetCommand;
use Silverback\ApiComponentsBundle\Helper\AuditLog\AuditLog;
use Silverback\ApiComponentsBundle\Helper\AuditLog\AuditLogRecord;
use Silverback\ApiComponentsBundle\Repository\User\UserRepository;
use Silverback\ApiComponentsBundle\Tests\Functional\TestBundle\Entity\User;
use Silverback\ApiComponentsBundle\Tests\Helper\Privacy\PersonalDataHarnessTrait;
use Silverback\ApiComponentsBundle\Tests\Security\AttemptCounterDatabase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

#[CoversClass(UserForgetCommand::class)]
final class UserForgetCommandTest extends TestCase
{
    use PersonalDataHarnessTrait;

    protected function setUp(): void
    {
        $this->setUpPersonalData();
        $this->listenForDeletions();
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function identifiers(): iterable
    {
        yield 'username' => ['user'];
        yield 'email address' => ['User@Example.com'];
        yield 'id' => ['id'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('identifiers')]
    public function test_a_live_user_is_deleted_and_forgotten(string $identifier): void
    {
        $user = $this->persistUser();
        $this->writeAudit(AuditLog::SIGN_IN, $user, $user, '192.0.2.1');
        $id = strtolower((string) $user->getId());

        $tester = $this->forget('id' === $identifier ? $id : $identifier);

        self::assertSame(Command::SUCCESS, $tester->getStatusCode());
        self::assertStringContainsString('The user was deleted and forgotten.', $tester->getDisplay());
        self::assertFalse($this->entityManager->getConnection()->fetchOne('SELECT id FROM _acb_user'));
        self::assertSame($this->erasure()->pseudonym($id), $this->auditRows()[0]['actorUsername']);
        self::assertSame(AuditLog::USER_FORGOTTEN, $this->auditRows()[\count($this->auditRows()) - 1]['event']);
    }

    public function test_an_already_deleted_user_is_forgotten_by_id(): void
    {
        $id = '0b5b8a6e-6d6f-4e43-9b1c-6f1f2a3b4c5d';
        $this->auditWriter->write(new AuditLogRecord(AuditLog::SIGN_IN, actorId: $id, actorUsername: 'gone', clientAddress: '192.0.2.1'));
        $this->auditWriter->write(new AuditLogRecord(AuditLog::USER_ENABLED, targetLabel: 'gone'));

        $tester = $this->forget($id);

        self::assertSame(Command::SUCCESS, $tester->getStatusCode());
        self::assertStringContainsString('The user no longer exists', $tester->getDisplay());
        $pseudonym = $this->erasure()->pseudonym($id);
        self::assertSame([$pseudonym, null, $pseudonym], [$this->auditRows()[0]['actorUsername'], $this->auditRows()[0]['clientAddress'], $this->auditRows()[1]['targetLabel']]);
    }

    public function test_an_already_deleted_user_is_forgotten_by_username(): void
    {
        $this->persistUser('someone');
        $this->auditWriter->write(new AuditLogRecord(AuditLog::USER_ENABLED, targetLabel: 'gone'));

        $tester = $this->forget('gone');

        self::assertSame(Command::SUCCESS, $tester->getStatusCode());
        self::assertNotFalse($this->entityManager->getConnection()->fetchOne('SELECT id FROM _acb_user'));
        self::assertSame('forgotten-user', $this->auditRows()[0]['targetLabel']);
    }

    public function test_the_last_super_admin_is_not_forgotten(): void
    {
        $this->persistUser()->setRoles(['ROLE_SUPER_ADMIN']);
        $this->entityManager->flush();

        $tester = $this->forget('user');

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertStringContainsString('This is the last super admin account.', $tester->getDisplay());
        self::assertNotFalse($this->entityManager->getConnection()->fetchOne('SELECT id FROM _acb_user'));
        self::assertNotContains(AuditLog::USER_FORGOTTEN, array_column($this->auditRows(), 'event'));
    }

    private function forget(string $identifier): CommandTester
    {
        $tester = new CommandTester(new UserForgetCommand(new UserRepository(AttemptCounterDatabase::registry($this->entityManager), User::class, 3600, 3600), $this->entityManager, User::class, $this->deleter(), $this->erasure(), $this->auditLog));
        $tester->execute(['user' => $identifier]);

        return $tester;
    }
}
