<?php

/*
 * This file is part of the CWA API Bundle
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Cwa\ApiBundle\Tests\Helper\AuditLog;

use Cwa\ApiBundle\Helper\AuditLog\AuditLogCsv;
use Cwa\ApiBundle\Helper\AuditLog\AuditLogFilters;
use Cwa\ApiBundle\Helper\AuditLog\AuditLogRecord;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class AuditLogCsvTest extends TestCase
{
    use AuditLogDatabaseTrait;

    private const string ALICE = '0a5c2f2e-7f39-4a8f-9d36-1d8a2b6e2c11';
    private const string HEADINGS = "\u{FEFF}id,createdAt,event,outcome,reason,source,actor,actorIri,assistant,targetType,target,targetIri,clientAddress,userAgent,impersonatedBy,attemptFingerprint\r\n";

    protected function setUp(): void
    {
        $this->setUpAuditLogDatabase();
    }

    public function test_each_entry_is_a_row_newest_first_with_a_cell_for_every_field(): void
    {
        $this->writer()->write(new AuditLogRecord('sign_out'));
        $this->clock->modify('+1 second');
        $this->writer()->write(new AuditLogRecord('user_deleted', 'failure', 'why', self::ALICE, 'Zoë', 'a1', 'Claude', '/users/' . self::ALICE, 'User', '2001:db8::1', 'Firefox, "new"', 'ffff', 'bob', 'user', null, self::ALICE, 'carol'));
        [$first, $second] = array_column($this->rows(), 'id');

        $file = new AuditLogCsv($this->reader())->create(new AuditLogFilters());

        self::assertSame(
            self::HEADINGS
            . $second . ',2026-12-01T12:00:01+00:00,user_deleted,failure,why,user,Zoë,/users/' . self::ALICE . ',Claude,User,bob,/users/' . self::ALICE . ",2001:db8::1,\"Firefox, \"\"new\"\"\",carol,ffff\r\n"
            . $first . ",2026-12-01T12:00:00+00:00,sign_out,success,,anonymous,,,,,,,,,,\r\n",
            $file->content,
        );
        self::assertSame([2, false], [$file->count, $file->isTruncated]);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function provideCells(): iterable
    {
        foreach (['=1+1', '+1', '-1', '@SUM(A1)', "\t=1", "\r=1", "\n=1", '＝1', '＋1', '－1', '＠1'] as $value) {
            yield json_encode($value, \JSON_THROW_ON_ERROR) => [$value, "'" . $value];
        }
        yield 'a sign that is not first' => ['a=1', 'a=1'];
        yield 'a backslash before a quote' => ['a\\",=1', 'a\\",=1'];
    }

    #[DataProvider('provideCells')]
    public function test_a_cell_a_spreadsheet_would_run_starts_with_an_apostrophe(string $userAgent, string $cell): void
    {
        $this->writer()->write(new AuditLogRecord('sign_in', userAgent: $userAgent));

        $rows = self::parse(new AuditLogCsv($this->reader())->create(new AuditLogFilters())->content);

        self::assertCount(2, $rows);
        self::assertSame($cell, $rows[1][13]);
    }

    public function test_a_file_over_the_limit_holds_the_newest_and_says_so_in_its_last_row(): void
    {
        foreach (['sign_in', 'sign_out', 'step_up'] as $event) {
            $this->writer()->write(new AuditLogRecord($event));
            $this->clock->modify('+1 second');
        }

        $cut = new AuditLogCsv($this->reader(), 2)->create(new AuditLogFilters());
        $whole = new AuditLogCsv($this->reader(), 3)->create(new AuditLogFilters());

        self::assertSame([2, true], [$cut->count, $cut->isTruncated]);
        self::assertSame(['event', 'step_up', 'sign_out', null], array_map(static fn (array $row): ?string => $row[2] ?? null, self::parse($cut->content)));
        self::assertStringEndsWith("\"Cut short: only the newest 2 entries are in this file. Use the filters to export the others.\"\r\n", $cut->content);
        self::assertSame([3, false], [$whole->count, $whole->isTruncated]);
        self::assertCount(4, self::parse($whole->content));
    }

    public function test_only_the_matching_entries_are_in_the_file(): void
    {
        $this->write('sign_in');
        $this->write('sign_out');

        $file = new AuditLogCsv($this->reader())->create(new AuditLogFilters(['event' => ['sign_out']]));

        self::assertSame(['event', 'sign_out'], array_column(self::parse($file->content), 2));
        self::assertSame([self::HEADINGS, 0, false], array_values((array) new AuditLogCsv($this->reader())->create(new AuditLogFilters(['event' => ['step_up']]))));
    }

    /**
     * @return list<list<?string>>
     */
    private static function parse(string $content): array
    {
        $file = tmpfile();
        fwrite($file, $content);
        rewind($file);
        $rows = [];
        while (false !== $row = fgetcsv($file, null, ',', '"', '')) {
            $rows[] = $row;
        }
        fclose($file);

        return $rows;
    }
}
