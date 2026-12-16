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
use Silverback\ApiComponentsBundle\Entity\Core\Page;
use Silverback\ApiComponentsBundle\Entity\Core\RoutableInterface;
use Silverback\ApiComponentsBundle\Helper\Route\RouteAncestorGateResolver;
use Silverback\ApiComponentsBundle\Repository\Core\PageRepository;
use Silverback\ApiComponentsBundle\Repository\Core\RouteRepository;
use Silverback\ApiComponentsBundle\Security\Voter\AbstractRoutableVoter;
use Silverback\ApiComponentsBundle\Utility\PublicationDate;

/**
 * @author Daniel West <daniel@silverback.is>
 */
final class RoutableExtension implements QueryCollectionExtensionInterface
{
    use RouteSecurityTrait;

    private const string READ_PAGE = "is_granted('" . AbstractRoutableVoter::READ_ROUTABLE . "', object)";

    private ?string $securityStr;
    private ResourceAccessCheckerInterface $resourceAccessChecker;

    public function __construct(?string $securityStr, ResourceAccessCheckerInterface $resourceAccessChecker, private readonly RouteAncestorGateResolver $routeAncestorGateResolver, private readonly RouteRepository $routeRepository, private readonly PageRepository $pageRepository, private readonly ?array $config = null)
    {
        $this->securityStr = $securityStr;
        $this->resourceAccessChecker = $resourceAccessChecker;
    }

    public function applyToCollection(QueryBuilder $queryBuilder, QueryNameGeneratorInterface $queryNameGenerator, string $resourceClass, ?Operation $operation = null, array $context = []): void
    {
        if (!$this->securityStr) {
            return;
        }

        $refl = new \ReflectionClass($resourceClass);
        if (!$refl->implementsInterface(RoutableInterface::class)) {
            return;
        }

        if ($this->resourceAccessChecker->isGranted($resourceClass, $this->securityStr)) {
            return;
        }

        $alias = $queryBuilder->getRootAliases()[0];
        $routeAlias = $queryNameGenerator->generateJoinAlias('route');
        $queryBuilder->innerJoin("$alias.route", $routeAlias);
        PublicationDate::andWhereActive($queryBuilder, $routeAlias, 'liveAt');
        PublicationDate::andWhereNotEnded($queryBuilder, $routeAlias, 'liveUntil');
        $gatedRouteIds = $this->routeAncestorGateResolver->getGatedRouteIds();
        $patterns = $this->getDeniedPatterns();
        $restrictedRouteIds = $patterns ? $this->routeRepository->findIdsMatchingAnyPatternNotReachedFromALiveRoute($patterns, $gatedRouteIds) : [];
        if ([] !== $restrictedRouteIds && is_a($resourceClass, Page::class, true)) {
            $restrictedRouteIds = array_diff($restrictedRouteIds, $this->findReadableTemplateRouteIds($restrictedRouteIds));
        }
        $this->andWhereRouteNotIn($queryBuilder, $queryNameGenerator, $routeAlias, [...$gatedRouteIds, ...$restrictedRouteIds]);
    }

    /**
     * @param non-empty-list<string> $restrictedRouteIds
     *
     * @return array<string>
     */
    private function findReadableTemplateRouteIds(array $restrictedRouteIds): array
    {
        $templates = $this->pageRepository->findTemplatesWithRoutelessPageDataRoutedBy($restrictedRouteIds);
        $readable = array_filter($templates, fn (Page $template): bool => $this->resourceAccessChecker->isGranted(Page::class, self::READ_PAGE, ['object' => $template]));

        return array_map(static fn (Page $template): string => (string) $template->getRoute()?->getId(), $readable);
    }
}
