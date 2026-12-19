<?php

/*
 * This file is part of the CWA API Bundle
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Cwa\ApiBundle\ApiPlatform\Metadata\Resource;

use ApiPlatform\Doctrine\Common\Filter\OrderFilterInterface;
use ApiPlatform\Doctrine\Orm\Filter\SortFilter;
use ApiPlatform\Metadata\CollectionOperationInterface;
use ApiPlatform\Metadata\Parameters;
use ApiPlatform\Metadata\QueryParameter;
use ApiPlatform\Metadata\Resource\Factory\ResourceMetadataCollectionFactoryInterface;
use ApiPlatform\Metadata\Resource\ResourceMetadataCollection;
use Cwa\ApiBundle\ApiPlatform\Parameter\AccountStatusFilter;
use Cwa\ApiBundle\ApiPlatform\Parameter\RoleLevelFilter;
use Cwa\ApiBundle\ApiPlatform\Parameter\RouteStatusFilter;
use Cwa\ApiBundle\Entity\Core\AbstractPageData;
use Cwa\ApiBundle\Entity\User\AbstractUser;

final readonly class AdminListResourceMetadataCollectionFactory implements ResourceMetadataCollectionFactoryInterface
{
    public function __construct(private ResourceMetadataCollectionFactoryInterface $decorated)
    {
    }

    public function create(string $resourceClass): ResourceMetadataCollection
    {
        $collection = $this->decorated->create($resourceClass);
        $added = self::parametersFor($resourceClass);
        if (!$added) {
            return $collection;
        }

        foreach ($collection as $resource) {
            $operations = $resource->getOperations();
            foreach ($operations ?? [] as $name => $operation) {
                if ($operation instanceof CollectionOperationInterface) {
                    $operations->add($name, $operation->withParameters(self::add($added, $operation->getParameters())));
                }
            }
        }

        return $collection;
    }

    /**
     * @return array<string, QueryParameter>
     */
    private static function parametersFor(string $resourceClass): array
    {
        return match (true) {
            is_subclass_of($resourceClass, AbstractPageData::class) => [
                'routeStatus' => new QueryParameter(filter: new RouteStatusFilter(), property: 'route'),
                'order[modifiedAt]' => new QueryParameter(filter: new SortFilter(), property: 'modifiedAt'),
                'order[route.path]' => new QueryParameter(filter: new SortFilter(OrderFilterInterface::NULLS_ALWAYS_LAST), property: 'route.path'),
            ],
            is_subclass_of($resourceClass, AbstractUser::class) => [
                'accountStatus' => new QueryParameter(filter: new AccountStatusFilter(), property: 'enabled'),
                'roleLevel' => new QueryParameter(filter: RoleLevelFilter::class, property: 'roles'),
            ],
            default => [],
        };
    }

    /**
     * @param array<string, QueryParameter> $added
     */
    private static function add(array $added, ?Parameters $declared): Parameters
    {
        $parameters = null === $declared ? new Parameters() : clone $declared;
        foreach ($added as $key => $parameter) {
            if (!$parameters->has($key)) {
                $parameters->add($key, $parameter);
            }
        }

        return $parameters;
    }
}
