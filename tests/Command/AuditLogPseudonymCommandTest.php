<?php

/*
 * This file is part of the CWA API Bundle
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Cwa\ApiBundle\Tests\Command;

use Cwa\ApiBundle\Command\AuditLogPseudonymCommand;
use Cwa\ApiBundle\Helper\AuditLog\AuditLog;
use Cwa\ApiBundle\Helper\AuditLog\AuditLogRecord;
use Cwa\ApiBundle\Helper\Privacy\UserErasure;
use Cwa\ApiBundle\Tests\Helper\Privacy\PersonalDataHarnessTrait;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

#[CoversClass(AuditLogPseudonymCommand::class)]
#[CoversClass(UserErasure::class)]
final class AuditLogPseudonymCommandTest extends TestCase
{
    use PersonalDataHarnessTrait;

    private const string ID = '0b5b8a6e-6d6f-4e43-9b1c-6f1f2a3b4c5d';

    protected function setUp(): void
    {
        $this->setUpPersonalData();
    }

    public function test_it_prints_the_label_a_deleted_user_is_given_whatever_the_case_of_the_id(): void
    {
        $tester = $this->runCommand([' ' . strtoupper(self::ID) . ' ']);

        self::assertSame(Command::SUCCESS, $tester->getStatusCode());
        self::assertSame($this->erasure()->pseudonym(self::ID) . "\n", $tester->getDisplay());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function notIds(): iterable
    {
        yield 'a username' => ['alice'];
        yield 'an empty string' => [''];
        yield 'a uuid with a character missing' => [substr(self::ID, 1)];
    }

    #[DataProvider('notIds')]
    public function test_an_identifier_that_is_not_a_user_id_exits_2_and_prints_no_label(string $identifier): void
    {
        $tester = $this->runCommand([$identifier]);

        self::assertSame(Command::INVALID, $tester->getStatusCode());
        self::assertStringContainsString('is not a user id', $tester->getDisplay());
        self::assertStringNotContainsString(UserErasure::PSEUDONYM_PREFIX, $tester->getDisplay());
    }

    public function test_with_entries_it_counts_the_audit_and_change_history_entries_carrying_the_label(): void
    {
        $label = $this->erasure()->pseudonym(self::ID);
        $this->auditWriter->write(new AuditLogRecord(AuditLog::SIGN_IN, actorUsername: $label));
        $this->auditWriter->write(new AuditLogRecord(AuditLog::USER_ENABLED, actorUsername: 'admin', targetLabel: $label));
        $this->auditWriter->write(new AuditLogRecord(AuditLog::USER_DISABLED, actorUsername: 'bob', impersonatorUsername: $label));
        $this->auditWriter->write(new AuditLogRecord(AuditLog::USER_ROLES_CHANGED, actorUsername: $label, targetLabel: $label));
        $this->auditWriter->write(new AuditLogRecord(AuditLog::SIGN_IN, actorUsername: 'someone-else'));
        $mine = $this->persistChange($this->persistUser('other'), '/page/1', 1);
        $mine->username = $label;
        $other = $this->persistChange($this->persistUser('another'), '/page/2', 2);
        $this->persistContribution($this->persistUser('third'), $other)->username = $label;
        $this->persistContribution($this->persistUser('fourth'), $other);
        $this->entityManager->flush();
        $before = [$this->auditRows(), $this->entityManager->getConnection()->fetchAllAssociative('SELECT * FROM _acb_change_history_entry')];

        $tester = $this->runCommand([self::ID, '--entries' => true]);

        self::assertSame(Command::SUCCESS, $tester->getStatusCode());
        self::assertSame($label . "\nAudit log entries: 4\nChange history entries: 1\nChange history contributions: 1\n", $tester->getDisplay());
        self::assertSame($before, [$this->auditRows(), $this->entityManager->getConnection()->fetchAllAssociative('SELECT * FROM _acb_change_history_entry')]);
    }

    public function test_with_the_change_history_off_it_says_so_rather_than_counting(): void
    {
        $tester = new CommandTester(new AuditLogPseudonymCommand($this->erasure(changeHistoryEnabled: false)));
        $tester->execute(['id' => self::ID, '--entries' => true]);

        self::assertSame($this->erasure()->pseudonym(self::ID) . "\nAudit log entries: 0\nChange history entries: off\nChange history contributions: off\n", $tester->getDisplay());
    }

    /**
     * @param array<int|string, mixed> $input
     */
    private function runCommand(array $input): CommandTester
    {
        $tester = new CommandTester(new AuditLogPseudonymCommand($this->erasure()));
        $arguments = ['id' => $input[0]];
        unset($input[0]);
        $tester->execute([...$arguments, ...$input]);

        return $tester;
    }
}
