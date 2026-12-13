<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\AuditLog\EventListener;

use Doctrine\DBAL\Exception as DBALException;
use Lexik\Bundle\JWTAuthenticationBundle\Exception\ExpiredTokenException;
use Silverback\ApiComponentsBundle\AuditLog\AuditLog;
use Silverback\ApiComponentsBundle\Helper\Publishable\DraftWriteGuard;
use Silverback\ApiComponentsBundle\Security\AttemptCounter;
use Silverback\ApiComponentsBundle\Security\ClientAddressResolverInterface;
use Silverback\ApiComponentsBundle\Security\RequestLimiter;
use Silverback\ApiComponentsBundle\Security\Session\SessionEndedException;
use Silverback\ApiComponentsBundle\Sso\SsoProof;
use Silverback\ApiComponentsBundle\TwoFactor\TwoFactorResponses;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Exception\AuthenticationCredentialsNotFoundException;
use Symfony\Component\Security\Core\Exception\AuthenticationException;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Component\Security\Http\Authenticator\Passport\Credentials\PasswordCredentials;
use Symfony\Component\Security\Http\Authenticator\Passport\Passport;
use Symfony\Component\Security\Http\Event\LoginFailureEvent;

final readonly class AccessDeniedAuditListener
{
    public const string KEY_PREFIX = 'audit_log_access_denied:';
    public const string FORBIDDEN = 'forbidden';
    public const string INVALID_TOKEN = 'invalid_token';
    public const array EXPECTED_REASONS = [
        TwoFactorResponses::ENROLMENT_REQUIRED,
        SsoProof::REAUTHENTICATION_REQUIRED,
        ...DraftWriteGuard::REASONS,
    ];

    public function __construct(
        private AuditLog $auditLog,
        private TokenStorageInterface $tokenStorage,
        private ClientAddressResolverInterface $clientAddresses,
        private AttemptCounter $counter,
        private int $windowMinutes = 5,
    ) {
    }

    public function onKernelResponse(ResponseEvent $event): void
    {
        $response = $event->getResponse();
        if (!$event->isMainRequest() || Response::HTTP_FORBIDDEN !== $response->getStatusCode()) {
            return;
        }
        $actor = $this->tokenStorage->getToken()?->getUser();
        $reason = self::reason($response);
        if (null === $actor || \in_array($reason, self::EXPECTED_REASONS, true)) {
            return;
        }
        $data = $event->getRequest()->attributes->get('data');
        $targetIri = \is_object($data) ? $this->auditLog->iri($data) : null;
        $this->recordOnce($event->getRequest(), $reason, null === $targetIri ? null : $data, $targetIri, 'user:' . $actor->getUserIdentifier());
    }

    public function onLoginFailure(LoginFailureEvent $event): void
    {
        $passport = $event->getPassport();
        $reason = self::credentialReason($event->getException());
        if (null === $reason || true === $passport?->hasBadge(PasswordCredentials::class)) {
            return;
        }
        $user = self::knownUser($passport);
        $request = $event->getRequest();
        $this->recordOnce($request, $reason, $user, null === $user ? null : $this->auditLog->iri($user), 'network:' . RequestLimiter::network($this->clientAddresses->resolve($request)));
    }

    private function recordOnce(Request $request, string $reason, ?object $target, ?string $targetIri, string $subject): void
    {
        if ($this->isFirstInWindow(self::KEY_PREFIX . $reason . "\0" . $subject . "\0" . $targetIri)) {
            $this->auditLog->record(AuditLog::ACCESS_DENIED, $target, AuditLog::FAILURE, $reason, targetIri: $targetIri);
        }
    }

    private function isFirstInWindow(string $key): bool
    {
        try {
            return $this->counter->consume($key, 1, min(max(1, $this->windowMinutes) * 60, AttemptCounter::KEEP_SECONDS))->isAccepted();
        } catch (DBALException|\LogicException) {
            return true;
        }
    }

    private static function reason(Response $response): string
    {
        $content = $response->getContent();
        $reasons = array_column([json_decode(false === $content ? '' : $content, true)], 'reason');
        $reason = reset($reasons);

        return \is_string($reason) && 1 === preg_match('/\A[a-z][a-z0-9_]{0,63}\z/', $reason) ? $reason : self::FORBIDDEN;
    }

    private static function credentialReason(\Throwable $exception): ?string
    {
        for ($cause = $exception; null !== $cause; $cause = $cause->getPrevious()) {
            if ($cause instanceof SessionEndedException) {
                return $cause->recorded ? null : $cause->reason;
            }
            if ($cause instanceof AuthenticationCredentialsNotFoundException || $cause instanceof ExpiredTokenException) {
                return null;
            }
        }

        return self::INVALID_TOKEN;
    }

    private static function knownUser(?Passport $passport): ?UserInterface
    {
        try {
            return $passport?->getUser();
        } catch (AuthenticationException) {
            return null;
        }
    }
}
