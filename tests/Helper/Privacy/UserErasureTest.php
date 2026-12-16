<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Tests\Helper\Privacy;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Silverback\ApiComponentsBundle\ChangeHistory\Entity\ChangeHistoryEntry;
use Silverback\ApiComponentsBundle\Entity\Core\AbstractRefreshToken;
use Silverback\ApiComponentsBundle\Entity\User\AbstractUser;
use Silverback\ApiComponentsBundle\EventListener\Privacy\UserDeletionListener;
use Silverback\ApiComponentsBundle\Helper\AuditLog\AuditLog;
use Silverback\ApiComponentsBundle\Helper\AuditLog\AuditLogRecord;
use Silverback\ApiComponentsBundle\Helper\Privacy\ErasedUser;
use Silverback\ApiComponentsBundle\Helper\Privacy\PersonalDataInventory;
use Silverback\ApiComponentsBundle\Helper\Privacy\UserDeleter;
use Silverback\ApiComponentsBundle\Helper\Privacy\UserErasure;
use Silverback\ApiComponentsBundle\Repository\AuditLog\AuditLogEntryRepository;
use Silverback\ApiComponentsBundle\Repository\ChangeHistory\ChangeHistoryEntryRepository;
use Silverback\ApiComponentsBundle\Tests\Functional\TestBundle\Entity\RefreshToken;
use Silverback\ApiComponentsBundle\Tests\Functional\TestBundle\Entity\User;

#[CoversClass(UserErasure::class)]
#[CoversClass(ErasedUser::class)]
#[CoversClass(UserDeletionListener::class)]
#[CoversClass(UserDeleter::class)]
#[CoversClass(AuditLogEntryRepository::class)]
#[CoversClass(ChangeHistoryEntryRepository::class)]
final class UserErasureTest extends TestCase
{
    use PersonalDataHarnessTrait;

    protected function setUp(): void
    {
        $this->setUpPersonalData();
    }

    public function test_a_pseudonym_is_stable_keyed_and_names_no_id(): void
    {
        $id = '0b5b8a6e-6d6f-4e43-9b1c-6f1f2a3b4c5d';

        $pseudonym = $this->erasure()->pseudonym($id);

        self::assertMatchesRegularExpression('/\Adeleted-user-[0-9a-f]{16}\z/', $pseudonym);
        self::assertSame($pseudonym, $this->erasure()->pseudonym(strtoupper($id)));
        self::assertNotSame($pseudonym, $this->erasure(secret: strrev($this->key))->pseudonym($id));
        self::assertNotSame($pseudonym, $this->erasure()->pseudonym('1b5b8a6e-6d6f-4e43-9b1c-6f1f2a3b4c5d'));
    }

    public function test_an_erased_user_is_named_by_each_distinct_non_blank_name(): void
    {
        $user = $this->persistUser()->setNewEmailAddress(' USER@example.com ');

        self::assertSame(['user', 'user@example.com'], ErasedUser::of($user, '/users/1')->names);
        self::assertSame([strtolower((string) $user->getId()), '/users/1'], [ErasedUser::of($user, '/users/1')->id, ErasedUser::of($user, '/users/1')->iri]);
        self::assertSame(['a', 'b'], ErasedUser::names(['a', null, ' ', 'A', 'b']));
    }

