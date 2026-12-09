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
use Doctrine\Persistence\ManagerRegistry;
use Psr\Clock\ClockInterface;
use Silverback\ApiComponentsBundle\Entity\User\AbstractUser;
use Silverback\ApiComponentsBundle\Security\AttemptCounter;
use Silverback\ApiComponentsBundle\Security\AttemptLimit;
use Silverback\ApiComponentsBundle\Security\ClientAddressResolverInterface;
use Silverback\ApiComponentsBundle\Security\Entity\AttemptCount;
use Silverback\ApiComponentsBundle\Security\Exception\AttemptLimitException;
use Silverback\ApiComponentsBundle\Security\RequestLimiter;
use Symfony\Component\HttpFoundation\Request;

final readonly class FailedCodeLimiter
{
    public const string USER_KEY_PREFIX = 'two_factor_code:';
    public const int USER_LIMIT = 5;
    public const int USER_WINDOW_SECONDS = 900;
    public const string DAY_KEY_PREFIX = 'two_factor_code_day:';
    public const int DAY_LIMIT = 20;
    public const int DAY_WINDOW_SECONDS = 86400;
    public const string NETWORK_KEY_PREFIX = 'two_factor_network:';
    public const int NETWORK_LIMIT = 30;
    public const int NETWORK_WINDOW_SECONDS = 60;
    public const string BLOCKED_MESSAGE = 'Too many wrong two-factor codes. Sign-in is blocked until the time in the email we sent, or until an administrator resets two-factor sign-in.';

    public function __construct(
        private AttemptCounter $counter,
        private ClientAddressResolverInterface $addresses,
        private ClockInterface $clock,
        private ManagerRegistry $registry,
    ) {
    }

    /**
     * @param \Closure(): bool                          $isValid
     * @param (\Closure(\DateTimeImmutable): void)|null $onBlocked
     */
    public function verify(AbstractUser $user, Request $request, \Closure $isValid, ?\Closure $onBlocked = null): bool
    {
        $networkKey = self::NETWORK_KEY_PREFIX . RequestLimiter::network($this->addresses->resolve($request));
        $network = $this->counter->consume($networkKey, self::NETWORK_LIMIT, self::NETWORK_WINDOW_SECONDS);
        $this->refuseUnlessAccepted($network, AttemptLimitException::TOO_MANY_REQUESTS, 'Too many requests. Try again shortly.');
        [$userKey, $dayKey] = self::userKeys($user);
        $attempts = $this->counter->consume($userKey, self::USER_LIMIT, self::USER_WINDOW_SECONDS);
        if (!$attempts->isAccepted()) {
            $this->counter->refund($networkKey, $network->getWindowStart());
            $this->refuseUnlessAccepted($attempts, AttemptLimitException::TOO_MANY_ATTEMPTS, 'Too many two-factor attempts. Try again later.');
        }
        $day = $this->counter->consume($dayKey, self::DAY_LIMIT, self::DAY_WINDOW_SECONDS);
        if (!$day->isAccepted()) {
            $this->counter->refund($userKey, $attempts->getWindowStart());
            $this->counter->refund($networkKey, $network->getWindowStart());
            $this->refuseUnlessAccepted($day, AttemptLimitException::LOCKED, self::BLOCKED_MESSAGE, true);
        }
        if (!$isValid()) {
            if (0 === $day->getRemaining() && null !== $onBlocked) {
                $onBlocked($day->getWindowStart()->modify(\sprintf('+%d seconds', self::DAY_WINDOW_SECONDS)));
            }

            return false;
        }
        $this->counter->refund($dayKey, $day->getWindowStart());
        $this->counter->refund($userKey, $attempts->getWindowStart());
        $this->counter->refund($networkKey, $network->getWindowStart());

        return true;
    }

    public function clear(AbstractUser $user): void
    {
        $entityManager = $this->registry->getManagerForClass(AttemptCount::class);
        \assert($entityManager instanceof EntityManagerInterface);
        $entityManager->createQuery(\sprintf('DELETE FROM %s a WHERE a.key IN (:keys)', AttemptCount::class))
            ->setParameter('keys', array_map(static fn (string $key): string => hash('sha256', $key), self::userKeys($user)))
            ->execute();
    }

    /**
     * @return array{string, string}
     */
    public static function userKeys(AbstractUser $user): array
    {
        return [self::USER_KEY_PREFIX . $user->getId(), self::DAY_KEY_PREFIX . $user->getId()];
    }

    private function refuseUnlessAccepted(AttemptLimit $limit, string $reason, string $message, bool $isUntilShown = false): void
    {
        if (!$limit->isAccepted()) {
            throw new AttemptLimitException($reason, max(1, $limit->getRetryAfter()->getTimestamp() - $this->clock->now()->getTimestamp()), $message, $isUntilShown ? $limit->getRetryAfter() : null);
        }
    }
}
