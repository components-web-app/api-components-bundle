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
use Silverback\ApiComponentsBundle\Entity\Core\SiteConfigParameter;

/**
 * @author Daniel West <daniel@silverback.is>
 *
 * @method SiteConfigParameter|null find($id, $lockMode = null, $lockVersion = null)
 * @method SiteConfigParameter|null findOneBy(array $criteria, array $orderBy = null)
 * @method SiteConfigParameter[]    findAll()
 * @method SiteConfigParameter[]    findBy(array $criteria, array $orderBy = null, $limit = null, $offset = null)
 */
class SiteConfigParameterRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, SiteConfigParameter::class);
    }

    /**
     * @param list<string> $keys
     *
     * @return array<string, string|null>
     */
    public function findValuesByKey(array $keys): array
    {
        return array_column($this->getEntityManager()->createQuery(\sprintf('SELECT p.key, p.value FROM %s p WHERE p.key IN (:keys)', SiteConfigParameter::class))
            ->setParameter('keys', $keys)
            ->getArrayResult(), 'value', 'key');
    }
}
