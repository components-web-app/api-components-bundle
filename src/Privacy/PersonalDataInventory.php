<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Privacy;

use Silverback\ApiComponentsBundle\AuditLog\Entity\AuditLogEntry;
use Silverback\ApiComponentsBundle\ChangeHistory\Entity\ChangeHistoryEntry;
use Silverback\ApiComponentsBundle\Entity\Core\AbstractRefreshToken;
use Silverback\ApiComponentsBundle\Entity\User\AbstractUser;
use Silverback\ApiComponentsBundle\Mcp\SignIn\Entity\AssistantAllowedHost;
use Silverback\ApiComponentsBundle\Mcp\SignIn\Entity\AssistantAuthorizationRequest;
use Silverback\ApiComponentsBundle\Mcp\SignIn\Entity\AssistantConnection;
use Silverback\ApiComponentsBundle\Mcp\SignIn\Entity\AssistantCredential;
use Silverback\ApiComponentsBundle\Security\Entity\AttemptCount;
use Silverback\ApiComponentsBundle\Sso\Entity\SsoAuthorizationRequest;
use Silverback\ApiComponentsBundle\Sso\Entity\SsoIdentity;
use Silverback\ApiComponentsBundle\TwoFactor\Entity\TwoFactorPasskey;
use Silverback\ApiComponentsBundle\TwoFactor\Entity\TwoFactorRecoveryCode;

final class PersonalDataInventory
{
    private const string ACCOUNT = 'Until the account is deleted.';
    private const string WITH_ACCOUNT = 'Deleted with the account.';
    private const string AUDIT = 'audit_log.max_age_days (365 days by default), then deleted by silverback:api-components:purge-audit-log.';
    private const string HISTORY = 'change_history.max_age_days (30 days by default); the user link is cleared when the account is deleted.';
    private const string ASSISTANT_REQUEST = 'Minutes, until it expires; deleted by silverback:api-components:purge-assistant-connections.';
    private const string ASSISTANT_CONNECTION = 'Until the assistant is disconnected or the account is deleted.';
    private const string SSO_REQUEST = 'Minutes, until it expires; deleted when the next sign-in starts.';

