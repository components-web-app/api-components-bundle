<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Tests\Functional\Orphan;

use ApiPlatform\Test\Client;
use PHPUnit\Framework\Attributes\DataProvider;
use Silverback\ApiComponentsBundle\Entity\Core\AbstractComponent;
use Silverback\ApiComponentsBundle\Entity\Core\ComponentGroup;
use Silverback\ApiComponentsBundle\Entity\Core\ComponentPosition;
use Silverback\ApiComponentsBundle\Entity\Core\Page;
use Silverback\ApiComponentsBundle\Tests\Functional\FunctionalTestCase;
use Silverback\ApiComponentsBundle\Tests\Functional\TestBundle\Entity\DummyComponentWithRelations;
use Silverback\ApiComponentsBundle\Tests\Functional\Trait\ApiRequestTrait;
use Silverback\ApiComponentsBundle\Tests\Functional\Trait\AuthenticationTrait;
use Silverback\ApiComponentsBundle\Tests\Functional\Trait\JsonTrait;
use Silverback\ApiComponentsBundle\Tests\Functional\Trait\SiteTrait;

final class ComponentRelationsTest extends FunctionalTestCase
{
    use ApiRequestTrait;
    use AuthenticationTrait;
    use JsonTrait;
    use SiteTrait;

    /**
     * @return iterable<string, array{string}>
     */
    public static function relations(): iterable
    {
        yield 'a to-one relation' => ['photo'];
        yield 'a many-to-many relation' => ['photos'];
        yield 'a one-to-many relation' => ['sides'];
    }

    #[DataProvider('relations')]
    public function test_a_component_only_a_live_component_holds_is_not_listed_and_delete_all_leaves_it_alone(string $relation): void
    {
        $client = self::adminClient();
        $dish = self::dish();
        $image = self::dish();
        $dish->hold($relation, $image);
        self::persistAndFlush($image, $dish, ...self::onPage($dish));

        self::assertSame([], self::scannedComponents($client));
        self::assertSame([], self::deleteAll($client));
        self::assertTrue(self::exists($image));
    }

    #[DataProvider('relations')]
    public function test_a_component_only_an_orphaned_component_holds_is_listed_and_deleted_with_it(string $relation): void
    {
        $client = self::adminClient();
        $dish = self::dish();
        $image = self::dish();
        $dish->hold($relation, $image);
        self::persistAndFlush($image, $dish);
        $both = self::sortedIris($dish, $image);

        self::assertSame($both, self::scannedComponents($client));
        self::assertSame($both, self::deleteAll($client));
        self::assertSame([], self::scannedComponents($client));
    }

    #[DataProvider('relations')]
    public function test_two_components_that_only_hold_each_other_are_listed_and_deleted(string $relation): void
    {
        $client = self::adminClient();
        $first = self::dish();
        $second = self::dish();
        self::persistAndFlush($first, $second);
        $manager = self::getEntityManager();
        $first = $manager->find(DummyComponentWithRelations::class, $first->getId());
        $second = $manager->find(DummyComponentWithRelations::class, $second->getId());
        self::assertNotNull($first);
        self::assertNotNull($second);
        $first->hold($relation, $second);
        $second->hold($relation, $first);
        $manager->flush();
        $both = self::sortedIris($first, $second);
        self::rebootKernel();

        self::assertSame($both, self::scannedComponents($client));
        self::assertSame($both, self::deleteAll($client));
        self::assertSame([], self::scannedComponents($client));
    }

    #[DataProvider('relations')]
    public function test_a_component_only_the_draft_of_a_live_component_holds_is_not_listed(string $relation): void
    {
        $client = self::adminClient();
        $dish = self::dish();
        $draft = new DummyComponentWithRelations();
        $draft->setPublishedResource($dish);
        $image = self::dish();
        $draft->hold($relation, $image);
        self::persistAndFlush($image, $dish, $draft, ...self::onPage($dish));

        self::assertSame([], self::scannedComponents($client));
    }

    #[DataProvider('holderDeletions')]
    public function test_deleting_one_of_two_components_that_hold_a_component_keeps_it(int|string $deleted): void
    {
        $client = self::adminClient();
        $first = self::dish();
        $second = self::dish();
        $image = self::dish();
        $first->hold('photo', $image);
        $second->hold('photo', $image);
        $placed = self::onPage($first);
        self::persistAndFlush($image, $first, $second, ...$placed, ...self::onPage($second, 'second'));

        self::requestJsonLd($client, 'DELETE', self::iriOf('component' === $deleted ? $first : $placed[$deleted]));

        self::assertResponseStatusCodeSame(204);
        self::assertFalse(self::exists($first));
        self::assertTrue(self::exists($image));
        self::assertSame([], self::scannedComponents($client));
    }