    public function test_deleting_a_user_pseudonymises_the_audit_entries_about_them_and_keeps_their_edits_without_their_name(): void
    {
        $this->listenForDeletions();
        $user = $this->persistUser();
        $admin = $this->persistUser('admin');
        $this->writeAudit(AuditLog::SIGN_IN, $user, $user, '192.0.2.1', AuditLog::FAILURE, 'fingerprint');
        $this->writeAudit(AuditLog::USER_ROLES_CHANGED, $admin, $user, '198.51.100.2');
        $this->writeAudit(AuditLog::USER_ENABLED, $admin, $admin, '198.51.100.3');
        $this->persistChange($user, '/page/1', 1, 'Claude');
        $pseudonym = $this->erasure()->pseudonym((string) $user->getId());
        $iri = '/users/' . $user->getId();

        self::assertTrue($this->deleter()->delete($user));

        self::assertFalse($this->entityManager->getConnection()->fetchOne('SELECT id FROM _acb_user WHERE username = ?', ['user']));
        $rows = array_column($this->auditRows(), null, 'event');
        self::assertSame([$pseudonym, $pseudonym, null, null, null], [$rows[AuditLog::SIGN_IN]['actorUsername'], $rows[AuditLog::SIGN_IN]['targetLabel'], $rows[AuditLog::SIGN_IN]['clientAddress'], $rows[AuditLog::SIGN_IN]['userAgent'], $rows[AuditLog::SIGN_IN]['attemptFingerprint']]);
        self::assertSame(['admin', $pseudonym, null, null, $iri], [$rows[AuditLog::USER_ROLES_CHANGED]['actorUsername'], $rows[AuditLog::USER_ROLES_CHANGED]['targetLabel'], $rows[AuditLog::USER_ROLES_CHANGED]['clientAddress'], $rows[AuditLog::USER_ROLES_CHANGED]['userAgent'], $rows[AuditLog::USER_ROLES_CHANGED]['targetIri']]);
        self::assertSame(['admin', 'admin', '198.51.100.3', 'Agent 198.51.100.3'], [$rows[AuditLog::USER_ENABLED]['actorUsername'], $rows[AuditLog::USER_ENABLED]['targetLabel'], $rows[AuditLog::USER_ENABLED]['clientAddress'], $rows[AuditLog::USER_ENABLED]['userAgent']]);
        self::assertSame([$pseudonym, $iri], [$rows[AuditLog::SIGN_OUT_EVERYWHERE]['targetLabel'], $rows[AuditLog::SIGN_OUT_EVERYWHERE]['targetIri']]);
        self::assertSame(['user'], $this->expiredSessions);
        $change = $this->entityManager->getConnection()->fetchAssociative('SELECT * FROM _acb_change_history_entry');
        self::assertSame([null, $pseudonym, null, 'agent-1', '/page/1'], [$change['user_id'], $change['username'], $change['agent_name'], $change['agent_id'], $change['resource_iri']]);
        self::assertSame(['secret-before' => 1], json_decode((string) $change['before_data'], true));
    }

    public function test_deleting_a_user_pseudonymises_them_where_they_acted_as_someone_and_keeps_who_they_acted_as(): void
    {
        $this->listenForDeletions();
        $user = $this->persistUser();
        $bob = $this->persistUser('bob');
        $admin = $this->persistUser('admin');
        $this->auditWriter->write(new AuditLogRecord(AuditLog::USER_DISABLED, actorId: strtolower((string) $bob->getId()), actorUsername: 'bob', clientAddress: '192.0.2.7', impersonatorId: strtolower((string) $user->getId()), impersonatorUsername: 'user'));
        $this->auditWriter->write(new AuditLogRecord(AuditLog::USER_ENABLED, actorId: strtolower((string) $bob->getId()), actorUsername: 'bob', clientAddress: '192.0.2.8', impersonatorId: strtolower((string) $admin->getId()), impersonatorUsername: 'admin'));

        $pseudonym = $this->erasure()->pseudonym((string) $user->getId());

        self::assertTrue($this->deleter()->delete($user));

        $rows = $this->auditRows();
        self::assertSame(['bob', null, $pseudonym, null], [$rows[0]['actorUsername'], $rows[0]['impersonatorId'], $rows[0]['impersonatorUsername'], $rows[0]['clientAddress']]);
        self::assertSame(['bob', strtolower((string) $admin->getId()), 'admin', '192.0.2.8'], [$rows[1]['actorUsername'], $rows[1]['impersonatorId'], $rows[1]['impersonatorUsername'], $rows[1]['clientAddress']]);
    }

    public function test_forgetting_by_name_pseudonymises_them_where_they_acted_as_someone(): void
    {
        $this->auditWriter->write(new AuditLogRecord(AuditLog::USER_DISABLED, actorUsername: 'bob', impersonatorId: '0b5b8a6e-6d6f-4e43-9b1c-6f1f2a3b4c5d', impersonatorUsername: 'Gone', clientAddress: '192.0.2.7'));
        $this->auditWriter->write(new AuditLogRecord(AuditLog::USER_ENABLED, actorUsername: 'bob', impersonatorUsername: 'kept', clientAddress: '192.0.2.8'));

        $this->erasure()->forget(new ErasedUser(null, null, ['gone']));

        $rows = $this->auditRows();
        self::assertSame(['bob', null, UserErasure::FORGOTTEN, null], [$rows[0]['actorUsername'], $rows[0]['impersonatorId'], $rows[0]['impersonatorUsername'], $rows[0]['clientAddress']]);
        self::assertSame(['kept', '192.0.2.8'], [$rows[1]['impersonatorUsername'], $rows[1]['clientAddress']]);
    }

