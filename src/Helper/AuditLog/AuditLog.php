<?php

/*
 * This file is part of the CWA API Bundle
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Cwa\ApiBundle\Helper\AuditLog;

use ApiPlatform\Metadata\Exception\ExceptionInterface;
use ApiPlatform\Metadata\IriConverterInterface;
use Cwa\ApiBundle\Entity\Core\SiteConfigParameter;
use Cwa\ApiBundle\Entity\User\AbstractUser;
use Cwa\ApiBundle\Mcp\SignIn\Security\AssistantToken;
use Cwa\ApiBundle\Security\ClientAddressResolverInterface;
use Cwa\ApiBundle\Security\DerivedKey;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\SwitchUserToken;
use Symfony\Component\Security\Core\User\UserInterface;

final readonly class AuditLog
{
    public const string SUCCESS = 'success';
    public const string FAILURE = 'failure';
    public const array OUTCOMES = [self::SUCCESS, self::FAILURE];

    public const string SOURCE_CONSOLE = 'console';
    public const string SOURCE_ANONYMOUS = 'anonymous';
    public const string SOURCE_USER = 'user';
    public const string SOURCE_ASSISTANT = 'assistant';
    public const array SOURCES = [self::SOURCE_CONSOLE, self::SOURCE_ANONYMOUS, self::SOURCE_USER, self::SOURCE_ASSISTANT];

    public const string SIGN_IN = 'sign_in';
    public const string SIGN_OUT = 'sign_out';
    public const string STEP_UP = 'step_up';
    public const string SIGN_OUT_EVERYWHERE = 'sign_out_everywhere';
    public const string PERSONAL_DATA_EXPORTED = 'personal_data_exported';
    public const string USER_FORGOTTEN = 'user_forgotten';
    public const string SESSION_REFRESH = 'session_refresh';
    public const string PASSWORD_CHANGED = 'password_changed';
    public const string PASSWORD_RESET_REQUESTED = 'password_reset_requested';
    public const string PASSWORD_RESET_COMPLETED = 'password_reset_completed';
    public const string EMAIL_ADDRESS_CHANGE_REQUESTED = 'email_address_change_requested';
    public const string EMAIL_ADDRESS_CHANGED = 'email_address_changed';
    public const string USERNAME_CHANGED = 'username_changed';
    public const string USER_CREATED = 'user_created';
    public const string USER_ENABLED = 'user_enabled';
    public const string USER_DISABLED = 'user_disabled';
    public const string USER_DELETED = 'user_deleted';
    public const string USER_ROLES_CHANGED = 'user_roles_changed';
    public const string TWO_FACTOR_ENABLED = 'two_factor_enabled';
    public const string TWO_FACTOR_DISABLED = 'two_factor_disabled';
    public const string TWO_FACTOR_RESET = 'two_factor_reset';
    public const string TWO_FACTOR_LOCKED = 'two_factor_locked';
    public const string TWO_FACTOR_SETUP_SKIPPED = 'two_factor_setup_skipped';
    public const string ASSISTANT_CONNECTED = 'assistant_connected';
    public const string ASSISTANT_LIVE_CHANGES_ENABLED = 'assistant_live_changes_enabled';
    public const string ASSISTANT_LIVE_CHANGES_DISABLED = 'assistant_live_changes_disabled';
    public const string ASSISTANT_DISCONNECTED = 'assistant_disconnected';
    public const string SITE_SETTING_CHANGED = 'site_setting_changed';
    public const string SSO_LINKED = 'sso_linked';
    public const string SSO_UNLINKED = 'sso_unlinked';
    public const string IMPERSONATION_STARTED = 'impersonation_started';
    public const string IMPERSONATION_ENDED = 'impersonation_ended';
    public const string ACCESS_DENIED = 'access_denied';

    public const string AUDIT_LOG_EXPORTED = 'audit_log_exported';

    public const array EVENTS = [
        self::SIGN_IN, self::SIGN_OUT, self::STEP_UP, self::SIGN_OUT_EVERYWHERE, self::SESSION_REFRESH,
        self::PASSWORD_CHANGED, self::PASSWORD_RESET_REQUESTED, self::PASSWORD_RESET_COMPLETED,
        self::EMAIL_ADDRESS_CHANGE_REQUESTED, self::EMAIL_ADDRESS_CHANGED, self::USERNAME_CHANGED,
        self::USER_CREATED, self::USER_ENABLED, self::USER_DISABLED, self::USER_DELETED, self::USER_ROLES_CHANGED,
        self::TWO_FACTOR_ENABLED, self::TWO_FACTOR_DISABLED, self::TWO_FACTOR_RESET, self::TWO_FACTOR_LOCKED, self::TWO_FACTOR_SETUP_SKIPPED,
        self::ASSISTANT_CONNECTED, self::ASSISTANT_LIVE_CHANGES_ENABLED, self::ASSISTANT_LIVE_CHANGES_DISABLED, self::ASSISTANT_DISCONNECTED,
        self::SITE_SETTING_CHANGED, self::SSO_LINKED, self::SSO_UNLINKED, self::PERSONAL_DATA_EXPORTED, self::USER_FORGOTTEN, self::AUDIT_LOG_EXPORTED,
        self::IMPERSONATION_STARTED, self::IMPERSONATION_ENDED, self::ACCESS_DENIED,
    ];

    private const string FINGERPRINT_PURPOSE = 'cwa audit log attempted identifier';

    private string $fingerprintKey;

    public function __construct(
        private AuditLogWriter $writer,
        private TokenStorageInterface $tokenStorage,
        private RequestStack $requestStack,
        private ClientAddressResolverInterface $clientAddresses,
        private IriConverterInterface $iriConverter,
        #[\SensitiveParameter]
        string $secret,
        private ?AuditLogDispatcher $dispatcher = null,
    ) {
        $this->fingerprintKey = DerivedKey::from($secret, self::FINGERPRINT_PURPOSE);
    }

    /**
     * @param array{?string, ?string}|null           $assistant
     * @param array{list<string>, list<string>}|null $roles
     */
    public function record(string $event, ?object $target = null, string $outcome = self::SUCCESS, ?string $reason = null, ?UserInterface $actor = null, ?string $attemptedIdentifier = null, ?string $targetIri = null, ?array $assistant = null, ?array $roles = null, ?string $targetType = null, ?string $targetLabel = null): void
    {
        $token = $this->tokenStorage->getToken();
        $actor ??= $token?->getUser();
        $request = $this->requestStack->getMainRequest();
        $assistant ??= $token instanceof AssistantToken ? [self::attribute($token, AssistantToken::CONNECTION), self::attribute($token, AssistantToken::CLIENT_NAME)] : [null, null];
        $userAgent = $request?->headers->get('User-Agent');
        $impersonator = $token instanceof SwitchUserToken && $actor === $token->getUser() ? $token->getOriginalToken()->getUser() : null;

        $written = $this->writer->write(new AuditLogRecord(
            event: $event,
            outcome: $outcome,
            reason: $reason,
            actorId: $actor instanceof AbstractUser && null !== $actor->getId() ? strtolower((string) $actor->getId()) : null,
            actorUsername: $actor instanceof AbstractUser ? $actor->getUsername() : $actor?->getUserIdentifier(),
            assistantId: $assistant[0],
            assistantName: $assistant[1],
            targetIri: $targetIri ?? (null === $target ? null : $this->iri($target)),
            targetType: $targetType ?? (null === $target ? null : self::type($target)),
            clientAddress: null === $request ? null : $this->clientAddresses->resolve($request),
            userAgent: '' === $userAgent ? null : $userAgent,
            attemptFingerprint: null === $attemptedIdentifier ? null : $this->fingerprint($attemptedIdentifier),
            targetLabel: $targetLabel ?? (null === $target ? null : self::label($target)),
            source: match (true) {
                null === $request => self::SOURCE_CONSOLE,
                $token instanceof AssistantToken => self::SOURCE_ASSISTANT,
                null !== $actor => self::SOURCE_USER,
                default => self::SOURCE_ANONYMOUS,
            },
            roles: $roles,
            impersonatorId: $impersonator instanceof AbstractUser && null !== $impersonator->getId() ? strtolower((string) $impersonator->getId()) : null,
            impersonatorUsername: $impersonator instanceof AbstractUser ? $impersonator->getUsername() : $impersonator?->getUserIdentifier(),
        ));
        null === $written || $this->dispatcher?->queue($written);
    }

    public function fingerprint(#[\SensitiveParameter] string $identifier): string
    {
        return hash_hmac('sha256', mb_strtolower(trim($identifier)), $this->fingerprintKey);
    }

    public function iri(object $resource): ?string
    {
        try {
            $iri = $this->iriConverter->getIriFromResource($resource);
        } catch (ExceptionInterface) {
            return null;
        }

        return null === $iri || str_starts_with($iri, '/.well-known/genid/') ? null : $iri;
    }

    private static function label(object $target): ?string
    {
        return match (true) {
            $target instanceof AbstractUser => $target->getUsername(),
            $target instanceof SiteConfigParameter => $target->getKey(),
            default => null,
        };
    }

    private static function type(object $target): string
    {
        return $target instanceof AbstractUser ? 'User' : new \ReflectionClass($target)->getShortName();
    }

    private static function attribute(AssistantToken $token, string $name): ?string
    {
        $value = $token->hasAttribute($name) ? $token->getAttribute($name) : null;

        return \is_string($value) ? $value : null;
    }
}
