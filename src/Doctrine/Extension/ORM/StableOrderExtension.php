<?php

/*
 * This file is part of the CWA API Bundle
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Cwa\ApiBundle\Doctrine\Extension\ORM;

use ApiPlatform\Doctrine\Orm\Extension\QueryCollectionExtensionInterface;
use ApiPlatform\Doctrine\Orm\Util\QueryNameGeneratorInterface;
use ApiPlatform\Metadata\Operation;
use Cwa\ApiBundle\Entity\Core\AbstractPage;
use Cwa\ApiBundle\Entity\Core\Layout;
use Cwa\ApiBundle\Entity\Core\Route;
use Doctrine\ORM\Query\Expr\OrderBy;
use Doctrine\ORM\QueryBuilder;

final class StableOrderExtension implements QueryCollectionExtensionInterface
{
    private const array RESOURCE_CLASSES = [AbstractPage::class, Layout::class, Route::class];

    public function applyToCollection(QueryBuilder $queryBuilder, QueryNameGeneratorInterface $queryNameGenerator, string $resourceClass, ?Operation $operation = null, array $context = []): void
    {
        if (!array_any(self::RESOURCE_CLASSES, static fn (string $class): bool => is_a($resourceClass, $class, true))) {
            return;
        }

        $id = $queryBuilder->getRootAliases()[0] . '.id';
        $orders = array_merge(...array_map(static fn (OrderBy $order): array => $order->getParts(), $queryBuilder->getDQLPart('orderBy')));
        if (array_any($orders, static fn (string $order): bool => str_starts_with($order, $id . ' '))) {
            return;
        }

        $queryBuilder->addOrderBy($id, str_ends_with(array_last($orders) ?? '', ' DESC') ? 'DESC' : 'ASC');
    }
}