    public function test_a_deleted_user_is_found_with_the_names_they_acted_as_someone_under(): void
    {
        $id = '0b5b8a6e-6d6f-4e43-9b1c-6f1f2a3b4c5d';
        $this->auditWriter->write(new AuditLogRecord(AuditLog::USER_DISABLED, actorUsername: 'bob', impersonatorId: $id, impersonatorUsername: 'switcher'));

        self::assertSame(['switcher'], $this->erasure()->deletedUser($id)->names);
    }

    public function test_the_last_super_admin_is_neither_deleted_nor_signed_out(): void
    {
        $this->listenForDeletions();
        $user = $this->persistUser()->setRoles(['ROLE_SUPER_ADMIN']);
        $this->entityManager->flush();

        self::assertFalse($this->deleter()->delete($user));

        self::assertNotNull($this->entityManager->getConnection()->fetchOne('SELECT id FROM _acb_user WHERE username = ?', ['user']));
        self::assertSame([], $this->expiredSessions);
    }

    public function test_a_super_admin_who_is_not_the_last_is_deleted(): void
    {
        $user = $this->persistUser()->setRoles(['ROLE_SUPER_ADMIN']);
        $this->persistUser('other')->setRoles(['ROLE_SUPER_ADMIN']);
        $this->entityManager->flush();

        self::assertTrue($this->deleter()->delete($user));

        self::assertFalse($this->entityManager->getConnection()->fetchOne('SELECT id FROM _acb_user WHERE username = ?', ['user']));
    }

    public function test_deletion_leaves_the_change_history_alone_when_it_is_off(): void
    {
        $this->listenForDeletions(false);
        $user = $this->persistUser();
        $this->persistChange($user, '/page/1', 1, 'Claude');
        $this->entityManager->getConnection()->executeStatement('PRAGMA foreign_keys = OFF');
        self::assertSame([], $this->erasure(false)->changeHistoryIdsOf($user));

        $this->deleter()->delete($user);

        self::assertSame(['user', 'Claude'], array_values($this->entityManager->getConnection()->fetchAssociative('SELECT username, agent_name FROM _acb_change_history_entry')));
    }

    public function test_forgetting_removes_every_label_fingerprint_and_snapshot_value_naming_the_user_and_keeps_the_edit(): void
    {
        $user = $this->persistUser();
        $id = strtolower((string) $user->getId());
        $iri = '/users/' . $id;
        $erased = ErasedUser::of($user, $iri);
        $this->entityManager->remove($user);
        $this->entityManager->flush();
        $this->auditWriter->write(new AuditLogRecord(AuditLog::SIGN_IN, AuditLog::FAILURE, clientAddress: '203.0.113.1', userAgent: 'Agent', attemptFingerprint: $this->auditLog->fingerprint('User@Example.com')));
        $this->auditWriter->write(new AuditLogRecord(AuditLog::USER_ENABLED, actorUsername: 'USER', targetLabel: 'user@example.com', clientAddress: '203.0.113.2'));
        $this->auditWriter->write(new AuditLogRecord(AuditLog::SIGN_IN, AuditLog::FAILURE, clientAddress: '203.0.113.3', attemptFingerprint: $this->auditLog->fingerprint('someone-else')));
        $other = $this->persistUser('other');
        $entry = $this->persistChange($other, '/page/1', 1);
        $entry->username = 'User';
        $entry->agentName = 'Claude';
        $entry->before = ['author' => 'user', 'nested' => ['email' => ' USER@example.com', 'keep' => 'written by user'], 'count' => 3];
        $entry->after = ['link' => $iri, 'list' => ['user', 'other']];
        $entry->restoredFrom = ['by' => 'user'];
        $kept = $this->persistChange($other, '/page/2', 2);
        $this->entityManager->flush();

        $this->erasure()->forget($erased);

        $rows = $this->auditRows();
        $pseudonym = $this->erasure()->pseudonym($id);
        self::assertSame([null, null, null], [$rows[0]['attemptFingerprint'], $rows[0]['clientAddress'], $rows[0]['userAgent']]);
        self::assertSame([$pseudonym, $pseudonym, null], [$rows[1]['actorUsername'], $rows[1]['targetLabel'], $rows[1]['clientAddress']]);
        self::assertSame(['203.0.113.3'], [$rows[2]['clientAddress']]);
        $changes = $this->entityManager->getConnection()->fetchAllAssociative('SELECT * FROM _acb_change_history_entry ORDER BY sequence');
        self::assertSame([$pseudonym, null, '/page/1'], [$changes[0]['username'], $changes[0]['agent_name'], $changes[0]['resource_iri']]);
        self::assertSame(['author' => null, 'nested' => ['email' => null, 'keep' => 'written by user'], 'count' => 3], json_decode((string) $changes[0]['before_data'], true));
        self::assertSame(['link' => null, 'list' => [null, 'other']], json_decode((string) $changes[0]['after_data'], true));
        self::assertSame(['by' => null], json_decode((string) $changes[0]['restored_from'], true));
        self::assertSame(['other', ['secret-before' => 2]], [$changes[1]['username'], json_decode((string) $changes[1]['before_data'], true)]);
        self::assertSame((string) $kept->getId(), $changes[1]['id']);
    }

