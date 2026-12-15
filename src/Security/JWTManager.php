<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Security;

use Lexik\Bundle\JWTAuthenticationBundle\Exception\InvalidPayloadException;
use Lexik\Bundle\JWTAuthenticationBundle\Exception\JWTDecodeFailureException;
use Lexik\Bundle\JWTAuthenticationBundle\Exception\UserNotFoundException;
use Lexik\Bundle\JWTAuthenticationBundle\Services\JWTTokenManagerInterface;
use Psr\Log\LoggerInterface;
use Silverback\ApiComponentsBundle\Entity\User\AbstractUser;
use Silverback\ApiComponentsBundle\Event\JWTRefreshedEvent;
use Silverback\ApiComponentsBundle\Exception\SessionEndedException;
use Silverback\ApiComponentsBundle\Exception\UnsupportedAccessTokenConfigurationException;
use Silverback\ApiComponentsBundle\Helper\AuditLog\AuditLog;
use Silverback\ApiComponentsBundle\Helper\Session\IdleSessionGuard;
use Silverback\ApiComponentsBundle\Helper\Session\IdleTimeout;
use Silverback\ApiComponentsBundle\Helper\TwoFactor\TwoFactorProof;
use Silverback\ApiComponentsBundle\RefreshToken\Storage\RefreshTokenStorageInterface;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Exception\AccountStatusException;
use Symfony\Component\Security\Core\Exception\UserNotFoundException as SymfonyUserNotFoundException;
use Symfony\Component\Security\Core\User\UserCheckerInterface;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Component\Security\Core\User\UserProviderInterface;

/**
 * @author Vincent Chalamon <vincent@les-tilleuls.coop>
 */
final class JWTManager implements JWTTokenManagerInterface
{
    public const string SESSION_CLAIM = 'sid';

    private JWTTokenManagerInterface $decorated;
    private EventDispatcherInterface $dispatcher;
    private UserProviderInterface $userProvider;
    private RefreshTokenStorageInterface $storage;
    private AccessTokenRefreshChecker $refreshChecker;
    private UserCheckerInterface $userChecker;
    private ?LoggerInterface $logger;
    private ?IdleSessionGuard $idleSessionGuard;
    private ?AuditLog $auditLog;

    public function __construct(JWTTokenManagerInterface $decorated, EventDispatcherInterface $dispatcher, UserProviderInterface $userProvider, RefreshTokenStorageInterface $storage, AccessTokenRefreshChecker $refreshChecker, UserCheckerInterface $userChecker, ?LoggerInterface $logger = null, ?IdleSessionGuard $idleSessionGuard = null, ?AuditLog $auditLog = null)
    {
        $this->idleSessionGuard = $idleSessionGuard;
        $this->auditLog = $auditLog;
        $this->decorated = $decorated;
        $this->dispatcher = $dispatcher;
        $this->userProvider = $userProvider;
        $this->storage = $storage;
        $this->refreshChecker = $refreshChecker;
        $this->userChecker = $userChecker;
        $this->logger = $logger;
    }

    public function create(UserInterface $user): string
    {
        $sessionId = bin2hex(random_bytes(16));
        $this->storage->create($user, $sessionId);

        return $this->decorated->createFromPayload($user, [self::SESSION_CLAIM => $sessionId]);
    }

    public function decode(TokenInterface $token): array|false
    {
        return $this->decorated->decode($token);
    }

    public function parse(string $token): array
    {
        try {
            return $this->decorated->parse($token);
        } catch (JWTDecodeFailureException $exception) {
            $jwtUserToken = $this->handleJWTDecodeFailureException($token, $exception);

            return $this->decorated->parse($jwtUserToken);
        }
    }

    private function handleJWTDecodeFailureException(#[\SensitiveParameter] string $token, JWTDecodeFailureException $exception): string
    {
        if (JWTDecodeFailureException::EXPIRED_TOKEN !== $exception->getReason()) {
            throw $exception;
        }

        if (!$this->isRefreshable($token, $exception)) {
            throw new JWTDecodeFailureException(JWTDecodeFailureException::INVALID_TOKEN, 'Invalid JWT Token');
        }

        $payload = $exception->getPayload();
        $idClaim = $this->getUserIdClaim();

        if (!isset($payload[$idClaim])) {
            throw new InvalidPayloadException($idClaim);
        }

        $sessionId = $payload[self::SESSION_CLAIM] ?? null;
        if (!\is_string($sessionId)) {
            throw $exception;
        }

        $identity = $payload[$idClaim];
        try {
            $user = $this->userProvider->loadUserByIdentifier($identity);
        } catch (SymfonyUserNotFoundException $e) {
            throw new UserNotFoundException($idClaim, $identity);
        }

        try {
            $this->userChecker->checkPreAuth($user);
        } catch (AccountStatusException) {
            throw SessionEndedException::revoked()->asDecodeFailure();
        }

        $session = $this->storage->findLive($user, $sessionId);
        if (null !== $session && true === $this->idleSessionGuard?->endIfTooOld($user, $sessionId, $session)) {
            throw SessionEndedException::tooOld()->asDecodeFailure();
        }
        if (null !== $session && true === $this->idleSessionGuard?->endIfIdle($user, $sessionId, $session)) {
            throw SessionEndedException::idle()->asDecodeFailure();
        }

        if (null === $session || !$this->storage->extend($user, $sessionId, $this->idleSessionGuard?->endsAt($session))) {
            $recorded = $user instanceof AbstractUser && null !== $this->auditLog;
            if ($recorded) {
                $this->auditLog->record(AuditLog::SESSION_REFRESH, $user, AuditLog::FAILURE, IdleTimeout::REVOKED_REASON);
            }

            throw SessionEndedException::revoked($recorded)->asDecodeFailure();
        }

        $accessToken = $this->decorated->createFromPayload($user, [self::SESSION_CLAIM => $sessionId] + (true === ($payload[TwoFactorProof::CLAIM] ?? null) ? [TwoFactorProof::CLAIM => true] : []));

        $this->dispatcher->dispatch(new JWTRefreshedEvent($accessToken));

        return $accessToken;
    }

    private function isRefreshable(#[\SensitiveParameter] string $token, JWTDecodeFailureException $exception): bool
    {
        try {
            return $this->refreshChecker->isRefreshable($token);
        } catch (UnsupportedAccessTokenConfigurationException $unsupported) {
            $this->logger?->error('An expired access token was not refreshed: {reason}', ['reason' => $unsupported->getMessage()]);

            throw $exception;
        }
    }

    public function getUserIdClaim(): string
    {
        return $this->decorated->getUserIdClaim();
    }

    public function createFromPayload(UserInterface $user, array $payload = []): string
    {
        return $this->decorated->createFromPayload($user, $payload);
    }
}
