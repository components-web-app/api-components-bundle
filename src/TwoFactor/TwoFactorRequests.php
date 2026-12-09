<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\TwoFactor;

use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;
use Silverback\ApiComponentsBundle\Entity\User\AbstractUser;
use Silverback\ApiComponentsBundle\Security\JWTManager;
use Silverback\ApiComponentsBundle\Security\PasswordAttemptLimiter;
use Silverback\ApiComponentsBundle\Sso\SsoProof;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;
use Symfony\Component\HttpKernel\Exception\UnsupportedMediaTypeHttpException;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;

final readonly class TwoFactorRequests
{
    public const string PASSWORD_KEY_PREFIX = 'two_factor_password:';

    /**
     * @param class-string<AbstractUser> $userClass
     */
    public function __construct(
        private TokenStorageInterface $tokenStorage,
        private EntityManagerInterface $entityManager,
        private UserPasswordHasherInterface $passwordHasher,
        private PasswordAttemptLimiter $passwordLimiter,
        private string $userClass,
        private ?SsoProof $ssoProof = null,
    ) {
    }

    /**
     * @return array<array-key, mixed>
     */
    public static function json(Request $request): array
    {
        if ('' === $request->getContent()) {
            return [];
        }
        if (!self::isJsonContentType($request)) {
            throw new UnsupportedMediaTypeHttpException('The content type must be application/json.');
        }
        $body = json_decode($request->getContent(), true);

        return \is_array($body) ? $body : throw new UnprocessableEntityHttpException('The body must be a JSON object.');
    }

    public static function isJsonContentType(Request $request): bool
    {
        return 1 === preg_match('~\Aapplication/(?:ld\+)?json\s*(?:;|\z)~i', (string) $request->headers->get('Content-Type'));
    }

    public function signedInUser(): ?AbstractUser
    {
        $token = $this->tokenStorage->getToken();
        $user = $token?->getUser();
        if (!$user instanceof AbstractUser || !$token->hasAttribute(JWTManager::SESSION_CLAIM)) {
            return null;
        }

        return $this->find((string) $user->getId());
    }

    public function sessionBinding(): string
    {
        $sessionId = $this->tokenStorage->getToken()?->getAttributes()[JWTManager::SESSION_CLAIM] ?? null;

        return 'session:' . (\is_string($sessionId) ? $sessionId : '');
    }

    public function find(string $id, bool $isEnabledOnly = true): ?AbstractUser
    {
        if (!Uuid::isValid($id)) {
            return null;
        }
        $user = $this->entityManager->find($this->userClass, $id);

        return $user instanceof AbstractUser && (!$isEnabledOnly || $user->isEnabled()) ? $user : null;
    }

    public function isPasswordValid(AbstractUser $user, #[\SensitiveParameter] mixed $password): bool
    {
        if ($user->isSsoOnly()) {
            return $this->ssoProof?->isProvenFor($user) ?? false;
        }
        if (!\is_string($password) || '' === $password) {
            return false;
        }

        return $this->passwordLimiter->verify($user, fn (): bool => $this->passwordHasher->isPasswordValid($user, $password));
    }

    public static function passwordViolation(AbstractUser $user, #[\SensitiveParameter] mixed $password): JsonResponse
    {
        if ($user->isSsoOnly()) {
            return SsoProof::violation();
        }

        return TwoFactorResponses::violation('password', \is_string($password) && '' !== $password ? 'The password is not correct.' : 'Enter your current password.');
    }
}
