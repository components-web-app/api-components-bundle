<?php

/*
 * This file is part of the CWA API Bundle
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Cwa\ApiBundle\Tests\Helper\ChangeHistory;

use Cwa\ApiBundle\ChangeHistory\Entity\ChangeHistoryContributor;
use Cwa\ApiBundle\ChangeHistory\Entity\ChangeHistoryEntry;
use Cwa\ApiBundle\Helper\ChangeHistory\ChangeHistoryRecorder;
use Cwa\ApiBundle\Helper\ChangeHistory\ChangeHistoryWriter;
use Cwa\ApiBundle\Tests\Functional\TestBundle\Entity\User;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\DBAL\Schema\Index;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;

final class ChangeHistoryWriterTest extends TestCase
{
    use ChangeHistoryDatabaseTrait;

    private const array ADMIN = ['userId' => null, 'username' => 'admin', 'agentId' => null, 'agentName' => null];

    protected function setUp(): void
    {
        $this->setUpChangeHistoryDatabase();
    }

    public function test_each_change_is_one_row_naming_who_made_it(): void
    {
        $user = $this->user('editor');
        $author = ['userId' => (string) $user->getId(), 'username' => 'editor', 'agentId' => 'connection-1', 'agentName' => str_repeat('a', 120)];

        $this->writer()->write([self::change('/a', ChangeHistoryRecorder::UPDATE, ['x' => 1], ['x' => 2]), self::change('/b', ChangeHistoryRecorder::DELETE, null, null, 'B')], $author, true);

        $rows = $this->rows();
        self::assertSame(
            [
                ['/a', 'update', null, 'editor', strtolower((string) $user->getId()), 'connection-1', str_repeat('a', 100), '{"x":1}', '{"x":2}', 1, '2026-12-01 12:00:00', '2026-12-01 12:00:00', 'App\Component'],
                ['/b', 'delete', 'B', 'editor', strtolower((string) $user->getId()), 'connection-1', str_repeat('a', 100), null, null, 1, '2026-12-01 12:00:00', '2026-12-01 12:00:00', 'App\Component'],
            ],
            array_map(static fn (array $row): array => [$row['resource_iri'], $row['kind'], $row['label'], $row['username'], strtolower((string) $row['user_id']), $row['agent_id'], $row['agent_name'], $row['before_data'], $row['after_data'], (int) $row['change_count'], $row['created_at'], $row['modified_at'], $row['resource_class']], $rows),
        );
        self::assertLessThan((int) $rows[1]['sequence'], (int) $rows[0]['sequence']);
    }

    public function test_an_update_by_the_same_person_within_fifteen_minutes_keeps_the_first_before_and_the_last_after(): void
    {
        $this->writer()->write([self::change('/a', ChangeHistoryRecorder::UPDATE, ['x' => 1, 'y' => 1], ['x' => 2, 'y' => 2])], self::ADMIN, true);
        $this->clock->modify('+15 minutes');

        $this->writer()->write([self::change('/a', ChangeHistoryRecorder::UPDATE, ['x' => 2, 'z' => 1], ['x' => 3, 'z' => 2])], self::ADMIN, true);

        $rows = $this->rows();
        self::assertCount(1, $rows);
        self::assertSame([['x' => 1, 'y' => 1, 'z' => 1], ['x' => 3, 'y' => 2, 'z' => 2], 2, '2026-12-01 12:00:00', '2026-12-01 12:15:00'], [json_decode($rows[0]['before_data'], true), json_decode($rows[0]['after_data'], true), (int) $rows[0]['change_count'], $rows[0]['created_at'], $rows[0]['modified_at']]);
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string, string, bool}>
     */
    public static function separateEntries(): iterable
    {
        yield 'another person' => [['username' => 'someone'], '+1 minute', ChangeHistoryRecorder::UPDATE, true];
        yield 'the same person with an assistant' => [['agentId' => 'connection-1', 'agentName' => 'Claude'], '+1 minute', ChangeHistoryRecorder::UPDATE, true];
        yield 'more than fifteen minutes later' => [[], '+15 minutes +1 second', ChangeHistoryRecorder::UPDATE, true];
        yield 'a publish' => [[], '+1 minute', ChangeHistoryRecorder::PUBLISH, true];
        yield 'a change recorded separately' => [[], '+1 minute', ChangeHistoryRecorder::UPDATE, false];
        yield 'a restore' => [[], '+1 minute', ChangeHistoryRecorder::RESTORE, true];
    }

    /**
     * @param array<string, mixed> $author
     */
    #[DataProvider('separateEntries')]
    public function test_a_change_that_is_not_the_same_persons_next_edit_starts_a_new_entry(array $author, string $later, string $kind, bool $merge): void
    {
        $this->writer()->write([self::change('/a', ChangeHistoryRecorder::UPDATE, ['x' => 1], ['x' => 2])], self::ADMIN, true);
        $this->clock->modify($later);

        $this->writer()->write([self::change('/a', $kind, ['x' => 2], ['x' => 3])], $author + self::ADMIN, $merge);

        self::assertSame([1, 1], array_map(static fn (array $row): int => (int) $row['change_count'], $this->rows()));
    }

    public function test_an_update_of_another_item_at_the_same_address_starts_a_new_entry_naming_its_item(): void
    {
        $this->writer()->write([['resourceId' => 'first-id'] + self::change('/a', ChangeHistoryRecorder::UPDATE, ['x' => 1], ['x' => 2])], self::ADMIN, true);
        $this->writer()->write([['resourceId' => 'second-id'] + self::change('/a', ChangeHistoryRecorder::UPDATE, ['x' => 1], ['x' => 3])], self::ADMIN, true);
        $this->writer()->write([['resourceId' => 'second-id'] + self::change('/a', ChangeHistoryRecorder::UPDATE, ['x' => 3], ['x' => 4])], self::ADMIN, true);

        self::assertSame([['first-id', '{"x":2}'], ['second-id', '{"x":4}']], array_map(static fn (array $row): array => [$row['resource_id'], $row['after_data']], $this->rows()));
    }

    public function test_the_first_update_of_a_new_draft_starts_a_new_entry_and_its_next_update_merges_into_it(): void
    {
        $this->writer()->write([self::change('/a', ChangeHistoryRecorder::UPDATE, ['x' => 1], ['x' => 2])], self::ADMIN, true);
        $this->writer()->write([['newDraft' => true] + self::change('/a', ChangeHistoryRecorder::UPDATE, ['x' => 1], ['x' => 3])], self::ADMIN, true);
        $this->writer()->write([self::change('/a', ChangeHistoryRecorder::UPDATE, ['x' => 3], ['x' => 4])], self::ADMIN, true);

        self::assertSame([['{"x":2}', 1], ['{"x":4}', 2]], array_map(static fn (array $row): array => [$row['after_data'], (int) $row['change_count']], $this->rows()));
    }

    public function test_an_update_after_a_publish_starts_a_new_entry(): void
    {
        $this->writer()->write([self::change('/a', ChangeHistoryRecorder::PUBLISH, ['x' => 1], ['x' => 2])], self::ADMIN, true);
        $this->writer()->write([self::change('/a', ChangeHistoryRecorder::UPDATE, ['x' => 2], ['x' => 3])], self::ADMIN, true);
        $this->writer()->write([self::change('/b', ChangeHistoryRecorder::UPDATE, ['x' => 2], ['x' => 3])], self::ADMIN, true);

        self::assertSame(['publish', 'update', 'update'], array_column($this->rows(), 'kind'));
    }

    public function test_an_update_merges_into_the_entry_with_the_highest_id_of_those_written_in_the_same_microsecond(): void
    {
        $this->writer()->write([self::change('/a', ChangeHistoryRecorder::UPDATE, ['x' => 1], ['x' => 2]), self::change('/a', ChangeHistoryRecorder::PUBLISH, ['x' => 2], ['x' => 3])], self::ADMIN, false);
        [$update, $publish] = $this->writeInOneMicrosecondWithIdsInReverse();

        $this->writer()->write([self::change('/a', ChangeHistoryRecorder::UPDATE, ['x' => 3], ['x' => 4])], self::ADMIN, true);

        self::assertSame([[$publish, 'publish', '{"x":3}', 1], [$update, 'update', '{"x":4}', 2]], array_map(static fn (array $row): array => [$row['id'], $row['kind'], $row['after_data'], (int) $row['change_count']], $this->rows()));
    }

    public function test_an_update_after_a_restore_starts_a_new_entry(): void
    {
        $this->writer()->write([['restoredFrom' => ['id' => 'x', 'createdAt' => 'y']] + self::change('/a', ChangeHistoryRecorder::RESTORE, ['x' => 1], ['x' => 2])], self::ADMIN, true);
        $this->writer()->write([self::change('/a', ChangeHistoryRecorder::UPDATE, ['x' => 2], ['x' => 3])], self::ADMIN, true);

        self::assertSame([['restore', '{"id":"x","createdAt":"y"}'], ['update', null]], array_map(static fn (array $row): array => [$row['kind'], null === $row['restored_from'] ? null : json_encode(json_decode((string) $row['restored_from'], true))], $this->rows()));
    }

    public function test_the_same_signed_in_user_is_matched_by_id_whatever_their_username(): void
    {
        $user = $this->user('before');
        $this->writer()->write([self::change('/a', ChangeHistoryRecorder::UPDATE, ['x' => 1], ['x' => 2])], ['userId' => strtoupper((string) $user->getId()), 'username' => 'before'] + self::ADMIN, true);
        $this->writer()->write([self::change('/a', ChangeHistoryRecorder::UPDATE, ['x' => 2], ['x' => 3])], ['userId' => (string) $user->getId(), 'username' => 'after'] + self::ADMIN, true);
        $this->writer()->write([self::change('/a', ChangeHistoryRecorder::UPDATE, ['x' => 3], ['x' => 4])], self::ADMIN, true);

        self::assertSame([2, 1], array_map(static fn (array $row): int => (int) $row['change_count'], $this->rows()));
    }

    public function test_the_contributors_of_a_save_are_stored_with_its_entry(): void
    {
        $bea = $this->user('bea');
        $cal = $this->user('cal');

        $this->writer()->write([self::change('/a', ChangeHistoryRecorder::UPDATE, ['x' => 1], ['x' => 2]), self::change('/b', ChangeHistoryRecorder::UPDATE, ['x' => 1], ['x' => 2])], self::ADMIN + ['contributors' => [['id' => (string) $cal->getId(), 'username' => 'cal'], ['id' => (string) $bea->getId(), 'username' => 'bea']]], true);

        self::assertSame([['/a', 'bea'], ['/a', 'cal'], ['/b', 'bea'], ['/b', 'cal']], $this->contributions());
    }

    public function test_a_merged_save_adds_only_the_contributors_its_entry_does_not_hold(): void
    {
        $bea = $this->user('bea');
        $cal = $this->user('cal');
        $dee = $this->user('dee');

        $this->writer()->write([self::change('/a', ChangeHistoryRecorder::UPDATE, ['x' => 1], ['x' => 2])], self::ADMIN + ['contributors' => [['id' => (string) $bea->getId(), 'username' => 'bea'], ['id' => (string) $cal->getId(), 'username' => 'cal']]], true);
        $this->writer()->write([self::change('/a', ChangeHistoryRecorder::UPDATE, ['x' => 2], ['x' => 3])], self::ADMIN + ['contributors' => [['id' => strtoupper((string) $cal->getId()), 'username' => 'cal'], ['id' => (string) $dee->getId(), 'username' => 'dee']]], true);
        $this->writer()->write([self::change('/a', ChangeHistoryRecorder::UPDATE, ['x' => 3], ['x' => 4])], self::ADMIN, true);

        self::assertCount(1, $this->rows());
        self::assertSame([['/a', 'bea'], ['/a', 'cal'], ['/a', 'dee']], $this->contributions());
    }

    public function test_a_save_with_no_contributors_stores_none(): void
    {
        $this->writer()->write([self::change('/a', ChangeHistoryRecorder::UPDATE, ['x' => 1], ['x' => 2])], self::ADMIN + ['contributors' => []], true);

        self::assertSame([], $this->contributions());
    }

    public function test_a_contribution_keeps_its_username_when_the_user_is_deleted_and_goes_with_its_entry(): void
    {
        $bea = $this->user('bea');
        $this->writer()->write([self::change('/a', ChangeHistoryRecorder::UPDATE, ['x' => 1], ['x' => 2])], self::ADMIN + ['contributors' => [['id' => (string) $bea->getId(), 'username' => 'bea']]], true);
        $connection = $this->entityManager->getConnection();
        if ($connection->getDatabasePlatform() instanceof SQLitePlatform) {
            $connection->executeStatement('PRAGMA foreign_keys = ON');
        }

        $connection->executeStatement('DELETE FROM ' . $this->entityManager->getClassMetadata(User::class)->getTableName() . ' WHERE username = ?', ['bea']);
        self::assertSame([[null, 'bea']], array_map(static fn (array $row): array => [$row['user_id'], $row['username']], $connection->fetchAllAssociative('SELECT user_id, username FROM _acb_change_history_contributor')));

        $connection->executeStatement('DELETE FROM _acb_change_history_entry');
        self::assertSame(0, (int) $connection->fetchOne('SELECT COUNT(*) FROM _acb_change_history_contributor'));
    }

    public function test_the_contributor_table_names_its_columns_and_its_join_targets(): void
    {
        [$connection, $table, $columns] = $this->contributorRepository()->table();

        self::assertInstanceOf(Connection::class, $connection);
        self::assertSame('_acb_change_history_contributor', $table);
        self::assertSame(['id' => 'id', 'entry' => 'entry_id', 'user' => 'user_id', 'username' => 'username'], $columns);
        self::assertSame(User::class, $this->entityManager->getClassMetadata(ChangeHistoryContributor::class)->getAssociationTargetClass('user'));
    }

    public function test_a_failed_write_is_logged_and_never_thrown(): void
    {
        $this->entityManager->getConnection()->executeStatement('DROP TABLE _acb_change_history_contributor');
        $this->entityManager->getConnection()->executeStatement('DROP TABLE _acb_change_history_entry');
        $logger = new class extends AbstractLogger {
            /** @var list<string> */
            public array $records = [];

            public function log($level, string|\Stringable $message, array $context = []): void
            {
                $this->records[] = $level . ' ' . $message;
            }
        };

        new ChangeHistoryWriter($this->repository(), $this->contributorRepository(), $this->clock, $logger)->write([self::change('/a', ChangeHistoryRecorder::UPDATE, [], [])], self::ADMIN, true);

        self::assertSame(['error The change history could not be written: {message}'], $logger->records);
    }

    public function test_the_table_names_every_column_and_the_users_join_column(): void
    {
        [$connection, $table, $columns] = $this->repository()->table();

        self::assertInstanceOf(Connection::class, $connection);
        self::assertSame('_acb_change_history_entry', $table);
        self::assertSame(['resourceIri' => 'resource_iri', 'resourceId' => 'resource_id', 'resourceClass' => 'resource_class', 'kind' => 'kind', 'label' => 'label', 'username' => 'username', 'agentId' => 'agent_id', 'agentName' => 'agent_name', 'before' => 'before_data', 'after' => 'after_data', 'restoredFrom' => 'restored_from', 'changeCount' => 'change_count', 'sequence' => 'sequence', 'createdAt' => 'created_at', 'modifiedAt' => 'modified_at', 'id' => 'id', 'user' => 'user_id'], $columns);
        self::assertSame(User::class, $this->entityManager->getClassMetadata(ChangeHistoryEntry::class)->getAssociationTargetClass('user'));
        self::assertContains(['resource_class'], array_map(static fn (Index $index): array => $index->getColumns(), $connection->createSchemaManager()->listTableIndexes($table)));
    }

    /**
     * @param array<string, mixed>|null $before
     * @param array<string, mixed>|null $after
     *
     * @return array{resourceIri: string, resourceClass: string, kind: string, label: ?string, before: ?array<string, mixed>, after: ?array<string, mixed>}
     */
    private static function change(string $iri, string $kind, ?array $before, ?array $after, ?string $label = null): array
    {
        return ['resourceIri' => $iri, 'resourceClass' => 'App\Component', 'kind' => $kind, 'label' => $label, 'before' => $before, 'after' => $after];
    }

    /**
     * @return list<array{string, string}>
     */
    private function contributions(): array
    {
        return array_map(static fn (array $row): array => [(string) $row['resource_iri'], (string) $row['username']], $this->entityManager->getConnection()->fetchAllAssociative('SELECT e.resource_iri, c.username FROM _acb_change_history_contributor c JOIN _acb_change_history_entry e ON e.id = c.entry_id ORDER BY e.resource_iri, c.username'));
    }

    private function user(string $username): User
    {
        $user = new User();
        $user->setUsername($username)->setEmailAddress($username . '@example.com')->setPassword('x');
        $user->setCreatedAt(new \DateTimeImmutable())->setModifiedAt(new \DateTime());
        $this->entityManager->persist($user);
        $this->entityManager->flush();

        return $user;
    }
}