    public function test_forgetting_a_user_known_only_by_a_name_uses_a_generic_label(): void
    {
        $this->auditWriter->write(new AuditLogRecord(AuditLog::USER_ENABLED, targetLabel: 'gone'));
        $entry = $this->persistChange($this->persistUser('other'), '/page/1', 1, 'Claude');
        $entry->username = 'Gone';
        $this->entityManager->flush();

        $this->erasure()->forget(new ErasedUser(null, null, ['gone']));

        self::assertSame(UserErasure::FORGOTTEN, $this->auditRows()[0]['targetLabel']);
        self::assertSame([UserErasure::FORGOTTEN, null], array_values($this->entityManager->getConnection()->fetchAssociative('SELECT username, agent_name FROM _acb_change_history_entry')));
    }

    public function test_forgetting_with_no_name_or_id_changes_nothing(): void
    {
        $this->auditWriter->write(new AuditLogRecord(AuditLog::USER_ENABLED, targetLabel: 'kept', clientAddress: '192.0.2.9'));
        $this->persistChange($this->persistUser(), '/page/1', 1);

        $this->erasure()->forget(new ErasedUser(null, null, []));

        self::assertSame(['kept', '192.0.2.9'], [$this->auditRows()[0]['targetLabel'], $this->auditRows()[0]['clientAddress']]);
        self::assertSame('user', $this->entityManager->getConnection()->fetchOne('SELECT username FROM _acb_change_history_entry'));
    }

    public function test_a_deleted_user_is_found_by_id_with_the_names_their_old_entries_recorded(): void
    {
        $id = '0b5b8a6e-6d6f-4e43-9b1c-6f1f2a3b4c5d';
        $this->auditWriter->write(new AuditLogRecord(AuditLog::SIGN_IN, actorId: $id, actorUsername: 'old-name'));
        $this->auditWriter->write(new AuditLogRecord(AuditLog::SIGN_IN, actorId: $id, actorUsername: $this->erasure()->pseudonym($id)));
        $this->auditWriter->write(new AuditLogRecord(AuditLog::SIGN_IN, actorId: 'ffffffff-6d6f-4e43-9b1c-6f1f2a3b4c5d', actorUsername: 'stranger'));

        $erased = $this->erasure()->deletedUser(strtoupper($id), ['given']);

        self::assertSame([$id, '/users/' . $id, ['given', 'old-name']], [$erased->id, $erased->iri, $erased->names]);
    }

    public function test_a_deleted_user_is_found_by_a_name_their_old_entries_recorded(): void
    {
        $id = '0b5b8a6e-6d6f-4e43-9b1c-6f1f2a3b4c5d';
        $this->auditWriter->write(new AuditLogRecord(AuditLog::SIGN_IN, actorId: $id, actorUsername: 'Old-Name'));
        $this->auditWriter->write(new AuditLogRecord(AuditLog::SIGN_IN, actorId: 'ffffffff-6d6f-4e43-9b1c-6f1f2a3b4c5d', actorUsername: 'shared'));
        $this->auditWriter->write(new AuditLogRecord(AuditLog::SIGN_IN, actorId: 'eeeeeeee-6d6f-4e43-9b1c-6f1f2a3b4c5d', actorUsername: 'shared'));

        $found = $this->erasure()->deletedUserNamed('old-name');
        $ambiguous = $this->erasure()->deletedUserNamed('shared');

        self::assertSame([$id, ['old-name']], [$found->id, $found->names]);
        self::assertSame([null, null, ['shared']], [$ambiguous->id, $ambiguous->iri, $ambiguous->names]);
    }