    /**
     * @var array<class-string, array<string, array{string, string}>>
     */
    public const array ENTRIES = [
        AbstractUser::class => [
            'id' => ['Identifies the account.', self::ACCOUNT],
            'username' => ['Signs in and names the account.', self::ACCOUNT],
            'emailAddress' => ['Signs in and receives account emails.', self::ACCOUNT],
            'emailAddressVerified' => ['Whether the email address was proven.', self::ACCOUNT],
            'emailAddressVerifyToken' => ['Hash of the pending verification link token; never exported.', 'Until the address is verified.'],
            'emailAddressVerificationRequestedAt' => ['Throttles verification emails.', self::ACCOUNT],
            'emailLastUpdatedAt' => ['When the email address last changed.', self::ACCOUNT],
            'newEmailAddress' => ['A requested email address awaiting confirmation.', 'Until confirmed or cancelled.'],
            'newEmailConfirmationToken' => ['Hash of the pending change link token; never exported.', 'Until confirmed or cancelled.'],
            'newEmailAddressChangeRequestedAt' => ['Throttles change confirmation emails.', self::ACCOUNT],
            'roles' => ['What the account may do.', self::ACCOUNT],
            'enabled' => ['Whether the account may sign in.', self::ACCOUNT],
            'password' => ['Password hash; never exported.', self::ACCOUNT],
            'passwordUpdatedAt' => ['When the password last changed.', self::ACCOUNT],
            'newPasswordConfirmationToken' => ['Hash of the pending password reset token; never exported.', 'Until the reset is used or replaced.'],
            'passwordRequestedAt' => ['Throttles password reset emails.', self::ACCOUNT],
            'adminPreferences' => ['The user\'s own admin interface preferences.', self::ACCOUNT],
            'idleTimeoutMinutes' => ['How long a session may stay idle.', self::ACCOUNT],
            'twoFactorEnabled' => ['Whether two-factor sign-in is on.', self::ACCOUNT],
            'twoFactorSecret' => ['Encrypted authenticator app secret; never exported.', 'Until two-factor is turned off or reset.'],
            'twoFactorLastTotpStep' => ['Stops an authenticator code being used twice.', self::ACCOUNT],
            'twoFactorStamp' => ['Revokes trusted devices and proofs when it changes.', self::ACCOUNT],
            'ssoOnly' => ['Whether the account signs in only with a provider.', self::ACCOUNT],
            'createdAt' => ['When the account was created.', self::ACCOUNT],
            'modifiedAt' => ['When the account last changed.', self::ACCOUNT],
        ],
        AbstractRefreshToken::class => [
            'id' => ['Identifies the session; never exported.', self::WITH_ACCOUNT],
            'user' => ['The account the session belongs to.', self::WITH_ACCOUNT],
            'createdAt' => ['When the session started.', self::WITH_ACCOUNT],
            'expiresAt' => ['When the session ends.', self::WITH_ACCOUNT],
            'version' => ['Guards concurrent refreshes.', self::WITH_ACCOUNT],
            'sessionId' => ['Links each JWT to its session; never exported.', self::WITH_ACCOUNT],
        ],
        AuditLogEntry::class => [
            'id' => ['Identifies the entry.', self::AUDIT],
            'sequence' => ['Orders entries.', self::AUDIT],
            'createdAt' => ['When the event happened.', self::AUDIT],
            'event' => ['What happened.', self::AUDIT],
            'outcome' => ['Whether it succeeded.', self::AUDIT],
            'reason' => ['Why it failed or ended.', self::AUDIT],
            'source' => ['Console, anonymous, user or assistant.', self::AUDIT],
            'actorId' => ['Who did it.', self::AUDIT],
            'actorUsername' => ['Who did it, as they were named then.', self::AUDIT],
            'assistantId' => ['The assistant connection that did it.', self::AUDIT],
            'assistantName' => ['The assistant that did it.', self::AUDIT],
            'targetIri' => ['What it was done to.', self::AUDIT],
            'targetType' => ['The kind of target.', self::AUDIT],
            'targetLabel' => ['The target\'s name at the time (a username for a user).', self::AUDIT],
            'clientAddress' => ['The network address it came from.', 'audit_log.client_address_max_age_days (90 days by default), then cleared.'],
            'userAgent' => ['The browser or client it came from.', self::AUDIT],
            'attemptFingerprint' => ['Keyed hash of the username tried in a failed sign-in.', self::AUDIT],
        ],
        ChangeHistoryEntry::class => [
            'id' => ['Identifies the entry.', self::HISTORY],
            'user' => ['Who made the change.', self::HISTORY],
            'username' => ['Who made the change, as they were named then.', self::HISTORY],
            'agentId' => ['The assistant connection that made it.', self::HISTORY],
            'agentName' => ['The assistant that made it.', self::HISTORY],
            'resourceIri' => ['What was changed.', self::HISTORY],
            'resourceId' => ['What was changed.', self::HISTORY],
            'resourceClass' => ['The kind of resource.', self::HISTORY],
            'kind' => ['Created, updated or deleted.', self::HISTORY],
            'label' => ['The resource\'s name at the time.', self::HISTORY],
            'before' => ['The content before the change.', self::HISTORY],
            'after' => ['The content after the change.', self::HISTORY],
            'restoredFrom' => ['The entry a restore came from.', self::HISTORY],
            'changeCount' => ['Edits merged into the entry.', self::HISTORY],
            'sequence' => ['Orders entries.', self::HISTORY],
            'createdAt' => ['When the change started.', self::HISTORY],
            'modifiedAt' => ['When the change last grew.', self::HISTORY],
        ],
        AssistantConnection::class => [
            'id' => ['Identifies the connection.', self::ASSISTANT_CONNECTION],
            'user' => ['The account the assistant acts for.', self::ASSISTANT_CONNECTION],
            'clientName' => ['The assistant\'s name.', self::ASSISTANT_CONNECTION],
            'clientHost' => ['Where the assistant is registered.', self::ASSISTANT_CONNECTION],
            'redirectHost' => ['Where the assistant receives sign-in codes.', self::ASSISTANT_CONNECTION],
            'redirectUri' => ['Where the assistant receives sign-in codes.', self::ASSISTANT_CONNECTION],
            'resource' => ['The API the connection is for.', self::ASSISTANT_CONNECTION],
            'liveChanges' => ['Whether the assistant may change live content.', self::ASSISTANT_CONNECTION],
            'createdAt' => ['When it was connected.', self::ASSISTANT_CONNECTION],
            'lastUsedAt' => ['When it was last used.', self::ASSISTANT_CONNECTION],
        ],
        AssistantAllowedHost::class => [
            'id' => ['Identifies the entry.', 'Until removed or the account is deleted.'],
            'user' => ['The account that allowed the host.', 'Until removed or the account is deleted.'],
            'host' => ['An assistant host the user allowed.', 'Until removed or the account is deleted.'],
        ],
        AssistantCredential::class => [
            'hash' => ['Hash of an access or refresh token; never exported.', 'Until it expires; deleted by silverback:api-components:purge-assistant-connections.'],
            'connection' => ['The connection the token belongs to.', 'Until it expires; deleted by silverback:api-components:purge-assistant-connections.'],
            'type' => ['Access or refresh token.', 'Until it expires; deleted by silverback:api-components:purge-assistant-connections.'],
            'usedAt' => ['Stops a refresh token being used twice.', 'Until it expires; deleted by silverback:api-components:purge-assistant-connections.'],
            'expiresAt' => ['When the token expires.', 'Until it expires; deleted by silverback:api-components:purge-assistant-connections.'],
        ],
        AssistantAuthorizationRequest::class => [
            'id' => ['Identifies the sign-in request.', self::ASSISTANT_REQUEST],
            'secretHash' => ['Hash of the request secret; never exported.', self::ASSISTANT_REQUEST],
            'clientId' => ['The assistant asking.', self::ASSISTANT_REQUEST],
            'clientName' => ['The assistant asking.', self::ASSISTANT_REQUEST],
            'clientHost' => ['The assistant asking.', self::ASSISTANT_REQUEST],
            'redirectUri' => ['Where the code goes.', self::ASSISTANT_REQUEST],
            'redirectHost' => ['Where the code goes.', self::ASSISTANT_REQUEST],
            'codeChallenge' => ['PKCE challenge; never exported.', self::ASSISTANT_REQUEST],
            'state' => ['The assistant\'s state value; never exported.', self::ASSISTANT_REQUEST],
            'resource' => ['The API asked for.', self::ASSISTANT_REQUEST],
            'isRefused' => ['Whether the user refused it.', self::ASSISTANT_REQUEST],
            'decidedAt' => ['When the user decided.', self::ASSISTANT_REQUEST],
            'expiresAt' => ['When the request expires.', self::ASSISTANT_REQUEST],
        ],
        SsoIdentity::class => [
            'id' => ['Identifies the link.', 'Until unlinked or the account is deleted.'],
            'user' => ['The account the provider identity signs in to.', 'Until unlinked or the account is deleted.'],
            'provider' => ['Google, Microsoft or GitHub.', 'Until unlinked or the account is deleted.'],
            'subject' => ['The provider\'s identifier for the person.', 'Until unlinked or the account is deleted.'],
            'emailAddress' => ['The email address the provider last gave.', 'Until unlinked or the account is deleted.'],
            'autoLinked' => ['Whether it was linked by email address rather than by the user.', 'Until unlinked or the account is deleted.'],
            'createdAt' => ['When it was linked.', 'Until unlinked or the account is deleted.'],
            'lastUsedAt' => ['When it was last used to sign in.', 'Until unlinked or the account is deleted.'],
        ],
        SsoAuthorizationRequest::class => [
            'stateHash' => ['Hash of the sign-in state; never exported.', self::SSO_REQUEST],
            'provider' => ['The provider being signed in with.', self::SSO_REQUEST],
            'purpose' => ['Sign-in, link or reauthentication.', self::SSO_REQUEST],
            'codeVerifier' => ['PKCE verifier; never exported.', self::SSO_REQUEST],
            'nonce' => ['Binds the provider\'s token to the request; never exported.', self::SSO_REQUEST],
            'redirectPath' => ['Where to land afterwards.', self::SSO_REQUEST],
            'userId' => ['The signed-in user linking or reauthenticating.', self::SSO_REQUEST],
            'expiresAt' => ['When the request expires.', self::SSO_REQUEST],
        ],
        TwoFactorPasskey::class => [
            'id' => ['Identifies the passkey.', 'Until removed, two-factor is reset or the account is deleted.'],
            'user' => ['The account it signs in to.', 'Until removed, two-factor is reset or the account is deleted.'],
            'name' => ['The name the user gave it.', 'Until removed, two-factor is reset or the account is deleted.'],
            'credentialId' => ['The authenticator\'s credential id; never exported.', 'Until removed, two-factor is reset or the account is deleted.'],
            'publicKey' => ['Verifies the passkey; never exported.', 'Until removed, two-factor is reset or the account is deleted.'],
            'userHandle' => ['The random handle the authenticator holds; never exported.', 'Until removed, two-factor is reset or the account is deleted.'],
            'aaguid' => ['The authenticator model.', 'Until removed, two-factor is reset or the account is deleted.'],
            'transports' => ['How the authenticator connects.', 'Until removed, two-factor is reset or the account is deleted.'],
            'signCount' => ['Detects a cloned authenticator.', 'Until removed, two-factor is reset or the account is deleted.'],
            'backupEligible' => ['Whether the passkey can be synced.', 'Until removed, two-factor is reset or the account is deleted.'],
            'backupStatus' => ['Whether the passkey is synced.', 'Until removed, two-factor is reset or the account is deleted.'],
            'uvInitialized' => ['Whether the authenticator verifies the user.', 'Until removed, two-factor is reset or the account is deleted.'],
            'createdAt' => ['When it was added.', 'Until removed, two-factor is reset or the account is deleted.'],
            'lastUsedAt' => ['When it was last used.', 'Until removed, two-factor is reset or the account is deleted.'],
            'lastChallengeAt' => ['Stops a passkey answer being used twice.', 'Until removed, two-factor is reset or the account is deleted.'],
        ],
        TwoFactorRecoveryCode::class => [
            'hash' => ['Hash of an unused recovery code; never exported.', 'Until used, replaced, two-factor is reset or the account is deleted.'],
            'user' => ['The account it recovers.', 'Until used, replaced, two-factor is reset or the account is deleted.'],
            'createdAt' => ['When it was issued.', 'Until used, replaced, two-factor is reset or the account is deleted.'],
        ],
        AttemptCount::class => [
            'key' => ['SHA-256 hash of the username, user id or network address being throttled.', 'One day after its window starts.'],
            'count' => ['Attempts in the window.', 'One day after its window starts.'],
            'windowStart' => ['When the window started.', 'One day after its window starts.'],
        ],
    ];
}
