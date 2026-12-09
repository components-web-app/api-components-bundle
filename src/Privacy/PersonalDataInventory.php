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
    public const null NEVER = null;

    private const string ACCOUNT = 'Until the account is deleted.';
    private const string WITH_ACCOUNT = 'Deleted with the account.';
    private const string AUDIT = 'audit_log.max_age_days (365 days by default), then deleted by silverback:api-components:purge-audit-log.';
    private const string HISTORY = 'change_history.max_age_days (30 days by default); the user link is cleared when the account is deleted.';
    private const string ASSISTANT_REQUEST = 'Minutes, until it expires; deleted by silverback:api-components:purge-assistant-connections.';
    private const string ASSISTANT_CONNECTION = 'Until the assistant is disconnected or the account is deleted.';
    private const string SSO_REQUEST = 'Minutes, until it expires; deleted when the next sign-in starts.';

    /**
     * @var array<class-string, array<string, array{string, string, ?string}>>
     */
    public const array ENTRIES = [
        AbstractUser::class => [
            'id' => ['Identifies the account.', self::ACCOUNT, 'user.id'],
            'username' => ['Signs in and names the account.', self::ACCOUNT, 'user.username'],
            'emailAddress' => ['Signs in and receives account emails.', self::ACCOUNT, 'user.emailAddress'],
            'emailAddressVerified' => ['Whether the email address was proven.', self::ACCOUNT, 'user.emailAddressVerified'],
            'emailAddressVerifyToken' => ['Hash of the pending verification link token.', 'Until the address is verified.', self::NEVER],
            'emailAddressVerificationRequestedAt' => ['Throttles verification emails.', self::ACCOUNT, 'user.emailAddressVerificationRequestedAt'],
            'emailLastUpdatedAt' => ['When the email address last changed.', self::ACCOUNT, 'user.emailLastUpdatedAt'],
            'newEmailAddress' => ['A requested email address awaiting confirmation.', 'Until confirmed or cancelled.', 'user.newEmailAddress'],
            'newEmailConfirmationToken' => ['Hash of the pending change link token.', 'Until confirmed or cancelled.', self::NEVER],
            'newEmailAddressChangeRequestedAt' => ['Throttles change confirmation emails.', self::ACCOUNT, 'user.newEmailAddressChangeRequestedAt'],
            'roles' => ['What the account may do.', self::ACCOUNT, 'user.roles'],
            'enabled' => ['Whether the account may sign in.', self::ACCOUNT, 'user.enabled'],
            'password' => ['Password hash.', self::ACCOUNT, self::NEVER],
            'passwordUpdatedAt' => ['When the password last changed.', self::ACCOUNT, 'user.passwordUpdatedAt'],
            'newPasswordConfirmationToken' => ['Hash of the pending password reset token.', 'Until the reset is used or replaced.', self::NEVER],
            'passwordRequestedAt' => ['Throttles password reset emails.', self::ACCOUNT, 'user.passwordRequestedAt'],
            'adminPreferences' => ['The user\'s own admin interface preferences.', self::ACCOUNT, 'user.adminPreferences'],
            'idleTimeoutMinutes' => ['How long a session may stay idle.', self::ACCOUNT, 'user.idleTimeoutMinutes'],
            'twoFactorEnabled' => ['Whether two-factor sign-in is on.', self::ACCOUNT, 'user.twoFactorEnabled'],
            'twoFactorSecret' => ['Encrypted authenticator app secret.', 'Until two-factor is turned off or reset.', self::NEVER],
            'twoFactorLastTotpStep' => ['Stops an authenticator code being used twice.', self::ACCOUNT, 'twoFactor.lastTotpStep'],
            'twoFactorStamp' => ['Revokes trusted devices and proofs when it changes.', self::ACCOUNT, self::NEVER],
            'ssoOnly' => ['Whether the account signs in only with a provider.', self::ACCOUNT, 'user.ssoOnly'],
            'createdAt' => ['When the account was created.', self::ACCOUNT, 'user.createdAt'],
            'modifiedAt' => ['When the account last changed.', self::ACCOUNT, 'user.modifiedAt'],
        ],
        AbstractRefreshToken::class => [
            'id' => ['Identifies the session.', self::WITH_ACCOUNT, self::NEVER],
            'user' => ['The account the session belongs to.', self::WITH_ACCOUNT, 'sessions'],
            'createdAt' => ['When the session started.', self::WITH_ACCOUNT, 'sessions[].createdAt'],
            'expiresAt' => ['When the session ends.', self::WITH_ACCOUNT, 'sessions[].expiresAt'],
            'lastActivityAt' => ['When the session last refreshed, to end an idle session.', self::WITH_ACCOUNT, 'sessions[].lastActivityAt'],
            'version' => ['Guards concurrent refreshes.', self::WITH_ACCOUNT, self::NEVER],
            'sessionId' => ['Links each JWT to its session.', self::WITH_ACCOUNT, self::NEVER],
        ],
        AuditLogEntry::class => [
            'id' => ['Identifies the entry.', self::AUDIT, 'auditLog[].id'],
            'sequence' => ['Orders entries.', self::AUDIT, self::NEVER],
            'createdAt' => ['When the event happened.', self::AUDIT, 'auditLog[].createdAt'],
            'event' => ['What happened.', self::AUDIT, 'auditLog[].event'],
            'outcome' => ['Whether it succeeded.', self::AUDIT, 'auditLog[].outcome'],
            'reason' => ['Why it failed or ended.', self::AUDIT, 'auditLog[].reason'],
            'source' => ['Console, anonymous, user or assistant.', self::AUDIT, 'auditLog[].source'],
            'actorId' => ['Who did it.', self::AUDIT, 'auditLog[].actor'],
            'actorUsername' => ['Who did it, as they were named then.', self::AUDIT, 'auditLog[].actor'],
            'assistantId' => ['The assistant connection that did it.', self::AUDIT, 'auditLog[].assistant'],
            'assistantName' => ['The assistant that did it.', self::AUDIT, 'auditLog[].assistant'],
            'targetIri' => ['What it was done to.', self::AUDIT, 'auditLog[].target'],
            'targetType' => ['The kind of target.', self::AUDIT, 'auditLog[].target'],
            'targetLabel' => ['The target\'s name at the time (a username for a user).', self::AUDIT, 'auditLog[].target'],
            'clientAddress' => ['The network address it came from.', 'audit_log.client_address_max_age_days (90 days by default), then cleared.', 'auditLog[].clientAddress'],
            'userAgent' => ['The browser or client it came from.', self::AUDIT, 'auditLog[].userAgent'],
            'attemptFingerprint' => ['Keyed hash of the username tried in a failed sign-in.', self::AUDIT, 'auditLog[].attemptFingerprint'],
        ],
        ChangeHistoryEntry::class => [
            'id' => ['Identifies the entry.', self::HISTORY, self::NEVER],
            'user' => ['Who made the change.', self::HISTORY, 'changeHistory'],
            'username' => ['Who made the change, as they were named then.', self::HISTORY, 'changeHistory[].username'],
            'agentId' => ['The assistant connection that made it.', self::HISTORY, 'changeHistory[].assistant'],
            'agentName' => ['The assistant that made it.', self::HISTORY, 'changeHistory[].assistant'],
            'resourceIri' => ['What was changed.', self::HISTORY, 'changeHistory[].resource'],
            'resourceId' => ['What was changed.', self::HISTORY, self::NEVER],
            'resourceClass' => ['The kind of resource.', self::HISTORY, 'changeHistory[].resourceClass'],
            'kind' => ['Created, updated or deleted.', self::HISTORY, 'changeHistory[].kind'],
            'label' => ['The resource\'s name at the time.', self::HISTORY, 'changeHistory[].label'],
            'before' => ['The content before the change.', self::HISTORY, self::NEVER],
            'after' => ['The content after the change.', self::HISTORY, self::NEVER],
            'restoredFrom' => ['The entry a restore came from.', self::HISTORY, self::NEVER],
            'changeCount' => ['Edits merged into the entry.', self::HISTORY, 'changeHistory[].changeCount'],
            'sequence' => ['Orders entries.', self::HISTORY, self::NEVER],
            'createdAt' => ['When the change started.', self::HISTORY, 'changeHistory[].createdAt'],
            'modifiedAt' => ['When the change last grew.', self::HISTORY, 'changeHistory[].modifiedAt'],
        ],
        AssistantConnection::class => [
            'id' => ['Identifies the connection.', self::ASSISTANT_CONNECTION, 'assistantConnections[].id'],
            'user' => ['The account the assistant acts for.', self::ASSISTANT_CONNECTION, 'assistantConnections'],
            'clientName' => ['The assistant\'s name.', self::ASSISTANT_CONNECTION, 'assistantConnections[].clientName'],
            'clientHost' => ['Where the assistant is registered.', self::ASSISTANT_CONNECTION, 'assistantConnections[].clientHost'],
            'redirectHost' => ['Where the assistant receives sign-in codes.', self::ASSISTANT_CONNECTION, self::NEVER],
            'redirectUri' => ['Where the assistant receives sign-in codes.', self::ASSISTANT_CONNECTION, 'assistantConnections[].redirectUri'],
            'resource' => ['The API the connection is for.', self::ASSISTANT_CONNECTION, 'assistantConnections[].resource'],
            'liveChanges' => ['Whether the assistant may change live content.', self::ASSISTANT_CONNECTION, 'assistantConnections[].liveChanges'],
            'createdAt' => ['When it was connected.', self::ASSISTANT_CONNECTION, 'assistantConnections[].createdAt'],
            'lastUsedAt' => ['When it was last used.', self::ASSISTANT_CONNECTION, 'assistantConnections[].lastUsedAt'],
        ],
        AssistantAllowedHost::class => [
            'id' => ['Identifies the entry.', 'Until removed or the account is deleted.', self::NEVER],
            'user' => ['The account that allowed the host.', 'Until removed or the account is deleted.', 'assistantAllowedHosts'],
            'host' => ['An assistant host the user allowed.', 'Until removed or the account is deleted.', 'assistantAllowedHosts[]'],
        ],
        AssistantCredential::class => [
            'hash' => ['Hash of an access or refresh token.', 'Until it expires; deleted by silverback:api-components:purge-assistant-connections.', self::NEVER],
            'connection' => ['The connection the token belongs to.', 'Until it expires; deleted by silverback:api-components:purge-assistant-connections.', self::NEVER],
            'type' => ['Access or refresh token.', 'Until it expires; deleted by silverback:api-components:purge-assistant-connections.', self::NEVER],
            'usedAt' => ['Stops a refresh token being used twice.', 'Until it expires; deleted by silverback:api-components:purge-assistant-connections.', self::NEVER],
            'expiresAt' => ['When the token expires.', 'Until it expires; deleted by silverback:api-components:purge-assistant-connections.', self::NEVER],
        ],
        AssistantAuthorizationRequest::class => [
            'id' => ['Identifies the sign-in request.', self::ASSISTANT_REQUEST, self::NEVER],
            'secretHash' => ['Hash of the request secret.', self::ASSISTANT_REQUEST, self::NEVER],
            'clientId' => ['The assistant asking.', self::ASSISTANT_REQUEST, self::NEVER],
            'clientName' => ['The assistant asking.', self::ASSISTANT_REQUEST, self::NEVER],
            'clientHost' => ['The assistant asking.', self::ASSISTANT_REQUEST, self::NEVER],
            'redirectUri' => ['Where the code goes.', self::ASSISTANT_REQUEST, self::NEVER],
            'redirectHost' => ['Where the code goes.', self::ASSISTANT_REQUEST, self::NEVER],
            'codeChallenge' => ['PKCE challenge.', self::ASSISTANT_REQUEST, self::NEVER],
            'state' => ['The assistant\'s state value.', self::ASSISTANT_REQUEST, self::NEVER],
            'resource' => ['The API asked for.', self::ASSISTANT_REQUEST, self::NEVER],
            'isRefused' => ['Whether the user refused it.', self::ASSISTANT_REQUEST, self::NEVER],
            'decidedAt' => ['When the user decided.', self::ASSISTANT_REQUEST, self::NEVER],
            'expiresAt' => ['When the request expires.', self::ASSISTANT_REQUEST, self::NEVER],
        ],
        SsoIdentity::class => [
            'id' => ['Identifies the link.', 'Until unlinked or the account is deleted.', self::NEVER],
            'user' => ['The account the provider identity signs in to.', 'Until unlinked or the account is deleted.', 'ssoIdentities'],
            'provider' => ['Google, Microsoft or GitHub.', 'Until unlinked or the account is deleted.', 'ssoIdentities[].provider'],
            'subject' => ['The provider\'s identifier for the person.', 'Until unlinked or the account is deleted.', 'ssoIdentities[].subject'],
            'emailAddress' => ['The email address the provider last gave.', 'Until unlinked or the account is deleted.', 'ssoIdentities[].emailAddress'],
            'autoLinked' => ['Whether it was linked by email address rather than by the user.', 'Until unlinked or the account is deleted.', 'ssoIdentities[].autoLinked'],
            'createdAt' => ['When it was linked.', 'Until unlinked or the account is deleted.', 'ssoIdentities[].createdAt'],
            'lastUsedAt' => ['When it was last used to sign in.', 'Until unlinked or the account is deleted.', 'ssoIdentities[].lastUsedAt'],
        ],
        SsoAuthorizationRequest::class => [
            'stateHash' => ['Hash of the sign-in state.', self::SSO_REQUEST, self::NEVER],
            'provider' => ['The provider being signed in with.', self::SSO_REQUEST, self::NEVER],
            'purpose' => ['Sign-in, link or reauthentication.', self::SSO_REQUEST, self::NEVER],
            'codeVerifier' => ['PKCE verifier.', self::SSO_REQUEST, self::NEVER],
            'nonce' => ['Binds the provider\'s token to the request.', self::SSO_REQUEST, self::NEVER],
            'redirectPath' => ['Where to land afterwards.', self::SSO_REQUEST, self::NEVER],
            'userId' => ['The signed-in user linking or reauthenticating.', self::SSO_REQUEST, self::NEVER],
            'expiresAt' => ['When the request expires.', self::SSO_REQUEST, self::NEVER],
        ],
        TwoFactorPasskey::class => [
            'id' => ['Identifies the passkey.', 'Until removed, two-factor is reset or the account is deleted.', self::NEVER],
            'user' => ['The account it signs in to.', 'Until removed, two-factor is reset or the account is deleted.', 'twoFactor.passkeys'],
            'name' => ['The name the user gave it.', 'Until removed, two-factor is reset or the account is deleted.', 'twoFactor.passkeys[].name'],
            'credentialId' => ['The authenticator\'s credential id.', 'Until removed, two-factor is reset or the account is deleted.', self::NEVER],
            'publicKey' => ['Verifies the passkey.', 'Until removed, two-factor is reset or the account is deleted.', self::NEVER],
            'userHandle' => ['The random handle the authenticator holds.', 'Until removed, two-factor is reset or the account is deleted.', self::NEVER],
            'aaguid' => ['The authenticator model.', 'Until removed, two-factor is reset or the account is deleted.', 'twoFactor.passkeys[].aaguid'],
            'transports' => ['How the authenticator connects.', 'Until removed, two-factor is reset or the account is deleted.', 'twoFactor.passkeys[].transports'],
            'signCount' => ['Detects a cloned authenticator.', 'Until removed, two-factor is reset or the account is deleted.', 'twoFactor.passkeys[].signCount'],
            'backupEligible' => ['Whether the passkey can be synced.', 'Until removed, two-factor is reset or the account is deleted.', 'twoFactor.passkeys[].backupEligible'],
            'backupStatus' => ['Whether the passkey is synced.', 'Until removed, two-factor is reset or the account is deleted.', 'twoFactor.passkeys[].backupStatus'],
            'uvInitialized' => ['Whether the authenticator verifies the user.', 'Until removed, two-factor is reset or the account is deleted.', 'twoFactor.passkeys[].uvInitialized'],
            'createdAt' => ['When it was added.', 'Until removed, two-factor is reset or the account is deleted.', 'twoFactor.passkeys[].createdAt'],
            'lastUsedAt' => ['When it was last used.', 'Until removed, two-factor is reset or the account is deleted.', 'twoFactor.passkeys[].lastUsedAt'],
            'lastChallengeAt' => ['Stops a passkey answer being used twice.', 'Until removed, two-factor is reset or the account is deleted.', 'twoFactor.passkeys[].lastChallengeAt'],
        ],
        TwoFactorRecoveryCode::class => [
            'hash' => ['Hash of an unused recovery code.', 'Until used, replaced, two-factor is reset or the account is deleted.', self::NEVER],
            'user' => ['The account it recovers.', 'Until used, replaced, two-factor is reset or the account is deleted.', 'twoFactor.recoveryCodesRemaining'],
            'createdAt' => ['When it was issued.', 'Until used, replaced, two-factor is reset or the account is deleted.', self::NEVER],
        ],
        AttemptCount::class => [
            'key' => ['SHA-256 hash of the username, user id or network address being throttled.', 'One day after its window starts.', self::NEVER],
            'count' => ['Attempts in the window.', 'One day after its window starts.', self::NEVER],
            'windowStart' => ['When the window started.', 'One day after its window starts.', self::NEVER],
        ],
    ];
}