    public function test_each_inventory_entry_does_what_it_says_when_a_user_is_deleted_and_forgotten(): void
    {
        $this->listenForDeletions();
        $user = $this->userWithEverything();
        $admin = $this->persistUser('admin');
        $this->writeAudit(AuditLog::USER_ROLES_CHANGED, $admin, $user, '198.51.100.2');
        $this->auditWriter->write(new AuditLogRecord(AuditLog::USER_ENABLED, actorId: strtolower((string) $admin->getId()), actorUsername: 'admin', clientAddress: '198.51.100.4', userAgent: 'Agent', impersonatorId: strtolower((string) $user->getId()), impersonatorUsername: 'user'));
        $entry = $this->persistChange($user, '/page/9', 9);
        $entry->before = ['author' => 'user'];
        $entry->after = ['email' => 'user@example.com'];
        $entry->restoredFrom = ['by' => 'user'];
        $this->entityManager->flush();
        $id = strtolower((string) $user->getId());
        $iri = '/users/' . $id;
        $erased = ErasedUser::of($user, $iri);

        self::assertTrue($this->deleter()->delete($user));
        $this->erasure()->forget($erased);

        $pseudonym = $this->erasure()->pseudonym($id);
        $concrete = [AbstractUser::class => User::class, AbstractRefreshToken::class => RefreshToken::class];
        $checked = 0;
        foreach (PersonalDataInventory::ENTRIES as $class => $entries) {
            $metadata = $this->entityManager->getClassMetadata($concrete[$class] ?? $class);
            foreach ($entries as $field => [, , , $erasure]) {
                if (str_starts_with($erasure, PersonalDataInventory::KEPT)) {
                    continue;
                }
                ++$checked;
                $column = $metadata->hasAssociation($field) ? $metadata->getSingleAssociationJoinColumnName($field) : $metadata->getColumnName($field);
                $table = $metadata->getTableName();
                $connection = $this->entityManager->getConnection();
                $about = ChangeHistoryEntry::class === $class || str_starts_with($field, 'impersonator') ? '1 = 1' : "(actor_id = '" . $id . "' OR target_iri = '" . $iri . "' OR impersonator_username = '" . $pseudonym . "')";
                $pseudonymised = match (true) {
                    ChangeHistoryEntry::class === $class => \sprintf('SELECT %s FROM %s', $column, $table),
                    'impersonatorUsername' === $field => \sprintf('SELECT %s FROM %s WHERE %s IS NOT NULL', $column, $table, $column),
                    'actorUsername' === $field => \sprintf("SELECT %s FROM %s WHERE actor_id = '%s'", $column, $table, $id),
                    default => \sprintf("SELECT %s FROM %s WHERE target_iri = '%s'", $column, $table, $iri),
                };
                match ($erasure) {
                    PersonalDataInventory::DELETED => self::assertSame(0, (int) $connection->fetchOne(\sprintf('SELECT COUNT(*) FROM %s', $table)) - (User::class === $metadata->getName() ? 1 : 0), $class . '::' . $field),
                    PersonalDataInventory::CLEARED => self::assertSame(0, (int) $connection->fetchOne(\sprintf('SELECT COUNT(*) FROM %s WHERE %s IS NOT NULL AND %s', $table, $column, $about)), $class . '::' . $field),
                    PersonalDataInventory::PSEUDONYMISED => self::assertSame([$pseudonym], array_values(array_unique($connection->fetchFirstColumn($pseudonymised))), $class . '::' . $field),
                    PersonalDataInventory::SCRUBBED => self::assertDoesNotMatchRegularExpression('/"(?:user|user@example\.com|\/users\/[^"]+)"/i', implode(' ', array_map(strval(...), $connection->fetchFirstColumn(\sprintf('SELECT %s FROM %s WHERE %s IS NOT NULL', $column, $table, $column)))), $class . '::' . $field),
                };
            }
        }
        self::assertGreaterThan(40, $checked);
    }
}
