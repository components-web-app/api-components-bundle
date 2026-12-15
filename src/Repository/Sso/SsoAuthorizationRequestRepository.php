<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Repository\Sso;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use Silverback\ApiComponentsBundle\Entity\Sso\SsoAuthorizationRequest;

final readonly class SsoAuthorizationRequestRepository
{
    public function __construct(private ManagerRegistry $registry)
    {
    }

    public function deleteExpired(\DateTimeImmutable $now): void
    {
        $this->manager()->createQueryBuilder()
            ->delete(SsoAuthorizationRequest::class, 'r')
            ->where('r.expiresAt <= :now')
            ->setParameter('now', $now, 'datetime_immutable')
            ->getQuery()
            ->execute();
    }

    public function save(SsoAuthorizationRequest $request): void
    {
        $manager = $this->manager();
        $manager->persist($request);
        $manager->flush();
    }

    /**
     * @return list<array{provider: string, purpose: string, codeVerifier: string, nonce: string, redirectPath: string, userId: ?string, expiresAt: mixed}>
     */
    public function findByStateHash(string $hash): array
    {
        return $this->manager()->createQueryBuilder()
            ->select('r.provider', 'r.purpose', 'r.codeVerifier', 'r.nonce', 'r.redirectPath', 'r.userId', 'r.expiresAt')
            ->from(SsoAuthorizationRequest::class, 'r')
            ->where('r.stateHash = :hash')
            ->setParameter('hash', $hash)
            ->getQuery()
            ->getResult();
    }

    public function deleteByStateHash(string $hash): int
    {
        return $this->manager()->createQueryBuilder()
            ->delete(SsoAuthorizationRequest::class, 'r')
            ->where('r.stateHash = :hash')
            ->setParameter('hash', $hash)
            ->getQuery()
            ->execute();
    }

    private function manager(): EntityManagerInterface
    {
        $manager = $this->registry->getManagerForClass(SsoAuthorizationRequest::class);
        \assert($manager instanceof EntityManagerInterface);

        return $manager;
    }
}
