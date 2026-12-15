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
use Silverback\ApiComponentsBundle\Entity\AuditLog\AuditLogEntry;
use Silverback\ApiComponentsBundle\Entity\Core\AbstractRefreshToken;
use Silverback\ApiComponentsBundle\Entity\Security\AttemptCount;
use Silverback\ApiComponentsBundle\Entity\Sso\SsoAuthorizationRequest;
use Silverback\ApiComponentsBundle\Entity\TwoFactor\TwoFactorPasskey;
use Silverback\ApiComponentsBundle\Entity\TwoFactor\TwoFactorRecoveryCode;
use Silverback\ApiComponentsBundle\Entity\User\AbstractUser;
use Silverback\ApiComponentsBundle\Helper\Privacy\PersonalDataInventory;
use Silverback\ApiComponentsBundle\Mcp\SignIn\Entity\AssistantAuthorizationRequest;
use Silverback\ApiComponentsBundle\Mcp\SignIn\Entity\AssistantCredential;

#[CoversClass(PersonalDataInventory::class)]
final class PersonalDataInventoryTest extends TestCase
{
    public function test_every_entry_names_a_purpose_a_retention_where_it_is_exported_and_what_erasure_does(): void
    {
        foreach (PersonalDataInventory::ENTRIES as $class => $entries) {
            foreach ($entries as $field => $entry) {
                self::assertCount(4, $entry, $class . '::' . $field);
                [$purpose, $retention, $export, $erasure] = $entry;
                self::assertTrue(\in_array($erasure, [PersonalDataInventory::DELETED, PersonalDataInventory::PSEUDONYMISED, PersonalDataInventory::CLEARED, PersonalDataInventory::SCRUBBED], true) || 1 === preg_match('/\Akept: \S.+\.\z/', $erasure), $class . '::' . $field . ' names no erasure behaviour.');
                self::assertNotSame('', $purpose, $class . '::' . $field);
                self::assertNotSame('', $retention, $class . '::' . $field);
                self::assertTrue(null === $export || 1 === preg_match('/\A[a-zA-Z]+(?:\[\])?(?:\.[a-zA-Z@]+(?:\[\])?)*\z/', $export), $class . '::' . $field . ' names no export path.');
            }
        }
    }

    public function test_audit_entries_kept_or_pseudonymised_after_deletion_name_their_legal_basis(): void
    {
        $checked = 0;
        foreach (PersonalDataInventory::ENTRIES[AuditLogEntry::class] as $field => [, $retention, , $erasure]) {
            if (PersonalDataInventory::PSEUDONYMISED !== $erasure && !str_starts_with($erasure, PersonalDataInventory::KEPT)) {
                continue;
            }
            ++$checked;
            $reason = $retention . ' ' . $erasure;
            self::assertStringContainsString('audit_log.max_age_days', $reason, $field);
            self::assertStringContainsString('GDPR Art. 17(3)(e) and Recital 49', $reason, $field);
        }
        self::assertGreaterThan(10, $checked);
    }

    /**
     * @return iterable<string, array{class-string, string}>
     */
    public static function neverExported(): iterable
    {
        yield 'password hash' => [AbstractUser::class, 'password'];
        yield 'email verification token' => [AbstractUser::class, 'emailAddressVerifyToken'];
        yield 'email change token' => [AbstractUser::class, 'newEmailConfirmationToken'];
        yield 'password reset token' => [AbstractUser::class, 'newPasswordConfirmationToken'];
        yield 'authenticator secret' => [AbstractUser::class, 'twoFactorSecret'];
        yield 'session id' => [AbstractRefreshToken::class, 'sessionId'];
        yield 'change snapshot before' => [ChangeHistoryEntry::class, 'before'];
        yield 'change snapshot after' => [ChangeHistoryEntry::class, 'after'];
        yield 'assistant token hash' => [AssistantCredential::class, 'hash'];
        yield 'assistant request secret' => [AssistantAuthorizationRequest::class, 'secretHash'];
        yield 'assistant pkce challenge' => [AssistantAuthorizationRequest::class, 'codeChallenge'];
        yield 'sso state' => [SsoAuthorizationRequest::class, 'stateHash'];
        yield 'sso verifier' => [SsoAuthorizationRequest::class, 'codeVerifier'];
        yield 'sso nonce' => [SsoAuthorizationRequest::class, 'nonce'];
        yield 'passkey credential id' => [TwoFactorPasskey::class, 'credentialId'];
        yield 'passkey public key' => [TwoFactorPasskey::class, 'publicKey'];
        yield 'passkey user handle' => [TwoFactorPasskey::class, 'userHandle'];
        yield 'recovery code hash' => [TwoFactorRecoveryCode::class, 'hash'];
        yield 'throttle key' => [AttemptCount::class, 'key'];
    }

    /**
     * @param class-string $class
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('neverExported')]
    public function test_a_secret_is_marked_never_exported(string $class, string $field): void
    {
        self::assertNull(PersonalDataInventory::ENTRIES[$class][$field][2]);
    }

    public function test_who_acted_as_someone_is_exported_and_erased_as_the_actor_is(): void
    {
        self::assertSame(
            [['auditLog[].impersonatedBy', PersonalDataInventory::CLEARED], ['auditLog[].impersonatedBy', PersonalDataInventory::PSEUDONYMISED]],
            [
                \array_slice(PersonalDataInventory::ENTRIES[AuditLogEntry::class]['impersonatorId'], 2),
                \array_slice(PersonalDataInventory::ENTRIES[AuditLogEntry::class]['impersonatorUsername'], 2),
            ],
        );
    }

    public function test_the_columns_that_identify_a_person_are_exported(): void
    {
        self::assertSame(
            ['user.username', 'user.emailAddress', 'auditLog[].clientAddress', 'auditLog[].actor', 'sessions[].createdAt'],
            [
                PersonalDataInventory::ENTRIES[AbstractUser::class]['username'][2],
                PersonalDataInventory::ENTRIES[AbstractUser::class]['emailAddress'][2],
                PersonalDataInventory::ENTRIES[AuditLogEntry::class]['clientAddress'][2],
                PersonalDataInventory::ENTRIES[AuditLogEntry::class]['actorId'][2],
                PersonalDataInventory::ENTRIES[AbstractRefreshToken::class]['createdAt'][2],
            ],
        );
    }
}
