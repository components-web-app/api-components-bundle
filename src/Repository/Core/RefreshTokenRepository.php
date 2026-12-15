<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Repository\Core;

use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;
use Silverback\ApiComponentsBundle\Entity\Core\AbstractRefreshToken;
use Silverback\ApiComponentsBundle\Entity\User\AbstractUser;
use Silverback\ApiComponentsBundle\Exception\InvalidArgumentException;

/**
 * @author Daniel West <daniel@silverback.is>
 *
 * @method AbstractRefreshToken|null find($id, $lockMode = null, $lockVersion = null)
 * @method AbstractRefreshToken|null findOneBy(array $criteria, array $orderBy = null)
 * @method AbstractRefreshToken[]    findAll()
 * @method AbstractRefreshToken[]    findBy(array $criteria, array $orderBy = null, $limit = null, $offset = null)
 */
class RefreshTokenRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry, string $entityClass)
    {
        if (!is_subclass_of($entityClass, AbstractRefreshToken::class)) {
            throw new InvalidArgumentException(\sprintf('The entity class `%s` used for the repository `%s` must be a subclass of `%s`', $entityClass, __CLASS__, AbstractRefreshToken::class));
        }
        parent::__construct($registry, $entityClass);
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function findSessionsOf(AbstractUser $user, int $limit): array
    {
        return $this->getEntityManager()->createQuery(\sprintf('SELECT t.createdAt, t.expiresAt, t.lastActivityAt FROM %s t WHERE t.user = :user ORDER BY t.createdAt DESC', $this->getEntityName()))
            ->setParameter('user', $user)
            ->setMaxResults($limit)
            ->getArrayResult();
    }
}