    /**
     * @return iterable<string, array{int|string}>
     */
    public static function holderDeletions(): iterable
    {
        yield 'the component is deleted' => ['component'];
        yield 'its group is deleted' => [1];
        yield 'its position is deleted' => [2];
    }

    public function test_deleting_the_only_position_of_a_component_that_another_component_holds_keeps_it(): void
    {
        $client = self::adminClient();
        $dish = self::dish();
        $image = self::dish();
        $dish->hold('photo', $image);
        $placed = self::onPage($image, 'image');
        self::persistAndFlush($image, $dish, ...$placed, ...self::onPage($dish));

        self::requestJsonLd($client, 'DELETE', self::iriOf($placed[2]));

        self::assertResponseStatusCodeSame(204);
        self::assertTrue(self::exists($image));
    }

    public function test_deleting_the_last_component_that_holds_a_component_leaves_it_for_the_scan(): void
    {
        $client = self::adminClient();
        $dish = self::dish();
        $image = self::dish();
        $dish->hold('photo', $image);
        self::persistAndFlush($image, $dish, ...self::onPage($dish));

        self::requestJsonLd($client, 'DELETE', self::iriOf($dish));

        self::assertResponseStatusCodeSame(204);
        self::assertSame([self::iriOf($image)], self::scannedComponents($client));
    }

    #[DataProvider('relations')]
    public function test_the_usage_counts_the_component_holding_it_and_locates_where_that_component_appears(string $relation): void
    {
        $client = self::adminClient();
        $dish = self::dish();
        $image = self::dish();
        $dish->hold($relation, $image);
        $placed = self::onPage($dish);
        self::persistAndFlush($image, $dish, ...$placed);

        self::requestJsonLd($client, 'GET', self::iriOf($image) . '/usage');

        self::assertResponseStatusCodeSame(200);
        self::assertJsonNodeSame('positionCount', 0);
        self::assertJsonNodeSame('pageDataCount', 0);
        self::assertJsonNodeSame('componentCount', 1);
        self::assertJsonNodeSame('total', 1);
        self::assertSame([[
            'componentPosition' => null,
            'pageDataProperty' => null,
            'pageData' => null,
            'component' => self::iriOf($dish),
            'property' => $relation,
            'layout' => null,
            'renderedOn' => [['iri' => self::iriOf($placed[0]), 'title' => 'Menu', 'routePath' => null]],
            'renderedOnCount' => 1,
        ]], self::lastJson()['locations']);
    }

    private static function adminClient(): Client
    {
        $client = static::createClient();
        self::loginAsAdmin($client);

        return $client;
    }

    private static function dish(): DummyComponentWithRelations
    {
        $dish = new DummyComponentWithRelations();
        $dish->setPublishedAt(new \DateTime('-1 day'));

        return $dish;
    }

    /**
     * @return array{Page, ComponentGroup, ComponentPosition}
     */
    private static function onPage(AbstractComponent $component, string $reference = 'menu'): array
    {
        $page = self::newPage($reference);
        $page->setTitle('Menu');
        $group = self::newComponentGroup($reference);
        $page->addComponentGroup($group);

        return [$page, $group, self::newComponentPosition($group, $component, 0)];
    }

    private static function exists(AbstractComponent $component): bool
    {
        $manager = self::getEntityManager();
        $manager->clear();

        return null !== $manager->find(AbstractComponent::class, $component->getId());
    }

    /**
     * @return list<string>
     */
    private static function sortedIris(AbstractComponent ...$components): array
    {
        $iris = array_map(self::iriOf(...), array_values($components));
        sort($iris);

        return $iris;
    }

    /**
     * @return list<string>
     */
    private static function scannedComponents(Client $client): array
    {
        self::requestJsonLd($client, 'POST', '/_/orphaned_resources/scan');
        self::assertResponseStatusCodeSame(202);
        self::requestJsonLd($client, 'GET', '/_/orphaned_resources');

        return self::lastJson()['components'];
    }

    /**
     * @return list<string>
     */
    private static function deleteAll(Client $client): array
    {
        self::requestJsonLd($client, 'POST', '/_/orphaned_resources/delete', '{"all": true}');
        self::assertResponseStatusCodeSame(200);

        return self::lastJson()['deleted']['components'];
    }
}
