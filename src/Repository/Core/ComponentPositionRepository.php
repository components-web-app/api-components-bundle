<?php

/*
 * This file is part of the CWA API Bundle
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Cwa\ApiBundle\Repository\Core;

use Cwa\ApiBundle\Entity\Core\ComponentInterface;
use Cwa\ApiBundle\Entity\Core\ComponentPosition;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @author Daniel West <daniel@silverback.is>
 *
 * @method ComponentPosition|null find($id, $lockMode = null, $lockVersion = null)
 * @method ComponentPosition|null findOneBy(array $criteria, array $orderBy = null)
 * @method ComponentPosition[]    findAll()
 * @method ComponentPosition[]    findBy(array $criteria, array $orderBy = null, $limit = null, $offset = null)
 */
class ComponentPositionRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, ComponentPosition::class);
    }

    /**
     * @return list<ComponentPosition>
     */
    public function findByComponent(ComponentInterface $component): array
    {
        return $this->findBy([
            'component' => $component,
        ]);
    }

    public function countBinned(): int
    {
        return (int) $this->createQueryBuilder('position')
            ->select('COUNT(position.id)')
            ->where('position.deletedAt IS NOT NULL')
            ->getQuery()
            ->getSingleScalarResult();
    }

    /**
     * @return list<string>
     */
    public function findIdsBinnedBefore(\DateTimeImmutable $cutoff): array
    {
        $rows = $this->createQueryBuilder('position')
            ->select('position.id AS id')
            ->where('position.deletedAt < :cutoff')
            ->setParameter('cutoff', $cutoff, Types::DATETIME_IMMUTABLE)
            ->orderBy('position.deletedAt', 'ASC')
            ->addOrderBy('position.id', 'ASC')
            ->getQuery()
            ->getResult();

        return array_map(static fn (array $row): string => (string) $row['id'], $rows);
    }

    public function findByPageDataProperties(array $properties): array
    {
        $qb = $this->createQueryBuilder('cp');
        $expr = $qb->expr();
        foreach ($properties as $index => $property) {
            $key = \sprintf(':positionName%d', $index);
            $qb->orWhere($expr->eq('cp.pageDataProperty', $key));
            $qb->setParameter($key, $property);
        }

        return $qb->getQuery()->getResult();
    }
}
