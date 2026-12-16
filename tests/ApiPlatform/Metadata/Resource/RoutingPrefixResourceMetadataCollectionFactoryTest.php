<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Cwa\ApiBundle\Tests\ApiPlatform\Metadata\Resource;

use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\HttpOperation;
use ApiPlatform\Metadata\Operations;
use ApiPlatform\Metadata\Resource\Factory\ResourceMetadataCollectionFactoryInterface;
use ApiPlatform\Metadata\Resource\ResourceMetadataCollection;
use Cwa\ApiBundle\ApiPlatform\Metadata\Resource\RoutingPrefixResourceMetadataCollectionFactory;
use Cwa\ApiBundle\Entity\Component\Form;
use Cwa\ApiBundle\Entity\Core\AbstractPageData;
use Cwa\ApiBundle\Entity\Core\Route;
use Cwa\ApiBundle\Tests\Functional\TestBundle\Entity\DummyComponent;
use Cwa\ApiBundle\Tests\Functional\TestBundle\Entity\User;
use PHPUnit\Framework\TestCase;

class RoutingPrefixResourceMetadataCollectionFactoryTest extends TestCase
{
    private function getDecoratedMock(?ResourceMetadataCollection $resourceMetadata = null, string $resourceClass = 'ResourceClassName')
    {
        if (null === $resourceMetadata) {
            $operations = new Operations([new HttpOperation()]);
            $apiResource = (new ApiResource())->withOperations($operations);
            $resourceMetadata = new ResourceMetadataCollection($resourceClass, [$apiResource]);
        }
        $mock = $this->createMock(ResourceMetadataCollectionFactoryInterface::class);
        $mock
            ->expects(self::once())
            ->method('create')
            ->willReturn($resourceMetadata);

        return $mock;
    }

    public function test_component_prefix(): void
    {
        $decoratedMock = $this->getDecoratedMock(null, Form::class);
        $factory = new RoutingPrefixResourceMetadataCollectionFactory($decoratedMock);
        $metadataCollection = $factory->create(Form::class);
        $this->assertCount(1, $metadataCollection);
        /** @var ApiResource $apiResource */
        foreach ($metadataCollection as $apiResource) {
            $operations = $apiResource->getOperations();
            $this->assertCount(1, $operations);
            foreach ($operations as $operation) {
                $this->assertEquals('/component', $operation->getRoutePrefix());
            }
        }
    }

    public function test_page_data_prefix(): void
    {
        $pageDataClass = new class extends AbstractPageData {
        };
        $decoratedMock = $this->getDecoratedMock(null, $pageDataClass::class);
        $factory = new RoutingPrefixResourceMetadataCollectionFactory($decoratedMock);
        $metadataCollection = $factory->create($pageDataClass::class);
        $this->assertCount(1, $metadataCollection);
        /** @var ApiResource $apiResource */
        foreach ($metadataCollection as $apiResource) {
            $operations = $apiResource->getOperations();
            $this->assertCount(1, $operations);
            foreach ($operations as $operation) {
                $this->assertEquals('/page_data', $operation->getRoutePrefix());
            }
        }
    }

    public function test_api_components_bundle_prefix(): void
    {
        $decoratedMock = $this->getDecoratedMock(null, Route::class);
        $factory = new RoutingPrefixResourceMetadataCollectionFactory($decoratedMock);
        $metadataCollection = $factory->create(Route::class);
        $this->assertCount(1, $metadataCollection);
        /** @var ApiResource $apiResource */
        foreach ($metadataCollection as $apiResource) {
            $operations = $apiResource->getOperations();
            $this->assertCount(1, $operations);
            foreach ($operations as $operation) {
                $this->assertEquals('/_', $operation->getRoutePrefix());
            }
        }
    }

    public function test_append_prefix_to_user_defined(): void
    {
        $operation1 = (new HttpOperation(HttpOperation::METHOD_GET, ''))->withShortName('op')->withRoutePrefix('/custom_prefix_op');
        $operation2 = (new HttpOperation());
        $operations = new Operations([$operation1, $operation2]);
        $apiResource = (new ApiResource())
            ->withOperations($operations)
            ->withRoutePrefix('/custom_prefix');
        $resourceMetadata = new ResourceMetadataCollection(DummyComponent::class, [$apiResource]);
        $decoratedMock = $this->getDecoratedMock($resourceMetadata);
        $factory = new RoutingPrefixResourceMetadataCollectionFactory($decoratedMock);
        $metadataCollection = $factory->create(DummyComponent::class);
        /** @var ApiResource $apiResource */
        foreach ($metadataCollection as $apiResource) {
            $operations = $apiResource->getOperations();
            foreach ($operations as $operation) {
                if ('op' === $operation->getShortName()) {
                    $this->assertEquals('/component/custom_prefix_op', $operation->getRoutePrefix());
                    continue;
                }
                $this->assertEquals('/component/custom_prefix', $operation->getRoutePrefix());
            }
        }
    }

    public function test_no_prefix(): void
    {
        $decoratedMock = $this->getDecoratedMock(null, User::class);
        $factory = new RoutingPrefixResourceMetadataCollectionFactory($decoratedMock);
        $metadataCollection = $factory->create(User::class);
        $this->assertCount(1, $metadataCollection);
        /** @var ApiResource $apiResource */
        foreach ($metadataCollection as $apiResource) {
            $operations = $apiResource->getOperations();
            $this->assertCount(1, $operations);
            foreach ($operations as $operation) {
                $this->assertNull($operation->getRoutePrefix());
            }
        }
    }
}
