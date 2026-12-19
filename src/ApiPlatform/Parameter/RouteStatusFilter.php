<?php

/*
 * This file is part of the CWA API Bundle
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Cwa\ApiBundle\ApiPlatform\Parameter;

use ApiPlatform\Doctrine\Orm\Filter\FilterInterface;
use ApiPlatform\Doctrine\Orm\Util\QueryNameGeneratorInterface;
use ApiPlatform\Metadata\BackwardCompatibleFilterDescriptionTrait;
use ApiPlatform\Metadata\JsonSchemaFilterInterface;
use ApiPlatform\Metadata\Operation;
use ApiPlatform\Metadata\Parameter;
use Cwa\ApiBundle\Entity\Core\Page;
use Cwa\ApiBundle\Entity\Core\Route;
use Cwa\ApiBundle\Helper\Route\RouteStatus;
use Doctrine\ORM\QueryBuilder;

final class RouteStatusFilter implements FilterInterface, JsonSchemaFilterInterface
{
    use BackwardCompatibleFilterDescriptionTrait;

    public function apply(QueryBuilder $queryBuilder, QueryNameGeneratorInterface $queryNameGenerator, string $resourceClass, ?Operation $operation = null, array $context = []): void
    {
        $alias = $queryBuilder->getRootAliases()[0];
        $status = RouteStatus::from($context['parameter']->getValue());

        if (is_a($resourceClass, Page::class, true)) {
            $isTemplate = $queryNameGenerator->generateParameterName('isTemplate');
            $queryBuilder->andWhere("$alias.isTemplate = :$isTemplate")->setParameter($isTemplate, false);
        }

        if (RouteStatus::NoRoute === $status || RouteStatus::PublicWithoutRoute === $status) {
            $isPublic = $queryNameGenerator->generateParameterName('isReachableWithoutRoute');
            $queryBuilder
                ->andWhere("$alias.route IS NULL AND $alias.isReachableWithoutRoute = :$isPublic")
                ->setParameter($isPublic, RouteStatus::PublicWithoutRoute === $status);

            return;
        }

        $notLive = $queryBuilder->getEntityManager()->getRepository(Route::class)->findStatusesOfRoutesNotLive(new \DateTimeImmutable());
        $routeIds = $queryNameGenerator->generateParameterName('routeIds');

        if (RouteStatus::Live === $status) {
            $queryBuilder->andWhere("$alias.route IS NOT NULL");
            if ($notLive) {
                $queryBuilder->andWhere("$alias.route NOT IN (:$routeIds)")->setParameter($routeIds, array_keys($notLive));
            }

            return;
        }

        $queryBuilder->andWhere("$alias.route IN (:$routeIds)")->setParameter($routeIds, array_keys($notLive, $status, true));
    }

    /**
     * @return array<string, mixed>
     */
    public function getSchema(Parameter $parameter): array
    {
        return ['type' => 'string', 'enum' => array_column(RouteStatus::cases(), 'value')];
    }
}
