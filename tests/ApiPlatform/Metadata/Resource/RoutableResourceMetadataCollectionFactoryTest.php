<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Tests\ApiPlatform\Metadata\Resource;

use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\GetCollection;
use ApiPlatform\Metadata\Operations;
use ApiPlatform\Metadata\Patch;
use ApiPlatform\Metadata\Post;
use ApiPlatform\Metadata\Resource\Factory\ResourceMetadataCollectionFactoryInterface;
use ApiPlatform\Metadata\Resource\ResourceMetadataCollection;
use PHPUnit\Framework\TestCase;
use Silverback\ApiComponentsBundle\ApiPlatform\Metadata\Resource\RoutableResourceMetadataCollectionFactory;
use Silverback\ApiComponentsBundle\Entity\Core\Route;
use Silverback\ApiComponentsBundle\Tests\Functional\TestBundle\Entity\PageData;

class RoutableResourceMetadataCollectionFactoryTest extends TestCase
{
    public function test_a_create_gets_the_routable_security(): void
    {
        self::assertSame("is_granted('ROUTABLE')", self::security(PageData::class, 'post', null));
    }

    public function test_the_routable_security_is_added_to_a_create_with_its_own_security(): void
    {
        self::assertSame("(is_granted('ROLE_USER')) and (is_granted('ROUTABLE'))", self::security(PageData::class, 'post', "is_granted('ROLE_USER')"));
    }

    public function test_item_reads_and_writes_keep_their_own_security_and_no_object(): void
    {
        self::assertNull(self::security(PageData::class, 'get', null));
        self::assertSame("is_granted('ROLE_USER')", self::security(PageData::class, 'patch', "is_granted('ROLE_USER')"));
        self::assertNull(self::security(PageData::class, 'collection', null));
    }

    public function test_no_routable_security_leaves_a_create_as_it_is(): void
    {
        self::assertNull(self::security(PageData::class, 'post', null, null));
    }

    public function test_a_class_that_is_not_routable_is_left_as_it_is(): void
    {
        self::assertNull(self::security(Route::class, 'post', null));
    }

    /**
     * @param class-string $class
     */
    private static function security(string $class, string $name, ?string $security, ?string $routableSecurity = "is_granted('ROUTABLE')"): ?string
    {
        $operations = new Operations([
            'get' => new Get(security: 'get' === $name ? $security : null),
            'collection' => new GetCollection(security: 'collection' === $name ? $security : null),
            'post' => new Post(security: 'post' === $name ? $security : null),
            'patch' => new Patch(security: 'patch' === $name ? $security : null),
        ]);
        $inner = new class($class, $operations) implements ResourceMetadataCollectionFactoryInterface {
            public function __construct(private readonly string $class, private readonly Operations $operations)
            {
            }

            public function create(string $resourceClass): ResourceMetadataCollection
            {
                return new ResourceMetadataCollection($this->class, [(new ApiResource(class: $this->class))->withOperations($this->operations)]);
            }
        };

        $resource = (new RoutableResourceMetadataCollectionFactory($inner, $routableSecurity))->create($class)[0];
        foreach ($resource->getOperations() ?? [] as $key => $operation) {
            if ($key === $name) {
                return $operation->getSecurity();
            }
        }

        self::fail(\sprintf('No operation is named "%s".', $name));
    }
}
