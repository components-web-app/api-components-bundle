<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Tests\DataProvider\StateProvider;

use ApiPlatform\Metadata\Get;
use ApiPlatform\State\ProviderInterface;
use Doctrine\Persistence\ManagerRegistry;
use Doctrine\Persistence\ObjectManager;
use PHPUnit\Framework\TestCase;
use Silverback\ApiComponentsBundle\ApiResource\ResourceManifest;
use Silverback\ApiComponentsBundle\AttributeReader\PublishableAttributeReader;
use Silverback\ApiComponentsBundle\DataProvider\StateProvider\ManifestTreeStateProvider;
use Silverback\ApiComponentsBundle\Entity\Core\Page;
use Silverback\ApiComponentsBundle\Helper\Page\ManifestTreeLoader;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

class ManifestTreeStateProviderTest extends TestCase
{
    public function test_the_tree_of_a_manifest_the_read_returns_is_loaded(): void
    {
        $page = new Page();
        $page->reference = 'page';
        $page->layout = null;
        $manifest = new ResourceManifest();
        $manifest->entity = $page;
        $operation = new Get();
        $inner = $this->createMock(ProviderInterface::class);
        $inner->expects(self::once())->method('provide')->with($operation, ['id' => 'x'], ['a' => 1])->willReturn($manifest);
        $registry = $this->createMock(ManagerRegistry::class);
        $registry->expects(self::once())->method('getManagerForClass')->with(Page::class)->willReturn($this->createStub(ObjectManager::class));

        self::assertSame($manifest, (new ManifestTreeStateProvider($inner, self::loader($registry)))->provide($operation, ['id' => 'x'], ['a' => 1]));
    }

    public function test_a_read_refused_by_its_security_loads_no_tree(): void
    {
        $inner = $this->createStub(ProviderInterface::class);
        $inner->method('provide')->willThrowException(new AccessDeniedException());
        $registry = $this->createMock(ManagerRegistry::class);
        $registry->expects(self::never())->method('getManagerForClass');

        $this->expectException(AccessDeniedException::class);

        (new ManifestTreeStateProvider($inner, self::loader($registry)))->provide(new Get());
    }

    public function test_anything_but_a_manifest_loads_no_tree(): void
    {
        $page = new Page();
        $inner = $this->createStub(ProviderInterface::class);
        $inner->method('provide')->willReturn($page);
        $registry = $this->createMock(ManagerRegistry::class);
        $registry->expects(self::never())->method('getManagerForClass');

        self::assertSame($page, (new ManifestTreeStateProvider($inner, self::loader($registry)))->provide(new Get()));
    }

    private static function loader(ManagerRegistry $registry): ManifestTreeLoader
    {
        return new ManifestTreeLoader($registry, new PublishableAttributeReader($registry));
    }
}
