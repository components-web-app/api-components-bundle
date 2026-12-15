<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\HttpCache;

use ApiPlatform\Metadata\ResourceAccessCheckerInterface;
use Doctrine\ORM\EntityManagerInterface;
use Silverback\ApiComponentsBundle\Entity\Core\AbstractComponent;
use Silverback\ApiComponentsBundle\Entity\Core\ComponentGroup;
use Silverback\ApiComponentsBundle\Entity\Core\Layout;
use Silverback\ApiComponentsBundle\Entity\Core\Page;
use Silverback\ApiComponentsBundle\Entity\Core\Route;
use Silverback\ApiComponentsBundle\Repository\Core\PublicContentRepository;
use Silverback\ApiComponentsBundle\Utility\RouteSecurityPattern;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;

/**
 * @phpstan-import-type PageRow from PublicContent
 *
 * @author Daniel West <daniel@silverback.is>
 */
final class PublicContentReader
{
    public const int CHUNK_SIZE = 500;

    /**
     * @param list<array{route: string, security: string}> $routeSecurity
     */
    public function __construct(
        private readonly ResourceAccessCheckerInterface $resourceAccessChecker,
        private readonly TokenStorageInterface $tokenStorage,
        private readonly PublicContentRepository $repository,
        private readonly array $routeSecurity = [],
        private readonly int $chunkSize = self::CHUNK_SIZE,
    ) {
    }

    public function dependsOnRoutePaths(): bool
    {
        return [] !== $this->routeSecurity;
    }

    public function read(EntityManagerInterface $entityManager): PublicContent
    {
        $restrictedPatterns = $this->patternsDeniedAnonymously();
        $pages = [];

        foreach ([...$this->repository->findPageRows($entityManager), ...$this->repository->findPageDataRows($entityManager)] as $row) {
            $pages[(string) $row['id']] = $this->toPage($row, $restrictedPatterns);
        }

        return new PublicContent($pages);
    }

    /**
     * @param list<string> $ids
     *
     * @return array<string, class-string>
     */
    public function findComponents(EntityManagerInterface $entityManager, array $ids): array
    {
        $components = [];
        foreach (array_chunk($ids, $this->chunkSize) as $chunk) {
            $components += $this->repository->findComponentClasses($entityManager, $chunk);
        }

        return $components;
    }

    /**
     * @param class-string<Page|Layout|AbstractComponent|ComponentGroup> $ownerClass
     * @param list<string>                                               $ownerIds
     *
     * @return array<string, class-string>
     */
    public function findComponentsPlacedIn(EntityManagerInterface $entityManager, string $ownerClass, array $ownerIds): array
    {
        $components = [];
        foreach (array_chunk($ownerIds, $this->chunkSize) as $chunk) {
            $components += $this->repository->findComponentClassesPlacedIn($entityManager, $ownerClass, $chunk);
        }

        return $components;
    }

    /**
     * @param array<string, class-string> $pageData
     *
     * @return list<string>
     */
    public function findComponentIdsHeldBy(EntityManagerInterface $entityManager, array $pageData): array
    {
        $componentIds = [];
        foreach (array_unique($pageData) as $class) {
            $metadata = $entityManager->getClassMetadata($class);
            $fields = array_values(array_filter(
                $metadata->getAssociationNames(),
                static fn (string $field): bool => $metadata->isAssociationWithSingleJoinColumn($field) && is_a($metadata->getAssociationTargetClass($field), AbstractComponent::class, true),
            ));
            if ([] === $fields) {
                continue;
            }
            foreach (array_chunk(array_keys($pageData, $class, true), $this->chunkSize) as $ids) {
                array_push($componentIds, ...$this->repository->findComponentIdsHeldBy($entityManager, $class, $fields, $ids));
            }
        }

        return $componentIds;
    }

    /**
     * @param list<string> $resourceIris
     *
     * @return list<string>
     */
    public function findCollectionComponentIds(EntityManagerInterface $entityManager, array $resourceIris): array
    {
        return $this->repository->findCollectionComponentIds($entityManager, $resourceIris);
    }

    /**
     * @param array<string, mixed> $row
     * @param list<string>         $restrictedPatterns
     *
     * @return PageRow
     */
    private function toPage(array $row, array $restrictedPatterns): array
    {
        $path = $row['routePath'];

        return [
            'class' => $row['class'],
            'parent' => $row['parentPage'] ?? $row['parentPageData'],
            'template' => $row['template'] ?? null,
            'layout' => $row['layout'] ?? null,
            'routePath' => $path,
            'liveAt' => $row['liveAt'],
            'liveUntil' => $row['liveUntil'],
            'routeIsRestricted' => null !== $path && array_any($restrictedPatterns, static fn (string $pattern): bool => RouteSecurityPattern::matches($pattern, $path)),
            'isReachableWithoutRoute' => $row['isReachableWithoutRoute'],
        ];
    }

    /**
     * @return list<string>
     */
    private function patternsDeniedAnonymously(): array
    {
        $token = $this->tokenStorage->getToken();
        $this->tokenStorage->setToken(null);

        try {
            $denied = array_filter($this->routeSecurity, fn (array $rule): bool => !$this->resourceAccessChecker->isGranted(Route::class, $rule['security']));
        } finally {
            $this->tokenStorage->setToken($token);
        }

        return array_column($denied, 'route');
    }
}
