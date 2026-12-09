<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Tests\Privacy;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Silverback\ApiComponentsBundle\AuditLog\AuditLog;
use Silverback\ApiComponentsBundle\Mcp\SignIn\Entity\AssistantAllowedHost;
use Silverback\ApiComponentsBundle\Mcp\SignIn\Entity\AssistantConnection;
use Silverback\ApiComponentsBundle\Mcp\SignIn\Entity\AssistantCredential;
use Silverback\ApiComponentsBundle\Mcp\SignIn\Entity\CredentialType;
use Silverback\ApiComponentsBundle\Privacy\PersonalDataExport;
use Silverback\ApiComponentsBundle\Privacy\PersonalDataInventory;
use Silverback\ApiComponentsBundle\Sso\Entity\SsoIdentity;
use Silverback\ApiComponentsBundle\Tests\Functional\TestBundle\Entity\User;
use Silverback\ApiComponentsBundle\TwoFactor\Entity\TwoFactorPasskey;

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

        self::assertSame(['exportedAt', 'user', 'sessions', 'twoFactor', 'ssoIdentities', 'assistantConnections', 'assistantAllowedHosts', 'auditLog', 'changeHistory', 'truncated'], array_keys($export));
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
        self::assertSame(['sessions' => false, 'auditLog' => false, 'changeHistory' => false], $export['truncated']);
        $json = (string) json_encode($export);
        foreach ([(string) $user->getTwoFactorSecret(), 'credential-id', 'public-key', 'user-handle', 'secret-before', 'secret-after', 'hash'] as $secret) {
            self::assertStringNotContainsString($secret, $json);
        }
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

    public function test_a_list_cut_at_the_limit_says_so(): void
    {
        $user = $this->persistUser();
        foreach ([1, 2, 3] as $day) {
            $this->persistRefreshToken($user, '2026-11-0' . $day, '2100-01-01');
            $this->persistChange($user, '/page/' . $day, $day);
            $this->writeAudit(AuditLog::SIGN_IN, $user, $user, '192.0.2.' . $day);
        }

        $cut = $this->export(2)->export($user, true);
        $whole = $this->export(3)->export($user, true);

        self::assertSame(['sessions' => true, 'auditLog' => true, 'changeHistory' => true], $cut['truncated']);
        self::assertSame([2, 2, 2], [\count($cut['sessions']), \count($cut['auditLog']), \count($cut['changeHistory'])]);
        self::assertSame(['2026-11-03T00:00:00.000+00:00', '2026-11-02T00:00:00.000+00:00'], array_column($cut['sessions'], 'createdAt'));
        self::assertSame(['/page/3', '/page/2'], array_column($cut['changeHistory'], 'resource'));
        self::assertSame(['192.0.2.3', '192.0.2.2'], array_column($cut['auditLog'], 'clientAddress'));
        self::assertSame(['sessions' => false, 'auditLog' => false, 'changeHistory' => false], $whole['truncated']);
        self::assertSame([3, 3, 3], [\count($whole['sessions']), \count($whole['auditLog']), \count($whole['changeHistory'])]);
    }

    public function test_sessions_change_history_and_assistants_are_empty_when_not_configured(): void
    {
        $user = $this->userWithEverything();

        $export = $this->export(changeHistoryEnabled: false, refreshTokens: false, assistants: false)->export($user, true);

        self::assertSame([[], [], [], []], [$export['sessions'], $export['changeHistory'], $export['assistantConnections'], $export['assistantAllowedHosts']]);
        self::assertSame(['sessions' => false, 'auditLog' => false, 'changeHistory' => false], $export['truncated']);
    }

    public function test_another_users_records_are_not_exported(): void
    {
        $user = $this->persistUser();
        $other = $this->persistUser('other');
        $this->persistRefreshToken($other, '2026-11-01', '2100-01-01');
        $this->persistChange($other, '/page/1', 1);
        $this->writeAudit(AuditLog::SIGN_IN, $other, $other, '192.0.2.1');

        $export = $this->export()->export($user, true);

        self::assertSame([[], [], []], [$export['sessions'], $export['changeHistory'], $export['auditLog']]);
    }

    private function userWithEverything(): User
    {
        [$user] = $this->enrolledUser();
        $user->setAdminPreferences(['theme' => 'dark'])
            ->setIdleTimeoutMinutes(20)
            ->setNewEmailAddress('new@example.com')
            ->setEmailAddressVerified(false)
            ->setPasswordRequestedAt(new \DateTime('2026-01-04 03:04:05', new \DateTimeZone('UTC')))
            ->setTwoFactorLastTotpStep(123456)
            ->setModifiedAt(new \DateTime('2026-01-03 03:04:05', new \DateTimeZone('UTC')));
        $passkey = new TwoFactorPasskey($user, 'Laptop', 'credential-id', 'public-key', 'user-handle', '00000000-0000-0000-0000-000000000000', ['internal'], 7, true, false, true, new \DateTimeImmutable('2026-10-01', new \DateTimeZone('UTC')));
        $passkey->lastUsedAt = new \DateTimeImmutable('2026-10-02', new \DateTimeZone('UTC'));
        $passkey->lastChallengeAt = 1790000000;
        $this->entityManager->persist($passkey);
        $this->entityManager->persist(new SsoIdentity($user, 'google', 'google-subject', 'user@example.com', new \DateTimeImmutable('2026-09-01', new \DateTimeZone('UTC'))));
        $connection = new AssistantConnection($user, 'Claude', 'claude.ai', 'claude.ai', 'https://claude.ai/callback', 'https://api.example.com/_api/mcp', new \DateTimeImmutable('2026-08-01', new \DateTimeZone('UTC')));
        $this->entityManager->persist($connection);
        $this->entityManager->persist(new AssistantCredential(bin2hex(random_bytes(16)), CredentialType::Refresh, $connection, $this->clock->now()->modify('+1 day')));
        $this->entityManager->persist(new AssistantAllowedHost($user, 'example.ai'));
        $this->entityManager->flush();
        $this->persistRefreshToken($user, '2026-11-01 00:00:00 UTC', '2026-11-01 01:00:00 UTC');
        $this->persistRefreshToken($user, '2026-11-02 00:00:00 UTC', '2100-01-01 00:00:00 UTC', '2026-11-02 00:10:00 UTC');
        $this->persistChange($user, '/page/1', 1);
        $this->persistChange($user, '/page/2', 2, 'Claude');
        $this->writeAudit(AuditLog::SIGN_IN, $user, $user, '192.0.2.1', AuditLog::FAILURE, 'fingerprint');

        return $user;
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
