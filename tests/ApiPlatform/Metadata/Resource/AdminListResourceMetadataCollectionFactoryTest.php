<?php

/*
 * This file is part of the CWA API Bundle
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Cwa\ApiBundle\Tests\ApiPlatform\Metadata\Resource;

use ApiPlatform\Doctrine\Common\Filter\OrderFilterInterface;
use ApiPlatform\Doctrine\Orm\Filter\SortFilter;
use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\GetCollection;
use ApiPlatform\Metadata\Operations;
use ApiPlatform\Metadata\Parameters;
use ApiPlatform\Metadata\QueryParameter;
use ApiPlatform\Metadata\Resource\Factory\ResourceMetadataCollectionFactoryInterface;
use ApiPlatform\Metadata\Resource\ResourceMetadataCollection;
use Cwa\ApiBundle\ApiPlatform\Metadata\Resource\AdminListResourceMetadataCollectionFactory;
use Cwa\ApiBundle\ApiPlatform\Parameter\AccountStatusFilter;
use Cwa\ApiBundle\ApiPlatform\Parameter\RoleLevelFilter;
use Cwa\ApiBundle\ApiPlatform\Parameter\RouteStatusFilter;
use Cwa\ApiBundle\Entity\Core\Page;
use Cwa\ApiBundle\Tests\Functional\TestBundle\Entity\PageData;
use Cwa\ApiBundle\Tests\Functional\TestBundle\Entity\User;
use PHPUnit\Framework\TestCase;

final class AdminListResourceMetadataCollectionFactoryTest extends TestCase
{
    public function test_a_page_data_list_is_filtered_by_status_and_sorted_by_modified_date_and_route_path_with_no_route_last(): void
    {
        $parameters = $this->createdFor(PageData::class)->getOperation('list')->getParameters();

        self::assertSame(['routeStatus', 'order[modifiedAt]', 'order[route.path]'], array_keys(iterator_to_array($parameters)));
        self::assertSame('route', $parameters->get('routeStatus')->getProperty());
        self::assertEquals(new RouteStatusFilter(), $parameters->get('routeStatus')->getFilter());
        self::assertSame('modifiedAt', $parameters->get('order[modifiedAt]')->getProperty());
        self::assertEquals(new SortFilter(), $parameters->get('order[modifiedAt]')->getFilter());
        self::assertSame('route.path', $parameters->get('order[route.path]')->getProperty());
        self::assertEquals(new SortFilter(OrderFilterInterface::NULLS_ALWAYS_LAST), $parameters->get('order[route.path]')->getFilter());
    }

    public function test_a_user_list_is_filtered_by_account_status_and_role_level(): void
    {
        $parameters = $this->createdFor(User::class)->getOperation('list')->getParameters();

        self::assertSame(['accountStatus', 'roleLevel'], array_keys(iterator_to_array($parameters)));
        self::assertSame('enabled', $parameters->get('accountStatus')->getProperty());
        self::assertEquals(new AccountStatusFilter(), $parameters->get('accountStatus')->getFilter());
        self::assertSame('roles', $parameters->get('roleLevel')->getProperty());
        self::assertSame(RoleLevelFilter::class, $parameters->get('roleLevel')->getFilter());
    }

    public function test_declared_parameters_are_kept_and_never_replaced(): void
    {
        $title = new QueryParameter(property: 'title');
        $modifiedAt = new QueryParameter(property: 'modifiedAt', description: 'declared');
        $declared = new Parameters(['order[title]' => $title, 'order[modifiedAt]' => $modifiedAt]);

        $parameters = $this->createdFor(PageData::class, $declared)->getOperation('list')->getParameters();

        self::assertSame(['order[title]', 'order[modifiedAt]', 'routeStatus', 'order[route.path]'], array_keys(iterator_to_array($parameters)));
        self::assertSame('title', $parameters->get('order[title]')->getProperty());
        self::assertSame('declared', $parameters->get('order[modifiedAt]')->getDescription());
        self::assertCount(2, $declared);
    }

    public function test_an_item_operation_gains_nothing(): void
    {
        self::assertNull($this->createdFor(PageData::class)->getOperation('item')->getParameters());
    }

    public function test_a_class_that_is_neither_page_data_nor_a_user_gains_nothing(): void
    {
        self::assertNull($this->createdFor(Page::class)->getOperation('list')->getParameters());
    }

    public function test_a_resource_with_no_operations_is_left_alone(): void
    {
        $collection = new ResourceMetadataCollection(PageData::class, [new ApiResource()]);

        self::assertSame($collection, $this->factory($collection)->create(PageData::class));
    }

    private function createdFor(string $resourceClass, ?Parameters $declared = null): ResourceMetadataCollection
    {
        return $this->factory(new ResourceMetadataCollection($resourceClass, [
            (new ApiResource())->withOperations(new Operations(['item' => new Get(name: 'item'), 'list' => new GetCollection(name: 'list', parameters: $declared)])),
        ]))->create($resourceClass);
    }

    private function factory(ResourceMetadataCollection $collection): AdminListResourceMetadataCollectionFactory
    {
        $decorated = $this->createStub(ResourceMetadataCollectionFactoryInterface::class);
        $decorated->method('create')->willReturn($collection);

        return new AdminListResourceMetadataCollectionFactory($decorated);
    }
}
