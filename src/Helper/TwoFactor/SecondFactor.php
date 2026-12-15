<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Helper\TwoFactor;

use Psr\Log\LoggerInterface;
use Silverback\ApiComponentsBundle\Entity\User\AbstractUser;
use Silverback\ApiComponentsBundle\Exception\AttemptLimitException;
use Silverback\ApiComponentsBundle\Helper\AuditLog\AuditLog;
use Silverback\ApiComponentsBundle\Helper\User\UserMailer;
use Silverback\ApiComponentsBundle\Security\EventListener\SignInAuditListener;
use Symfony\Component\HttpFoundation\Request;

final readonly class SecondFactor
{
    public function __construct(
        private TwoFactorStore $store,
        private TotpAuthenticator $totp,
        private Passkeys $passkeys,
        private FailedCodeLimiter $limiter,
        private ?LoggerInterface $logger = null,
        private ?UserMailer $mailer = null,
        private ?AuditLog $auditLog = null,
    ) {
    }

    /**
     * @return list<string>
     */
    public function methods(AbstractUser $user): array
    {
        return $this->store->methods($user, $this->passkeys->isEnabled());
    }

    /**
     * @return list<string>
     */
    public function enrolMethods(AbstractUser $user): array
    {
        return TwoFactorStore::enrolMethods($user, $this->passkeys->isEnabled());
    }

    public function verify(AbstractUser $user, #[\SensitiveParameter] mixed $factor, string $binding, Request $request, string $auditEvent = AuditLog::STEP_UP): ?string
    {
        $method = null;
        $this->limiter->verify($user, $request, function () use ($user, $factor, $binding, $auditEvent, &$method): bool {
            $method = $this->check($user, $factor, $binding);
            if (null === $method) {
                $this->auditLog?->record($auditEvent, $user, AuditLog::FAILURE, SignInAuditListener::INVALID_CODE);
            }

            return null !== $method;
        }, $this->onBlocked($user));
        if (TwoFactorStore::RECOVERY === $method) {
            $this->logger?->notice('A two-factor recovery code was used by {username}.', ['username' => $user->getUsername(), 'remaining' => $this->store->recoveryCodeCount($user)]);
        }

        return $method;
    }

    public function verifyTotpSecret(AbstractUser $user, #[\SensitiveParameter] string $secret, #[\SensitiveParameter] mixed $code, Request $request): bool
    {
        return $this->limiter->verify($user, $request, fn (): bool => \is_string($code) && $this->claimTotp($user, $secret, $code), $this->onBlocked($user));
    }

    /**
     * @return \Closure(\DateTimeImmutable): void
     */
    private function onBlocked(AbstractUser $user): \Closure
    {
        return function (\DateTimeImmutable $until) use ($user): void {
            $this->logger?->warning('Two-factor sign-in was blocked for {username} after too many wrong codes.', ['username' => $user->getUsername(), 'until' => $until->format(\DATE_ATOM)]);
            $this->mailer?->sendTwoFactorBlockedEmail($user, $until);
            $this->auditLog?->record(AuditLog::TWO_FACTOR_LOCKED, $user, AuditLog::FAILURE, AttemptLimitException::LOCKED);
        };
    }

    private function check(AbstractUser $user, #[\SensitiveParameter] mixed $factor, string $binding): ?string
    {
        if (!$user->isTwoFactorEnabled()) {
            return null;
        }
        if (\is_array($factor)) {
            return $this->passkeys->verifyAssertion($user, $factor, $binding) ? TwoFactorStore::PASSKEY : null;
        }
        if (!\is_string($factor)) {
            return null;
        }
        $code = str_replace([' ', '-'], '', $factor);
        if (1 === preg_match('/\A\d{6}\z/', $code)) {
            $secret = TwoFactorStore::hasTotp($user) ? $this->store->secret($user) : null;

            return null !== $secret && $this->claimTotp($user, $secret, $code) ? TwoFactorStore::TOTP : null;
        }

        return $this->store->useRecoveryCode($user, $code) ? TwoFactorStore::RECOVERY : null;
    }

    private function claimTotp(AbstractUser $user, #[\SensitiveParameter] string $secret, #[\SensitiveParameter] string $code): bool
    {
        $code = str_replace(' ', '', $code);
        if (1 !== preg_match('/\A\d{6}\z/', $code)) {
            return false;
        }
        $step = $this->totp->matchingStep($secret, $code, $user->getTwoFactorLastTotpStep());

        return null !== $step && $this->store->claimTotpStep($user, $step);
    }
}
