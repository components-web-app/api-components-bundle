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

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\ORM\EntityManagerInterface;
use Silverback\ApiComponentsBundle\Entity\Utility\LinkInterface;

/**
 * @author Daniel West <daniel@silverback.is>
 */
final class LinkHolderRepository
{
    /**
     * @param class-string<LinkInterface> $linkClass
     * @param list<string>                $routeIds
     *
     * @return list<mixed>
     */
    public function findIdsLinkingTo(EntityManagerInterface $manager, string $linkClass, array $routeIds): array
    {
        return array_column($manager->createQueryBuilder()
            ->select('l.id AS id')
            ->from($linkClass, 'l')
            ->where('IDENTITY(l.route) IN (:routes)')
            ->setParameter('routes', $routeIds, ArrayParameterType::STRING)
            ->getQuery()
            ->getResult(), 'id');
    }
}
