<?php

/*
 * This file is part of the CWA API Bundle
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Cwa\ApiBundle\Tests\Helper\Privacy;

use Cwa\ApiBundle\Helper\AuditLog\AuditLog;
use Cwa\ApiBundle\Helper\AuditLog\AuditLogRecord;
use Cwa\ApiBundle\Helper\Privacy\PersonalDataExport;
use Cwa\ApiBundle\Helper\Privacy\PersonalDataInventory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(PersonalDataExport::class)]
final class PersonalDataExportTest extends TestCase
{
    use PersonalDataHarnessTrait;

    protected function setUp(): void
    {
        $this->setUpPersonalData();
    }

    public function test_every_exported_inventory_entry_is_in_the_export_of_a_user_with_everything(): void
    {
        $user = $this->userWithEverything();

        $export = $this->export()->export($user, true);

        $checked = 0;
        foreach (PersonalDataInventory::ENTRIES as $class => $entries) {
            foreach ($entries as $field => [, , $path]) {
                if (null !== $path) {
                    self::assertTrue(self::hasPath($export, $path), $class . '::' . $field . ' is marked exported as ' . $path . ', which the export does not hold.');
                    ++$checked;
                }
            }
        }
        self::assertGreaterThan(50, $checked);
    }

    public function test_the_export_holds_each_record_of_the_user_and_no_secret(): void
    {
        $user = $this->userWithEverything();

        $export = $this->export()->export($user, true);

        self::assertSame(['exportedAt', 'user', 'sessions', 'twoFactor', 'ssoIdentities', 'assistantConnections', 'assistantAllowedHosts', 'auditLog', 'changeHistory', 'changeHistoryContributions', 'truncated'], array_keys($export));
        self::assertMatchesRegularExpression('/\A\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\.\d{3}[+-]\d{2}:\d{2}\z/', $export['exportedAt']);
        self::assertSame([
            '@id' => '/users/' . $user->getId(),
            'id' => (string) $user->getId(),
            'username' => 'user',
            'emailAddress' => 'user@example.com',
            'emailAddressVerified' => false,
            'newEmailAddress' => 'new@example.com',
            'roles' => ['ROLE_USER'],
            'enabled' => true,
            'ssoOnly' => false,
            'twoFactorEnabled' => true,
            'adminPreferences' => ['theme' => 'dark'],
            'idleTimeoutMinutes' => 20,
            'effectiveIdleTimeoutMinutes' => 20,
            'createdAt' => $user->getCreatedAt()?->format(\DateTimeInterface::RFC3339_EXTENDED),
            'modifiedAt' => '2026-01-03T03:04:05.000+00:00',
            'passwordUpdatedAt' => null,
            'passwordRequestedAt' => '2026-01-04T03:04:05.000+00:00',
            'emailLastUpdatedAt' => null,
            'emailAddressVerificationRequestedAt' => null,
            'newEmailAddressChangeRequestedAt' => null,
        ], $export['user']);
        self::assertSame([
            ['createdAt' => '2026-11-02T00:00:00.000+00:00', 'expiresAt' => '2100-01-01T00:00:00.000+00:00', 'lastActivityAt' => '2026-11-02T00:10:00.000+00:00', 'live' => true],
            ['createdAt' => '2026-11-01T00:00:00.000+00:00', 'expiresAt' => '2026-11-01T01:00:00.000+00:00', 'lastActivityAt' => null, 'live' => false],
        ], $export['sessions']);
        self::assertSame([
            'enabled' => true,
            'authenticatorApp' => true,
            'lastTotpStep' => 123456,
            'setupSkippedAt' => '2026-10-05T05:07:08.000+00:00',
            'recoveryCodesRemaining' => 10,
            'passkeys' => [[
                'name' => 'Laptop',
                'aaguid' => '00000000-0000-0000-0000-000000000000',
                'transports' => ['internal'],
                'signCount' => 7,
                'backupEligible' => true,
                'backupStatus' => false,
                'uvInitialized' => true,
                'createdAt' => '2026-10-01T00:00:00.000+00:00',
                'lastUsedAt' => '2026-10-02T00:00:00.000+00:00',
                'lastChallengeAt' => 1790000000,
            ]],
        ], $export['twoFactor']);
        self::assertSame([[
            'provider' => 'google',
            'subject' => 'google-subject',
            'emailAddress' => 'user@example.com',
            'autoLinked' => false,
            'createdAt' => '2026-09-01T00:00:00.000+00:00',
            'lastUsedAt' => null,
        ]], $export['ssoIdentities']);
        self::assertSame('Claude', $export['assistantConnections'][0]['clientName']);
        self::assertSame(['https://claude.ai/callback', 'https://api.example.com/_api/mcp', false, null], [$export['assistantConnections'][0]['redirectUri'], $export['assistantConnections'][0]['resource'], $export['assistantConnections'][0]['liveChanges'], $export['assistantConnections'][0]['lastUsedAt']]);
        self::assertSame(['example.ai'], $export['assistantAllowedHosts']);
        self::assertSame([
            [
                'resource' => '/page/2',
                'resourceClass' => 'App\\Entity\\Page',
                'kind' => 'updated',
                'label' => 'Label 2',
                'username' => 'user',
                'assistant' => ['id' => 'agent-2', 'name' => 'Claude'],
                'changeCount' => 2,
                'createdAt' => '2026-11-02T10:00:00.000+00:00',
                'modifiedAt' => '2026-11-02T11:00:00.000+00:00',
            ],
            [
                'resource' => '/page/1',
                'resourceClass' => 'App\\Entity\\Page',
                'kind' => 'updated',
                'label' => 'Label 1',
                'username' => 'user',
                'assistant' => null,
                'changeCount' => 1,
                'createdAt' => '2026-11-01T10:00:00.000+00:00',
                'modifiedAt' => '2026-11-01T11:00:00.000+00:00',
            ],
        ], $export['changeHistory']);
        self::assertSame([[
            'resource' => '/page/1',
            'resourceClass' => 'App\\Entity\\Page',
            'kind' => 'updated',
            'label' => 'Label 1',
            'username' => 'user',
            'createdAt' => '2026-11-01T10:00:00.000+00:00',
            'modifiedAt' => '2026-11-01T11:00:00.000+00:00',
        ]], $export['changeHistoryContributions']);
        self::assertSame(['sessions' => false, 'auditLog' => false, 'changeHistory' => false, 'changeHistoryContributions' => false], $export['truncated']);
        $json = (string) json_encode($export);
        foreach ([(string) $user->getTwoFactorSecret(), 'credential-id', 'public-key', 'user-handle', 'secret-before', 'secret-after', 'hash'] as $secret) {
            self::assertStringNotContainsString($secret, $json);
        }
    }

    public function test_an_authenticator_app_is_exported_only_once_its_set_up_is_confirmed(): void
    {
        $user = $this->persistUser();
        self::assertFalse($this->export()->export($user, true)['twoFactor']['authenticatorApp']);

        $this->store->startEnrolment($user);
        self::assertFalse($this->export()->export($user, true)['twoFactor']['authenticatorApp']);

        $this->store->claimTotpStep($user, 1);
        self::assertTrue($this->export()->export($user, true)['twoFactor']['authenticatorApp']);
    }

    public function test_admin_preferences_are_only_in_the_users_own_export(): void
    {
        $user = $this->persistUser()->setAdminPreferences(['theme' => 'dark']);
        $this->entityManager->flush();

        self::assertSame(['theme' => 'dark'], $this->export()->export($user, true)['user']['adminPreferences']);
        self::assertArrayNotHasKey('adminPreferences', $this->export()->export($user, false)['user']);
    }

    public function test_an_audit_row_someone_else_acted_in_names_only_their_source(): void
    {
        $user = $this->persistUser();
        $admin = $this->persistUser('admin');
        $this->writeAudit(AuditLog::SIGN_IN, $user, $user, '192.0.2.10');
        $this->writeAudit(AuditLog::USER_ROLES_CHANGED, $admin, $user, '198.51.100.20');
        $this->writeAudit(AuditLog::SIGN_IN, null, $user, '203.0.113.30', AuditLog::FAILURE, 'fingerprint');
        $this->writeAudit(AuditLog::USER_ENABLED, $user, $admin, '192.0.2.11');

        $entries = $this->export()->export($user, true)['auditLog'];

        self::assertSame([
            [AuditLog::USER_ENABLED, ['@id' => '/users/' . $user->getId(), 'username' => 'user'], ['id' => 'assistant-of-user', 'name' => 'Assistant of user'], ['@id' => '/users/' . $admin->getId(), 'type' => 'User', 'label' => 'admin'], '192.0.2.11', 'Agent 192.0.2.11', null],
            [AuditLog::SIGN_IN, ['source' => AuditLog::SOURCE_ANONYMOUS], null, ['@id' => '/users/' . $user->getId(), 'type' => 'User', 'label' => 'user'], null, null, null],
            [AuditLog::USER_ROLES_CHANGED, ['source' => AuditLog::SOURCE_USER], null, ['@id' => '/users/' . $user->getId(), 'type' => 'User', 'label' => 'user'], null, null, null],
            [AuditLog::SIGN_IN, ['@id' => '/users/' . $user->getId(), 'username' => 'user'], ['id' => 'assistant-of-user', 'name' => 'Assistant of user'], ['@id' => '/users/' . $user->getId(), 'type' => 'User', 'label' => 'user'], '192.0.2.10', 'Agent 192.0.2.10', null],
        ], array_map(static fn (array $entry): array => [$entry['event'], $entry['actor'], $entry['assistant'], $entry['target'], $entry['clientAddress'], $entry['userAgent'], $entry['attemptFingerprint']], $entries));
        self::assertSame([AuditLog::SOURCE_USER, AuditLog::SOURCE_ANONYMOUS, AuditLog::SOURCE_USER, AuditLog::SOURCE_USER], array_column($entries, 'source'));
        self::assertStringNotContainsString('admin', (string) json_encode(\array_slice($entries, 1)));
    }

    public function test_the_entries_a_user_made_acting_as_someone_are_theirs_and_those_made_as_them_name_no_one(): void
    {
        $user = $this->persistUser();
        $bob = $this->persistUser('bob');
        $admin = $this->persistUser('admin');
        $userId = strtolower((string) $user->getId());
        $this->auditWriter->write(new AuditLogRecord(AuditLog::USER_DISABLED, actorId: strtolower((string) $bob->getId()), actorUsername: 'bob', targetIri: '/users/' . $admin->getId(), targetType: 'User', clientAddress: '192.0.2.20', userAgent: 'Agent 20', targetLabel: 'admin', source: AuditLog::SOURCE_USER, impersonatorId: $userId, impersonatorUsername: 'user'));
        $this->auditWriter->write(new AuditLogRecord(AuditLog::USERNAME_CHANGED, actorId: $userId, actorUsername: 'user', clientAddress: '198.51.100.21', userAgent: 'Agent 21', source: AuditLog::SOURCE_USER, impersonatorId: strtolower((string) $admin->getId()), impersonatorUsername: 'admin'));

        $entries = $this->export()->export($user, true)['auditLog'];

        self::assertSame([
            [AuditLog::USERNAME_CHANGED, ['@id' => '/users/' . $user->getId(), 'username' => 'user'], ['source' => AuditLog::SOURCE_USER], null, null],
            [AuditLog::USER_DISABLED, ['source' => AuditLog::SOURCE_USER], ['@id' => '/users/' . $user->getId(), 'label' => 'user'], '192.0.2.20', 'Agent 20'],
        ], array_map(static fn (array $entry): array => [$entry['event'], $entry['actor'], $entry['impersonatedBy'], $entry['clientAddress'], $entry['userAgent']], $entries));
        self::assertStringNotContainsString('bob', (string) json_encode($entries));
        self::assertStringNotContainsString('admin', (string) json_encode($entries[0]));
    }

    public function test_a_list_cut_at_the_limit_says_so(): void
    {
        $user = $this->persistUser();
        foreach ([1, 2, 3] as $day) {
            $this->persistRefreshToken($user, '2026-11-0' . $day, '2100-01-01');
            $this->persistContribution($user, $this->persistChange($user, '/page/' . $day, $day));
            $this->writeAudit(AuditLog::SIGN_IN, $user, $user, '192.0.2.' . $day);
        }

        $cut = $this->export(2)->export($user, true);
        $whole = $this->export(3)->export($user, true);

        self::assertSame(['sessions' => true, 'auditLog' => true, 'changeHistory' => true, 'changeHistoryContributions' => true], $cut['truncated']);
        self::assertSame([2, 2, 2, 2], [\count($cut['sessions']), \count($cut['auditLog']), \count($cut['changeHistory']), \count($cut['changeHistoryContributions'])]);
        self::assertSame(['/page/3', '/page/2'], array_column($cut['changeHistoryContributions'], 'resource'));
        self::assertSame(['2026-11-03T00:00:00.000+00:00', '2026-11-02T00:00:00.000+00:00'], array_column($cut['sessions'], 'createdAt'));
        self::assertSame(['/page/3', '/page/2'], array_column($cut['changeHistory'], 'resource'));
        self::assertSame(['192.0.2.3', '192.0.2.2'], array_column($cut['auditLog'], 'clientAddress'));
        self::assertSame(['sessions' => false, 'auditLog' => false, 'changeHistory' => false, 'changeHistoryContributions' => false], $whole['truncated']);
        self::assertSame([3, 3, 3, 3], [\count($whole['sessions']), \count($whole['auditLog']), \count($whole['changeHistory']), \count($whole['changeHistoryContributions'])]);
    }

    public function test_sessions_change_history_and_assistants_are_empty_when_not_configured(): void
    {
        $user = $this->userWithEverything();

        $export = $this->export(changeHistoryEnabled: false, refreshTokens: false, assistants: false)->export($user, true);

        self::assertSame([[], [], [], [], []], [$export['sessions'], $export['changeHistory'], $export['changeHistoryContributions'], $export['assistantConnections'], $export['assistantAllowedHosts']]);
        self::assertSame(['sessions' => false, 'auditLog' => false, 'changeHistory' => false, 'changeHistoryContributions' => false], $export['truncated']);
    }

    public function test_another_users_records_are_not_exported(): void
    {
        $user = $this->persistUser();
        $other = $this->persistUser('other');
        $this->persistRefreshToken($other, '2026-11-01', '2100-01-01');
        $this->persistContribution($other, $this->persistChange($other, '/page/1', 1));
        $this->writeAudit(AuditLog::SIGN_IN, $other, $other, '192.0.2.1');

        $export = $this->export()->export($user, true);

        self::assertSame([[], [], [], []], [$export['sessions'], $export['changeHistory'], $export['changeHistoryContributions'], $export['auditLog']]);
    }

    /**
     * @param array<array-key, mixed> $data
     */
    private static function hasPath(array $data, string $path): bool
    {
        foreach (explode('.', $path) as $segment) {
            $isList = str_ends_with($segment, '[]');
            $key = $isList ? substr($segment, 0, -2) : $segment;
            if (!\is_array($data) || !\array_key_exists($key, $data)) {
                return false;
            }
            $data = $data[$key];
            if ($isList) {
                if (!\is_array($data) || [] === $data || !array_is_list($data)) {
                    return false;
                }
                $data = $data[0];
            }
        }

        return true;
    }
}
