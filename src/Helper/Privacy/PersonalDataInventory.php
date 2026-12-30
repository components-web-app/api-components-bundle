<?php

/*
 * This file is part of the CWA API Bundle
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Cwa\ApiBundle\Helper\Privacy;

use Cwa\ApiBundle\ChangeHistory\Entity\ChangeHistoryContributor;
use Cwa\ApiBundle\ChangeHistory\Entity\ChangeHistoryEntry;
use Cwa\ApiBundle\Entity\AuditLog\AuditLogEntry;
use Cwa\ApiBundle\Entity\Core\AbstractRefreshToken;
use Cwa\ApiBundle\Entity\Security\AttemptCount;
use Cwa\ApiBundle\Entity\Security\IdempotencyKey;
use Cwa\ApiBundle\Entity\Sso\SsoAuthorizationRequest;
use Cwa\ApiBundle\Entity\Sso\SsoIdentity;
use Cwa\ApiBundle\Entity\TwoFactor\TwoFactorPasskey;
use Cwa\ApiBundle\Entity\TwoFactor\TwoFactorRecoveryCode;
use Cwa\ApiBundle\Entity\User\AbstractUser;
use Cwa\ApiBundle\Mcp\SignIn\Entity\AssistantAllowedHost;
use Cwa\ApiBundle\Mcp\SignIn\Entity\AssistantAuthorizationRequest;
use Cwa\ApiBundle\Mcp\SignIn\Entity\AssistantConnection;
use Cwa\ApiBundle\Mcp\SignIn\Entity\AssistantCredential;

final class PersonalDataInventory
{
    public const null NEVER = null;
    public const string DELETED = 'deleted';
    public const string PSEUDONYMISED = 'pseudonymised';
    public const string CLEARED = 'cleared';
    public const string SCRUBBED = 'scrubbed';
    public const string KEPT = 'kept: ';
    private const string KEPT_AUDIT = self::KEPT . 'the security record outlives the account until audit_log.max_age_days, for security and the establishment, exercise or defence of legal claims (GDPR Art. 17(3)(e) and Recital 49), and names no one once pseudonymised.';
    private const string KEPT_AUDIT_ID = self::KEPT . 'a random id that names no one once the account is gone, kept until audit_log.max_age_days for security and the establishment, exercise or defence of legal claims (GDPR Art. 17(3)(e) and Recital 49); forgetting a deleted user finds their entries by it.';
    private const string KEPT_HISTORY = self::KEPT . 'the edit stays restorable; it names no one once the user is forgotten.';
    private const string KEPT_REQUEST = self::KEPT . 'expires within minutes.';
    private const string KEPT_THROTTLE = self::KEPT . 'a keyed hash that expires a day after its window starts.';
    private const string KEPT_IDEMPOTENCY = self::KEPT . 'names the user only by a keyed hash and is deleted a day after the request.';
    private const string KEPT_IDEMPOTENCY_RESPONSE = self::KEPT . 'is a copy of a response already sent to the user, replayed only to them, and is deleted a day after the request.';

    private const string ACCOUNT = 'Until the account is deleted.';
    private const string WITH_ACCOUNT = 'Deleted with the account.';
    private const string AUDIT = 'audit_log.max_age_days (365 days by default), then deleted by cwa:api:purge-audit-log; after the account is deleted, kept pseudonymised until then for security and the establishment, exercise or defence of legal claims (GDPR Art. 17(3)(e) and Recital 49).';
    private const string HISTORY = 'change_history.max_age_days (30 days by default); the user link is cleared when the account is deleted.';
    private const string ASSISTANT_REQUEST = 'Minutes, until it expires; deleted by cwa:api:purge-assistant-connections.';
    private const string ASSISTANT_CONNECTION = 'Until the assistant is disconnected or the account is deleted.';
    private const string SSO_REQUEST = 'Minutes, until it expires; deleted when the next sign-in starts.';

    /**
     * @var array<class-string, array<string, array{string, string, ?string, string}>>
     */
    public const array ENTRIES = [
        AbstractUser::class => [
            'id' => ['Identifies the account.', self::ACCOUNT, 'user.id', self::DELETED],
            'username' => ['Signs in and names the account.', self::ACCOUNT, 'user.username', self::DELETED],
            'emailAddress' => ['Signs in and receives account emails.', self::ACCOUNT, 'user.emailAddress', self::DELETED],
            'emailAddressVerified' => ['Whether the email address was proven.', self::ACCOUNT, 'user.emailAddressVerified', self::DELETED],
            'emailAddressVerifyToken' => ['Hash of the pending verification link token.', 'Until the address is verified.', self::NEVER, self::DELETED],
            'emailAddressVerificationRequestedAt' => ['Throttles verification emails.', self::ACCOUNT, 'user.emailAddressVerificationRequestedAt', self::DELETED],
            'emailLastUpdatedAt' => ['When the email address last changed.', self::ACCOUNT, 'user.emailLastUpdatedAt', self::DELETED],
            'newEmailAddress' => ['A requested email address awaiting confirmation.', 'Until confirmed or cancelled.', 'user.newEmailAddress', self::DELETED],
            'newEmailConfirmationToken' => ['Hash of the pending change link token.', 'Until confirmed or cancelled.', self::NEVER, self::DELETED],
            'newEmailAddressChangeRequestedAt' => ['Throttles change confirmation emails.', self::ACCOUNT, 'user.newEmailAddressChangeRequestedAt', self::DELETED],
            'roles' => ['What the account may do.', self::ACCOUNT, 'user.roles', self::DELETED],
            'enabled' => ['Whether the account may sign in.', self::ACCOUNT, 'user.enabled', self::DELETED],
            'password' => ['Password hash.', self::ACCOUNT, self::NEVER, self::DELETED],
            'passwordUpdatedAt' => ['When the password last changed.', self::ACCOUNT, 'user.passwordUpdatedAt', self::DELETED],
            'newPasswordConfirmationToken' => ['Hash of the pending password reset token.', 'Until the reset is used or replaced.', self::NEVER, self::DELETED],
            'passwordRequestedAt' => ['Throttles password reset emails.', self::ACCOUNT, 'user.passwordRequestedAt', self::DELETED],
            'adminPreferences' => ['The user\'s own admin interface preferences.', self::ACCOUNT, 'user.adminPreferences', self::DELETED],
            'idleTimeoutMinutes' => ['How long a session may stay idle.', self::ACCOUNT, 'user.idleTimeoutMinutes', self::DELETED],
            'twoFactorEnabled' => ['Whether two-factor sign-in is on.', self::ACCOUNT, 'user.twoFactorEnabled', self::DELETED],
            'twoFactorSecret' => ['Encrypted authenticator app secret.', 'Until two-factor is turned off or reset.', self::NEVER, self::DELETED],
            'twoFactorLastTotpStep' => ['Stops an authenticator code being used twice.', self::ACCOUNT, 'twoFactor.lastTotpStep', self::DELETED],
            'twoFactorStamp' => ['Revokes trusted devices and proofs when it changes.', self::ACCOUNT, self::NEVER, self::DELETED],
            'twoFactorSetupSkippedAt' => ['When the user chose to set up two-factor sign-in later.', 'Until two-factor is turned on or reset, or the account is deleted.', 'twoFactor.setupSkippedAt', self::DELETED],
            'ssoOnly' => ['Whether the account signs in only with a provider.', self::ACCOUNT, 'user.ssoOnly', self::DELETED],
            'createdAt' => ['When the account was created.', self::ACCOUNT, 'user.createdAt', self::DELETED],
            'modifiedAt' => ['When the account last changed.', self::ACCOUNT, 'user.modifiedAt', self::DELETED],
        ],
        AbstractRefreshToken::class => [
            'id' => ['Identifies the session.', self::WITH_ACCOUNT, self::NEVER, self::DELETED],
            'user' => ['The account the session belongs to.', self::WITH_ACCOUNT, 'sessions', self::DELETED],
            'createdAt' => ['When the session started.', self::WITH_ACCOUNT, 'sessions[].createdAt', self::DELETED],
            'expiresAt' => ['When the session ends.', self::WITH_ACCOUNT, 'sessions[].expiresAt', self::DELETED],
            'lastActivityAt' => ['When the session last refreshed, to end an idle session.', self::WITH_ACCOUNT, 'sessions[].lastActivityAt', self::DELETED],
            'version' => ['Guards concurrent refreshes.', self::WITH_ACCOUNT, self::NEVER, self::DELETED],
            'sessionId' => ['Links each JWT to its session.', self::WITH_ACCOUNT, self::NEVER, self::DELETED],
        ],
        AuditLogEntry::class => [
            'id' => ['Identifies the entry.', self::AUDIT, 'auditLog[].id', self::KEPT_AUDIT],
            'sequence' => ['Orders entries.', self::AUDIT, self::NEVER, self::KEPT_AUDIT],
            'createdAt' => ['When the event happened.', self::AUDIT, 'auditLog[].createdAt', self::KEPT_AUDIT],
            'event' => ['What happened.', self::AUDIT, 'auditLog[].event', self::KEPT_AUDIT],
            'outcome' => ['Whether it succeeded.', self::AUDIT, 'auditLog[].outcome', self::KEPT_AUDIT],
            'reason' => ['Why it failed or ended.', self::AUDIT, 'auditLog[].reason', self::KEPT_AUDIT],
            'source' => ['Console, anonymous, user or assistant.', self::AUDIT, 'auditLog[].source', self::KEPT_AUDIT],
            'actorId' => ['Who did it.', self::AUDIT, 'auditLog[].actor', self::KEPT_AUDIT_ID],
            'actorUsername' => ['Who did it, as they were named then.', self::AUDIT, 'auditLog[].actor', self::PSEUDONYMISED],
            'assistantId' => ['The assistant connection that did it.', self::AUDIT, 'auditLog[].assistant', self::KEPT_AUDIT],
            'assistantName' => ['The assistant that did it.', self::AUDIT, 'auditLog[].assistant', self::KEPT_AUDIT],
            'targetIri' => ['What it was done to.', self::AUDIT, 'auditLog[].target', self::KEPT_AUDIT_ID],
            'targetType' => ['The kind of target.', self::AUDIT, 'auditLog[].target', self::KEPT_AUDIT],
            'targetLabel' => ['The target\'s name at the time (a username for a user).', self::AUDIT, 'auditLog[].target', self::PSEUDONYMISED],
            'clientAddress' => ['The network address it came from.', 'audit_log.client_address_max_age_days (90 days by default), then cleared.', 'auditLog[].clientAddress', self::CLEARED],
            'userAgent' => ['The browser or client it came from.', self::AUDIT, 'auditLog[].userAgent', self::CLEARED],
            'attemptFingerprint' => ['Keyed hash of the username tried in a failed sign-in.', self::AUDIT, 'auditLog[].attemptFingerprint', self::CLEARED],
            'impersonatorId' => ['Who was acting as the actor (switch_user).', self::AUDIT, 'auditLog[].impersonatedBy', self::CLEARED],
            'impersonatorUsername' => ['Who was acting as the actor, as they were named then.', self::AUDIT, 'auditLog[].impersonatedBy', self::PSEUDONYMISED],
        ],
        ChangeHistoryEntry::class => [
            'id' => ['Identifies the entry.', self::HISTORY, self::NEVER, self::KEPT_HISTORY],
            'user' => ['Who made the change.', self::HISTORY, 'changeHistory', self::CLEARED],
            'username' => ['Who made the change, as they were named then.', self::HISTORY, 'changeHistory[].username', self::PSEUDONYMISED],
            'agentId' => ['The assistant connection that made it.', self::HISTORY, 'changeHistory[].assistant', self::KEPT_HISTORY],
            'agentName' => ['The assistant that made it.', self::HISTORY, 'changeHistory[].assistant', self::CLEARED],
            'resourceIri' => ['What was changed.', self::HISTORY, 'changeHistory[].resource', self::KEPT_HISTORY],
            'resourceId' => ['What was changed.', self::HISTORY, self::NEVER, self::KEPT_HISTORY],
            'resourceClass' => ['The kind of resource.', self::HISTORY, 'changeHistory[].resourceClass', self::KEPT_HISTORY],
            'kind' => ['Created, updated or deleted.', self::HISTORY, 'changeHistory[].kind', self::KEPT_HISTORY],
            'label' => ['The resource\'s name at the time, or the start of its text.', self::HISTORY, 'changeHistory[].label', self::KEPT_HISTORY],
            'before' => ['The content before the change.', self::HISTORY, self::NEVER, self::SCRUBBED],
            'after' => ['The content after the change.', self::HISTORY, self::NEVER, self::SCRUBBED],
            'restoredFrom' => ['The entry a restore came from.', self::HISTORY, self::NEVER, self::SCRUBBED],
            'changeCount' => ['Edits merged into the entry.', self::HISTORY, 'changeHistory[].changeCount', self::KEPT_HISTORY],
            'sequence' => ['Orders entries.', self::HISTORY, self::NEVER, self::KEPT_HISTORY],
            'createdAt' => ['When the change started.', self::HISTORY, 'changeHistory[].createdAt', self::KEPT_HISTORY],
            'modifiedAt' => ['When the change last grew.', self::HISTORY, 'changeHistory[].modifiedAt', self::KEPT_HISTORY],
        ],
        ChangeHistoryContributor::class => [
            'id' => ['Identifies the contribution.', self::HISTORY, self::NEVER, self::KEPT_HISTORY],
            'entry' => ['The change they contributed to.', self::HISTORY, 'changeHistoryContributions[].resource', self::KEPT_HISTORY],
            'user' => ['Who a co-editing service vouched typed part of the change.', self::HISTORY, 'changeHistoryContributions', self::CLEARED],
            'username' => ['Who typed part of the change, as they were named then.', self::HISTORY, 'changeHistoryContributions[].username', self::PSEUDONYMISED],
        ],
        AssistantConnection::class => [
            'id' => ['Identifies the connection.', self::ASSISTANT_CONNECTION, 'assistantConnections[].id', self::DELETED],
            'user' => ['The account the assistant acts for.', self::ASSISTANT_CONNECTION, 'assistantConnections', self::DELETED],
            'clientName' => ['The assistant\'s name.', self::ASSISTANT_CONNECTION, 'assistantConnections[].clientName', self::DELETED],
            'clientHost' => ['Where the assistant is registered.', self::ASSISTANT_CONNECTION, 'assistantConnections[].clientHost', self::DELETED],
            'redirectHost' => ['Where the assistant receives sign-in codes.', self::ASSISTANT_CONNECTION, self::NEVER, self::DELETED],
            'redirectUri' => ['Where the assistant receives sign-in codes.', self::ASSISTANT_CONNECTION, 'assistantConnections[].redirectUri', self::DELETED],
            'resource' => ['The API the connection is for.', self::ASSISTANT_CONNECTION, 'assistantConnections[].resource', self::DELETED],
            'liveChanges' => ['Whether the assistant may change live content.', self::ASSISTANT_CONNECTION, 'assistantConnections[].liveChanges', self::DELETED],
            'createdAt' => ['When it was connected.', self::ASSISTANT_CONNECTION, 'assistantConnections[].createdAt', self::DELETED],
            'lastUsedAt' => ['When it was last used.', self::ASSISTANT_CONNECTION, 'assistantConnections[].lastUsedAt', self::DELETED],
        ],
        AssistantAllowedHost::class => [
            'id' => ['Identifies the entry.', 'Until removed or the account is deleted.', self::NEVER, self::DELETED],
            'user' => ['The account that allowed the host.', 'Until removed or the account is deleted.', 'assistantAllowedHosts', self::DELETED],
            'host' => ['An assistant host the user allowed.', 'Until removed or the account is deleted.', 'assistantAllowedHosts[]', self::DELETED],
        ],
        AssistantCredential::class => [
            'hash' => ['Hash of an access or refresh token.', 'Until it expires; deleted by cwa:api:purge-assistant-connections.', self::NEVER, self::DELETED],
            'connection' => ['The connection the token belongs to.', 'Until it expires; deleted by cwa:api:purge-assistant-connections.', self::NEVER, self::DELETED],
            'type' => ['Access or refresh token.', 'Until it expires; deleted by cwa:api:purge-assistant-connections.', self::NEVER, self::DELETED],
            'usedAt' => ['Stops a refresh token being used twice.', 'Until it expires; deleted by cwa:api:purge-assistant-connections.', self::NEVER, self::DELETED],
            'expiresAt' => ['When the token expires.', 'Until it expires; deleted by cwa:api:purge-assistant-connections.', self::NEVER, self::DELETED],
        ],
        AssistantAuthorizationRequest::class => [
            'id' => ['Identifies the sign-in request.', self::ASSISTANT_REQUEST, self::NEVER, self::KEPT_REQUEST],
            'secretHash' => ['Hash of the request secret.', self::ASSISTANT_REQUEST, self::NEVER, self::KEPT_REQUEST],
            'clientId' => ['The assistant asking.', self::ASSISTANT_REQUEST, self::NEVER, self::KEPT_REQUEST],
            'clientName' => ['The assistant asking.', self::ASSISTANT_REQUEST, self::NEVER, self::KEPT_REQUEST],
            'clientHost' => ['The assistant asking.', self::ASSISTANT_REQUEST, self::NEVER, self::KEPT_REQUEST],
            'redirectUri' => ['Where the code goes.', self::ASSISTANT_REQUEST, self::NEVER, self::KEPT_REQUEST],
            'redirectHost' => ['Where the code goes.', self::ASSISTANT_REQUEST, self::NEVER, self::KEPT_REQUEST],
            'codeChallenge' => ['PKCE challenge.', self::ASSISTANT_REQUEST, self::NEVER, self::KEPT_REQUEST],
            'state' => ['The assistant\'s state value.', self::ASSISTANT_REQUEST, self::NEVER, self::KEPT_REQUEST],
            'resource' => ['The API asked for.', self::ASSISTANT_REQUEST, self::NEVER, self::KEPT_REQUEST],
            'isRefused' => ['Whether the user refused it.', self::ASSISTANT_REQUEST, self::NEVER, self::KEPT_REQUEST],
            'decidedAt' => ['When the user decided.', self::ASSISTANT_REQUEST, self::NEVER, self::KEPT_REQUEST],
            'expiresAt' => ['When the request expires.', self::ASSISTANT_REQUEST, self::NEVER, self::KEPT_REQUEST],
        ],
        SsoIdentity::class => [
            'id' => ['Identifies the link.', 'Until unlinked or the account is deleted.', self::NEVER, self::DELETED],
            'user' => ['The account the provider identity signs in to.', 'Until unlinked or the account is deleted.', 'ssoIdentities', self::DELETED],
            'provider' => ['Google, Microsoft or GitHub.', 'Until unlinked or the account is deleted.', 'ssoIdentities[].provider', self::DELETED],
            'subject' => ['The provider\'s identifier for the person.', 'Until unlinked or the account is deleted.', 'ssoIdentities[].subject', self::DELETED],
            'emailAddress' => ['The email address the provider last gave.', 'Until unlinked or the account is deleted.', 'ssoIdentities[].emailAddress', self::DELETED],
            'autoLinked' => ['Whether it was linked by email address rather than by the user.', 'Until unlinked or the account is deleted.', 'ssoIdentities[].autoLinked', self::DELETED],
            'createdAt' => ['When it was linked.', 'Until unlinked or the account is deleted.', 'ssoIdentities[].createdAt', self::DELETED],
            'lastUsedAt' => ['When it was last used to sign in.', 'Until unlinked or the account is deleted.', 'ssoIdentities[].lastUsedAt', self::DELETED],
        ],
        SsoAuthorizationRequest::class => [
            'stateHash' => ['Hash of the sign-in state.', self::SSO_REQUEST, self::NEVER, self::KEPT_REQUEST],
            'provider' => ['The provider being signed in with.', self::SSO_REQUEST, self::NEVER, self::KEPT_REQUEST],
            'purpose' => ['Sign-in, link or reauthentication.', self::SSO_REQUEST, self::NEVER, self::KEPT_REQUEST],
            'codeVerifier' => ['PKCE verifier.', self::SSO_REQUEST, self::NEVER, self::KEPT_REQUEST],
            'nonce' => ['Binds the provider\'s token to the request.', self::SSO_REQUEST, self::NEVER, self::KEPT_REQUEST],
            'redirectPath' => ['Where to land afterwards.', self::SSO_REQUEST, self::NEVER, self::KEPT_REQUEST],
            'userId' => ['The signed-in user linking or reauthenticating.', self::SSO_REQUEST, self::NEVER, self::KEPT_REQUEST],
            'expiresAt' => ['When the request expires.', self::SSO_REQUEST, self::NEVER, self::KEPT_REQUEST],
        ],
        TwoFactorPasskey::class => [
            'id' => ['Identifies the passkey.', 'Until removed, two-factor is reset or the account is deleted.', self::NEVER, self::DELETED],
            'user' => ['The account it signs in to.', 'Until removed, two-factor is reset or the account is deleted.', 'twoFactor.passkeys', self::DELETED],
            'name' => ['The name the user gave it.', 'Until removed, two-factor is reset or the account is deleted.', 'twoFactor.passkeys[].name', self::DELETED],
            'credentialId' => ['The authenticator\'s credential id.', 'Until removed, two-factor is reset or the account is deleted.', self::NEVER, self::DELETED],
            'publicKey' => ['Verifies the passkey.', 'Until removed, two-factor is reset or the account is deleted.', self::NEVER, self::DELETED],
            'userHandle' => ['The random handle the authenticator holds.', 'Until removed, two-factor is reset or the account is deleted.', self::NEVER, self::DELETED],
            'aaguid' => ['The authenticator model.', 'Until removed, two-factor is reset or the account is deleted.', 'twoFactor.passkeys[].aaguid', self::DELETED],
            'transports' => ['How the authenticator connects.', 'Until removed, two-factor is reset or the account is deleted.', 'twoFactor.passkeys[].transports', self::DELETED],
            'signCount' => ['Detects a cloned authenticator.', 'Until removed, two-factor is reset or the account is deleted.', 'twoFactor.passkeys[].signCount', self::DELETED],
            'backupEligible' => ['Whether the passkey can be synced.', 'Until removed, two-factor is reset or the account is deleted.', 'twoFactor.passkeys[].backupEligible', self::DELETED],
            'backupStatus' => ['Whether the passkey is synced.', 'Until removed, two-factor is reset or the account is deleted.', 'twoFactor.passkeys[].backupStatus', self::DELETED],
            'uvInitialized' => ['Whether the authenticator verifies the user.', 'Until removed, two-factor is reset or the account is deleted.', 'twoFactor.passkeys[].uvInitialized', self::DELETED],
            'createdAt' => ['When it was added.', 'Until removed, two-factor is reset or the account is deleted.', 'twoFactor.passkeys[].createdAt', self::DELETED],
            'lastUsedAt' => ['When it was last used.', 'Until removed, two-factor is reset or the account is deleted.', 'twoFactor.passkeys[].lastUsedAt', self::DELETED],
            'lastChallengeAt' => ['Stops a passkey answer being used twice.', 'Until removed, two-factor is reset or the account is deleted.', 'twoFactor.passkeys[].lastChallengeAt', self::DELETED],
        ],
        TwoFactorRecoveryCode::class => [
            'hash' => ['Hash of an unused recovery code.', 'Until used, replaced, two-factor is reset or the account is deleted.', self::NEVER, self::DELETED],
            'user' => ['The account it recovers.', 'Until used, replaced, two-factor is reset or the account is deleted.', 'twoFactor.recoveryCodesRemaining', self::DELETED],
            'createdAt' => ['When it was issued.', 'Until used, replaced, two-factor is reset or the account is deleted.', self::NEVER, self::DELETED],
        ],
        AttemptCount::class => [
            'key' => ['SHA-256 hash of the username, user id or network address being throttled.', 'One day after its window starts.', self::NEVER, self::KEPT_THROTTLE],
            'count' => ['Attempts in the window.', 'One day after its window starts.', self::NEVER, self::KEPT_THROTTLE],
            'windowStart' => ['When the window started.', 'One day after its window starts.', self::NEVER, self::KEPT_THROTTLE],
        ],
        IdempotencyKey::class => [
            'key' => ['The idempotency key the client sent.', 'A day after the request.', self::NEVER, self::KEPT_IDEMPOTENCY],
            'owner' => ['Keyed hash of the user who sent the request.', 'A day after the request.', self::NEVER, self::KEPT_IDEMPOTENCY],
            'fingerprint' => ['SHA-256 hash of the method, path, query string and body.', 'A day after the request.', self::NEVER, self::KEPT_IDEMPOTENCY],
            'method' => ['The request method.', 'A day after the request.', self::NEVER, self::KEPT_IDEMPOTENCY],
            'path' => ['The request path.', 'A day after the request.', self::NEVER, self::KEPT_IDEMPOTENCY],
            'resourceClass' => ['The resource class the request wrote.', 'A day after the request.', self::NEVER, self::KEPT_IDEMPOTENCY],
            'status' => ['Whether the request is in progress or completed.', 'A day after the request.', self::NEVER, self::KEPT_IDEMPOTENCY],
            'leaseToken' => ['A random token held while the request is in progress.', 'A day after the request.', self::NEVER, self::KEPT_IDEMPOTENCY],
            'leaseExpiresAt' => ['When an uncommitted request stops holding the key.', 'A day after the request.', self::NEVER, self::KEPT_IDEMPOTENCY],
            'responseStatus' => ['The status the request was answered with.', 'A day after the request.', self::NEVER, self::KEPT_IDEMPOTENCY],
            'resource' => ['The IRI of the resource the request wrote.', 'A day after the request.', self::NEVER, self::KEPT_IDEMPOTENCY],
            'version' => ['The version the request made.', 'A day after the request.', self::NEVER, self::KEPT_IDEMPOTENCY],
            'createdAt' => ['When the key was first used.', 'A day after the request.', self::NEVER, self::KEPT_IDEMPOTENCY],
            'responseHeaders' => ['The headers describing the first response\'s body.', 'A day after the request.', self::NEVER, self::KEPT_IDEMPOTENCY_RESPONSE],
            'responseBody' => ['The body of the first response, holding whatever that response held.', 'A day after the request.', self::NEVER, self::KEPT_IDEMPOTENCY_RESPONSE],
            'respondedAt' => ['When the first response was recorded.', 'A day after the request.', self::NEVER, self::KEPT_IDEMPOTENCY],
        ],
    ];
}
