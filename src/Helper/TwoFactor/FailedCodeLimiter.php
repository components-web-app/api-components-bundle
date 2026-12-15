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

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use Silverback\ApiComponentsBundle\Entity\Security\AttemptCount;
use Silverback\ApiComponentsBundle\Entity\User\AbstractUser;
use Silverback\ApiComponentsBundle\Exception\AttemptLimitException;
use Silverback\ApiComponentsBundle\Security\AttemptLimiter;
use Silverback\ApiComponentsBundle\Security\AttemptPolicy;
use Silverback\ApiComponentsBundle\Security\ClientAddressResolverInterface;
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
        private AttemptLimiter $limiter,
        private ClientAddressResolverInterface $addresses,
        private ManagerRegistry $registry,
    ) {
    }

    /**
     * @param \Closure(): bool                          $isValid
     * @param (\Closure(\DateTimeImmutable): void)|null $onBlocked
     */
    public function verify(AbstractUser $user, Request $request, \Closure $isValid, ?\Closure $onBlocked = null): bool
    {
        [$network, $attempts, $day] = $this->limiter->attemptAll([
            [self::networkPolicy(), RequestLimiter::network($this->addresses->resolve($request))],
            [self::userPolicy(), (string) $user->getId()],
            [self::dayPolicy(), (string) $user->getId()],
        ]);
        if (!$isValid()) {
            if (0 === $day->remaining && null !== $day->windowStart && null !== $onBlocked) {
                $onBlocked($day->windowStart->modify(\sprintf('+%d seconds', self::DAY_WINDOW_SECONDS)));
            }

            return false;
        }
        $this->limiter->refund($day, $attempts, $network);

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
        return [self::userPolicy()->key((string) $user->getId()), self::dayPolicy()->key((string) $user->getId())];
    }

    private static function networkPolicy(): AttemptPolicy
    {
        return new AttemptPolicy(self::NETWORK_KEY_PREFIX, self::NETWORK_LIMIT, self::NETWORK_WINDOW_SECONDS, AttemptLimitException::TOO_MANY_REQUESTS, 'Too many requests. Try again shortly.');
    }

    private static function userPolicy(): AttemptPolicy
    {
        return new AttemptPolicy(self::USER_KEY_PREFIX, self::USER_LIMIT, self::USER_WINDOW_SECONDS, AttemptLimitException::TOO_MANY_ATTEMPTS, 'Too many two-factor attempts. Try again later.');
    }

    private static function dayPolicy(): AttemptPolicy
    {
        return new AttemptPolicy(self::DAY_KEY_PREFIX, self::DAY_LIMIT, self::DAY_WINDOW_SECONDS, AttemptLimitException::LOCKED, self::BLOCKED_MESSAGE, showsUntil: true);
    }
}
