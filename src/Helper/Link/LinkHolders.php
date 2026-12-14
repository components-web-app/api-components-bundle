<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Helper\Link;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Mapping\ClassMetadata;
use Silverback\ApiComponentsBundle\Entity\Utility\LinkInterface;

final readonly class LinkHolders
{
    public function __construct(private int $chunkSize = 500)
    {
    }

    /**
     * @param list<string> $routeIds
     *
     * @return list<LinkInterface>
     */
    public function findLinkingTo(EntityManagerInterface $entityManager, array $routeIds): array
    {
        $routeIds = array_values(array_unique($routeIds));
        if ([] === $routeIds) {
            return [];
        }

        $holders = [];
        foreach ($this->linkClasses($entityManager) as $class) {
            foreach (array_chunk($routeIds, $this->chunkSize) as $chunk) {
                $rows = $entityManager->createQueryBuilder()
                    ->select('l.id AS id')
                    ->from($class, 'l')
                    ->where('IDENTITY(l.route) IN (:routes)')
                    ->setParameter('routes', $chunk, ArrayParameterType::STRING)
                    ->getQuery()
                    ->getResult();
                foreach ($rows as $row) {
                    $holders[] = $entityManager->getReference($class, $row['id']);
                }
            }
        }

        return $holders;
    }

    /**
     * @return list<class-string<LinkInterface>>
     */
    public function linkClasses(EntityManagerInterface $entityManager): array
    {
        $classes = [];
        foreach ($entityManager->getMetadataFactory()->getAllMetadata() as $metadata) {
            if ($this->declaresLink($metadata)) {
                $classes[] = $metadata->getName();
            }
        }
        sort($classes);

        return $classes;
    }

    /**
     * @param ClassMetadata<object> $metadata
     */
    private function declaresLink(ClassMetadata $metadata): bool
    {
        return !$metadata->isMappedSuperclass
            && is_a($metadata->getName(), LinkInterface::class, true)
            && $metadata->hasAssociation('route')
            && null === $metadata->getAssociationMapping('route')->inherited;
    }
}
