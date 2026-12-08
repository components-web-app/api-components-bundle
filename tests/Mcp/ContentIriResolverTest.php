<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Tests\Mcp;

use PHPUnit\Framework\Attributes\CoversClass;
use Silverback\ApiComponentsBundle\Entity\Core\AbstractComponent;
use Silverback\ApiComponentsBundle\Entity\Core\AbstractPageData;
use Silverback\ApiComponentsBundle\Entity\Core\Layout;
use Silverback\ApiComponentsBundle\Entity\Core\Page;
use Silverback\ApiComponentsBundle\Entity\Core\SiteConfigParameter;
use Silverback\ApiComponentsBundle\Mcp\ContentClasses;
use Silverback\ApiComponentsBundle\Mcp\ContentIriResolver;
use Silverback\ApiComponentsBundle\Tests\Functional\TestBundle\Entity\DummyComponent;
use Silverback\ApiComponentsBundle\Tests\Functional\TestBundle\Entity\PageDataWithComponent;
use Silverback\ApiComponentsBundle\Tests\Functional\TestBundle\Entity\User;

#[CoversClass(ContentIriResolver::class)]
#[CoversClass(ContentClasses::class)]
final class ContentIriResolverTest extends ContentToolsTestCase
{
    public function test_only_the_item_of_a_content_class_is_accepted(): void
    {
        $page = $this->iri(Page::class) . '/1';
        $this->iriResolver()->assertItem($page);
        $this->iriResolver()->assertItem($this->iri(DummyComponent::class) . '/1');
        $this->iriResolver()->assertItem($page, Layout::class, Page::class);

        foreach ([$page . '?draft=1', $page . '#a', substr($page, 1), $page . '/usage', $this->iri(Page::class), '/unknown', $this->iri(User::class) . '/1', $this->iri(SiteConfigParameter::class) . '/1', 'https://example.com' . $page] as $iri) {
            self::assertRefused(404, '"' . $iri . '" is not the @id of an existing Page or PageData or Layout', fn () => $this->iriResolver()->assertItem($iri));
        }
        self::assertRefused(404, 'is not the @id of an existing Layout.', fn () => $this->iriResolver()->assertItem($page, Layout::class));
    }

    public function test_a_resource_is_returned_only_when_it_exists(): void
    {
        $page = $this->page();
        $this->entityManager->flush();

        self::assertSame($page, $this->iriResolver()->resource($this->iri($page), AbstractPageData::class, Page::class));
        self::assertRefused(404, 'is not the @id of an existing Page.', fn () => $this->iriResolver()->resource($this->iri(Page::class) . '/00000000-0000-0000-0000-000000000000', Page::class));
        self::assertRefused(404, 'is not the @id of an existing Layout.', fn () => $this->iriResolver()->resource($this->iri($page), Layout::class));
    }

    public function test_only_content_can_be_listed(): void
    {
        $this->iriResolver()->assertListsContent($this->iri(PageDataWithComponent::class));
        $this->iriResolver()->assertListsContent('/unknown');

        foreach ([User::class, SiteConfigParameter::class] as $class) {
            self::assertRefused(403, '"' . $this->iri($class) . '" does not list site content', fn () => $this->iriResolver()->assertListsContent($this->iri($class)));
        }
    }

    public function test_iris_come_from_the_api(): void
    {
        $page = $this->page();

        self::assertSame($this->iri($page), $this->iriResolver()->iri($page));
        self::assertSame($this->iri(Page::class), $this->iriResolver()->collection(Page::class));
    }

    public function test_a_component_type_is_a_concrete_component(): void
    {
        self::assertSame(DummyComponent::class, $this->iriResolver()->componentClass('DummyComponent'));

        foreach (['Page', 'AbstractComponent', DummyComponent::class, ''] as $type) {
            self::assertRefused(422, '"' . $type . '" is not a component type. The types are Collection, DummyComponent, DummyPublishableComponent.', fn () => $this->iriResolver()->componentClass($type));
        }
        self::assertFalse(ContentClasses::contain(User::class));
        self::assertTrue(ContentClasses::contain(AbstractComponent::class));
    }
}
