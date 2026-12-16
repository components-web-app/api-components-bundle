<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Cwa\ApiBundle\Mcp\SignIn;

use Cwa\ApiBundle\Entity\Core\Page;
use Cwa\ApiBundle\Entity\User\AbstractUser;
use Cwa\ApiBundle\Helper\Publishable\PublishableStatusChecker;
use Cwa\ApiBundle\Helper\Sso\SsoProof;
use Cwa\ApiBundle\Helper\TwoFactor\StepUp;
use Cwa\ApiBundle\Mcp\LiveChanges;
use Cwa\ApiBundle\Mcp\SignIn\Action\SignedInAdmin;
use Cwa\ApiBundle\Mcp\SignIn\Entity\AssistantConnection;
use Cwa\ApiBundle\Security\Http\ProblemResponses;
use Cwa\ApiBundle\Security\PasswordAttemptLimiter;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

final readonly class LiveChangesGrant
{
    public function __construct(
        private PublishableStatusChecker $publishableStatusChecker,
        private UserPasswordHasherInterface $passwordHasher,
        private PasswordAttemptLimiter $limiter,
        private bool $isEnabled,
        private ?StepUp $stepUp = null,
        private ?SsoProof $ssoProof = null,
    ) {
    }

    public function isOffered(): bool
    {
        return $this->isEnabled && $this->publishableStatusChecker->isPublishGranted(Page::class);
    }

    public function isOn(AssistantConnection $connection): bool
    {
        return $this->isEnabled && $connection->liveChanges;
    }

    /**
     * @return list<string>
     */
    public function permissions(AssistantConnection $connection): array
    {
        return $this->isOn($connection) ? [...SignInUrls::PERMISSIONS, LiveChanges::PERMISSION] : SignInUrls::PERMISSIONS;
    }

    /**
     * @param array<array-key, mixed> $body
     */
    public function refuse(AbstractUser $user, array $body): ?JsonResponse
    {
        if (!\is_bool($body['liveChanges'] ?? false)) {
            return self::violation('liveChanges', 'Send liveChanges as a boolean.');
        }
        if (true !== ($body['liveChanges'] ?? false)) {
            return null;
        }
        if (!$this->isEnabled) {
            return self::violation('liveChanges', 'Live changes by assistants are switched off for this site.');
        }
        if (!$this->publishableStatusChecker->isPublishGranted(Page::class)) {
            return SignedInAdmin::forbidden(SignedInAdmin::CANNOT_PUBLISH, 'Only an admin who can publish can let an assistant make live changes.');
        }
        if ($user->isSsoOnly()) {
            return $this->ssoProof?->isProvenFor($user) ? $this->stepUp?->refuse($user, $body[ProblemResponses::CODE_PROPERTY] ?? null) : SsoProof::refusal();
        }
        $password = $body['password'] ?? null;
        if (!\is_string($password) || '' === $password) {
            return self::violation('password', 'Enter your current password to let this assistant make live changes.');
        }

        if (!$this->limiter->verify($user, fn (): bool => $this->passwordHasher->isPasswordValid($user, $password))) {
            return self::violation('password', 'The password is not correct.');
        }

        return $this->stepUp?->refuse($user, $body[ProblemResponses::CODE_PROPERTY] ?? null);
    }

    public static function violation(string $propertyPath, string $message): JsonResponse
    {
        return new JsonResponse(['title' => 'An error occurred', 'status' => 422, 'detail' => $propertyPath . ': ' . $message, 'violations' => [['propertyPath' => $propertyPath, 'message' => $message]]], 422, ['Content-Type' => 'application/problem+json']);
    }
}
