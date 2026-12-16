<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Doctrine\Extension\ORM;

use ApiPlatform\Doctrine\Orm\Extension\QueryCollectionExtensionInterface;
use ApiPlatform\Doctrine\Orm\Util\QueryNameGeneratorInterface;
use ApiPlatform\Metadata\Operation;
use ApiPlatform\Metadata\ResourceAccessCheckerInterface;
use Doctrine\ORM\QueryBuilder;
use Silverback\ApiComponentsBundle\Entity\Core\Route;
use Silverback\ApiComponentsBundle\Helper\Route\RouteAncestorGateResolver;
use Silverback\ApiComponentsBundle\Repository\Core\RouteRepository;
use Silverback\ApiComponentsBundle\Utility\PublicationDate;

/**
 * @author Daniel West <daniel@silverback.is>
 */
final class RouteExtension implements QueryCollectionExtensionInterface
{
    use RouteSecurityTrait;

    private ?array $config;
    private ResourceAccessCheckerInterface $resourceAccessChecker;

    public function __construct(?array $config, ResourceAccessCheckerInterface $resourceAccessChecker, private readonly RouteAncestorGateResolver $routeAncestorGateResolver, private readonly RouteRepository $routeRepository, private readonly string $publicationPermission = "is_granted('ROLE_CMS_ADMIN')")
    {
        $this->config = $config;
        $this->resourceAccessChecker = $resourceAccessChecker;
    }

    public function applyToCollection(QueryBuilder $queryBuilder, QueryNameGeneratorInterface $queryNameGenerator, string $resourceClass, ?Operation $operation = null, array $context = []): void
    {
        if (Route::class !== $resourceClass) {
            return;
        }
        $alias = $queryBuilder->getRootAliases()[0];

        if (!$this->resourceAccessChecker->isGranted($resourceClass, $this->publicationPermission)) {
            PublicationDate::andWhereActive($queryBuilder, $alias, 'liveAt');
            PublicationDate::andWhereNotEnded($queryBuilder, $alias, 'liveUntil');
            $this->routeAncestorGateResolver->andWhereNotGated($queryBuilder, $queryNameGenerator, $alias);
        }

        $patterns = $this->getDeniedPatterns();
        if ($patterns) {
            $this->andWhereRouteNotIn($queryBuilder, $queryNameGenerator, $alias, $this->routeRepository->findIdsMatchingAnyPattern($patterns));
        }
    }
}
