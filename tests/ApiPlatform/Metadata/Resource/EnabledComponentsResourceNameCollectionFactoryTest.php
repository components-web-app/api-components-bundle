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

use ApiPlatform\Metadata\Resource\Factory\ResourceNameCollectionFactoryInterface;
use ApiPlatform\Metadata\Resource\ResourceNameCollection;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Silverback\ApiComponentsBundle\ApiPlatform\Metadata\Resource\EnabledComponentsResourceNameCollectionFactory;
use Silverback\ApiComponentsBundle\Entity\Component\Collection;
use Silverback\ApiComponentsBundle\Entity\Component\Form;
use Silverback\ApiComponentsBundle\Entity\Core\Page;

#[CoversClass(EnabledComponentsResourceNameCollectionFactory::class)]
final class EnabledComponentsResourceNameCollectionFactoryTest extends TestCase
{
    public function test_only_the_disabled_classes_are_left_out(): void
    {
        $decorated = $this->createStub(ResourceNameCollectionFactoryInterface::class);
        $decorated->method('create')->willReturn(new ResourceNameCollection([Form::class, Collection::class, Page::class]));

        self::assertSame([Collection::class, Page::class], iterator_to_array(new EnabledComponentsResourceNameCollectionFactory($decorated, [Form::class])->create()));
        self::assertSame([Form::class, Collection::class, Page::class], iterator_to_array(new EnabledComponentsResourceNameCollectionFactory($decorated)->create()));
    }
}
