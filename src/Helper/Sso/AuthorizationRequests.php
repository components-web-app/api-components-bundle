<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Helper\Sso;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use Psr\Clock\ClockInterface;
use Silverback\ApiComponentsBundle\Entity\Sso\SsoAuthorizationRequest;
use Silverback\ApiComponentsBundle\Entity\User\AbstractUser;
use Silverback\ApiComponentsBundle\Helper\TwoFactor\SecretBox;
use Silverback\ApiComponentsBundle\Security\DerivedKey;

final readonly class AuthorizationRequests
{
    public const int LIFETIME = 600;
    public const string PURPOSE = 'cwa-sso-authorization-request';

    private SecretBox $box;

    public function __construct(private ManagerRegistry $registry, private ClockInterface $clock, #[\SensitiveParameter] string $secret)
    {
        $this->box = new SecretBox(DerivedKey::from($secret, self::PURPOSE));
    }

    /**
     * @return array{state: string, codeChallenge: string, nonce: string}
     */
    public function start(string $provider, string $purpose, string $redirectPath, ?AbstractUser $user = null): array
    {
        $manager = $this->manager();
        $now = $this->clock->now();
        $manager->createQueryBuilder()
            ->delete(SsoAuthorizationRequest::class, 'r')
            ->where('r.expiresAt <= :now')
            ->setParameter('now', $now, 'datetime_immutable')
            ->getQuery()
            ->execute();
        $state = Pkce::randomToken();
        $verifier = Pkce::randomToken();
        $nonce = Pkce::randomToken();
        $hash = self::hash($state);
        $manager->persist(new SsoAuthorizationRequest($hash, $provider, $purpose, $this->box->encrypt($verifier, $hash), $nonce, $redirectPath, null === $user ? null : (string) $user->getId(), $now->modify(\sprintf('+%d seconds', self::LIFETIME))));
        $manager->flush();

        return ['state' => $state, 'codeChallenge' => Pkce::challenge($verifier), 'nonce' => $nonce];
    }

    public function consume(string $state): ?PendingAuthorization
    {
        $manager = $this->manager();
        $hash = self::hash($state);
        $rows = $manager->createQueryBuilder()
            ->select('r.provider', 'r.purpose', 'r.codeVerifier', 'r.nonce', 'r.redirectPath', 'r.userId', 'r.expiresAt')
            ->from(SsoAuthorizationRequest::class, 'r')
            ->where('r.stateHash = :hash')
            ->setParameter('hash', $hash)
            ->getQuery()
            ->getResult();
        if (1 !== \count($rows)) {
            return null;
        }
        $deleted = $manager->createQueryBuilder()
            ->delete(SsoAuthorizationRequest::class, 'r')
            ->where('r.stateHash = :hash')
            ->setParameter('hash', $hash)
            ->getQuery()
            ->execute();
        $row = $rows[0];
        if (1 !== $deleted) {
            return null;
        }
        $verifier = $row['expiresAt'] instanceof \DateTimeImmutable && $row['expiresAt'] > $this->clock->now() ? $this->box->decrypt($row['codeVerifier'], $hash) : null;

        return new PendingAuthorization($row['provider'], $row['purpose'], $verifier ?? '', $row['nonce'], $row['redirectPath'], $row['userId'], null !== $verifier);
    }

    private static function hash(string $state): string
    {
        return hash('sha256', $state);
    }

    private function manager(): EntityManagerInterface
    {
        $manager = $this->registry->getManagerForClass(SsoAuthorizationRequest::class);
        \assert($manager instanceof EntityManagerInterface);

        return $manager;
    }
}
