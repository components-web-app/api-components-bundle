<?php

/*
 * This file is part of the CWA API Bundle
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Cwa\ApiBundle\Tests\Functional\ComponentBin;

use Cwa\ApiBundle\Fixture\CwaFixtureBuilder;
use Cwa\ApiBundle\Tests\Functional\FunctionalTestCase;
use Cwa\ApiBundle\Tests\Functional\TestBundle\Entity\DummyComponent;
use Cwa\ApiBundle\Tests\Functional\TestBundle\Entity\DummyComponentWithRelations;
use Cwa\ApiBundle\Tests\Functional\TestBundle\Entity\DummyPublishableComponent;
use PHPUnit\Framework\Attributes\DataProvider;

final class BinnedVisibilityTest extends FunctionalTestCase
{
    use ComponentBinTrait;

    public function test_a_component_only_in_the_bin_and_everything_inside_it_is_refused_to_anonymous_callers(): void
    {
        [$container, $child, $grandchild] = [new DummyComponent(), new DummyComponent(), new DummyComponent()];
        self::buildSite(static function (CwaFixtureBuilder $cwa) use ($container, $child, $grandchild): void {
            $cwa->component($container)->group('outer')->add($child);
            $cwa->component($child)->group('inner')->add($grandchild);
            self::addPage($cwa, 'home', $container);
        });
        self::assertSame([200, 200, 200], self::anonymousStatuses($container, $child, $grandchild));

        self::binInDatabase(self::positionOnPage($container, 'home'));

        self::assertSame([401, 401, 401], self::anonymousStatuses($container, $child, $grandchild));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideRelations(): iterable
    {
        yield 'to one' => ['photo'];
        yield 'to many' => ['photos'];
        yield 'inverse' => ['sides'];
    }

    #[DataProvider('provideRelations')]
    public function test_a_component_placed_nowhere_that_a_binned_component_holds_is_refused_to_anonymous_callers(string $relation): void
    {
        [$holder, $held] = [self::newHolder(), self::newHolder()];
        $holder->hold($relation, $held);
        self::buildSite(static function (CwaFixtureBuilder $cwa) use ($holder, $held): void {
            $cwa->component($held);
            self::addPage($cwa, 'home', $holder);
        });
        self::assertSame([200], self::anonymousStatuses($held));

        self::binInDatabase(self::positionOnPage($holder, 'home'));

        self::assertSame([401, 401], self::anonymousStatuses($holder, $held));
    }

    public function test_a_component_also_on_a_live_page_stays_public_with_what_is_inside_it(): void
    {
        [$container, $child] = [new DummyComponent(), new DummyComponent()];
        self::buildSite(static function (CwaFixtureBuilder $cwa) use ($container, $child): void {
            $cwa->component($container)->group('outer')->add($child);
            self::addPage($cwa, 'home', $container);
            self::addPage($cwa, 'other', $container);
        });

        self::binInDatabase(self::positionOnPage($container, 'home'));

        self::assertSame([200, 200], self::anonymousStatuses($container, $child));
    }

    public function test_a_component_inside_a_binned_container_and_on_a_live_page_stays_public(): void
    {
        [$container, $child] = [new DummyComponent(), new DummyComponent()];
        self::buildSite(static function (CwaFixtureBuilder $cwa) use ($container, $child): void {
            $cwa->component($container)->group('outer')->add($child);
            self::addPage($cwa, 'home', $container);
            self::addPage($cwa, 'other', $child);
        });

        self::binInDatabase(self::positionOnPage($container, 'home'));

        self::assertSame([401, 200], self::anonymousStatuses($container, $child));
    }

    public function test_the_draft_and_the_published_version_of_a_binned_component_are_both_refused(): void
    {
        $published = new DummyPublishableComponent();
        $published->reference = 'published';
        $published->setPublishedAt(new \DateTime('-1 day'));
        $draft = new DummyPublishableComponent();
        $draft->reference = 'draft';
        self::buildSite(static function (CwaFixtureBuilder $cwa) use ($published, $draft): void {
            $cwa->component($published)->draft($draft);
            self::addPage($cwa, 'home', $published);
        });
        self::assertSame([200], self::anonymousStatuses($published));

        self::binInDatabase(self::positionOnPage($published, 'home'));

        self::assertSame(401, self::anonymousStatuses($published)[0]);
        self::assertContains(self::anonymousStatuses($draft)[0], [401, 404]);
    }

    public function test_a_binned_position_is_refused_to_anonymous_callers_and_read_by_an_admin(): void
    {
        $component = new DummyComponent();
        self::buildPage('home', $component);
        $position = self::positionOnPage($component, 'home');
        self::assertSame([200], self::anonymousStatuses($position));

        self::binInDatabase($position);

        self::assertSame([401], self::anonymousStatuses($position));
        $client = static::createClient();
        self::loginAsUser($client);
        self::assertSame(403, self::requestJsonLd($client, 'GET', $position)->getStatusCode());
        static::rebootKernel();
        $client = static::createClient();
        self::loginWithRoles($client, ['ROLE_CMS_EDITOR'], 'editor', 'editor@example.com');
        self::assertSame(200, self::requestJsonLd($client, 'GET', $position)->getStatusCode());
        $response = self::requestJsonLd($client, 'GET', self::iriOf($component));
        self::assertSame(200, $response->getStatusCode());
    }

    public function test_a_binned_position_is_in_no_list_group_or_manifest(): void
    {
        [$binned, $kept] = [new DummyComponent(), new DummyComponent()];
        self::buildPage('home', $binned, $kept);
        $position = self::positionOnPage($binned, 'home');
        $group = self::iriOf(self::storedPosition($position)->componentGroup);

        self::binInDatabase($position);

        $client = static::createClient();
        foreach (['anonymous', 'admin'] as $caller) {
            if ('admin' === $caller) {
                self::loginAsAdmin($client);
            }
            foreach (['/_/component_positions', $group, $group . '/order', '/_/resource_manifest//home'] as $uri) {
                $response = self::requestJsonLd($client, 'GET', $uri);
                self::assertSame(200, $response->getStatusCode(), $caller . ' ' . $uri);
                self::assertStringNotContainsString($position, self::body($response), $caller . ' ' . $uri);
                self::assertStringNotContainsString(self::iriOf($binned), self::body($response), $caller . ' ' . $uri);
            }
            self::assertStringContainsString(self::iriOf($kept), self::body(self::requestJsonLd($client, 'GET', '/_/resource_manifest//home')));
        }
    }

    public function test_component_lists_stay_refused_to_anonymous_callers(): void
    {
        $component = new DummyComponent();
        self::buildPage('home', $component);
        self::binInDatabase(self::positionOnPage($component, 'home'));

        self::assertSame([401], self::anonymousStatuses('/component/dummy_components'));
    }

    public function test_a_shared_component_does_not_name_its_binned_position(): void
    {
        $component = new DummyComponent();
        self::buildSite(static function (CwaFixtureBuilder $cwa) use ($component): void {
            self::addPage($cwa, 'home', $component);
            self::addPage($cwa, 'other', $component);
        });
        $position = self::positionOnPage($component, 'home');
        self::binInDatabase($position);

        $response = self::requestJsonLd(static::createClient(), 'GET', self::iriOf($component));

        self::assertSame(200, $response->getStatusCode());
        self::assertStringNotContainsString($position, self::body($response));
    }

    private static function newHolder(): DummyComponentWithRelations
    {
        $holder = new DummyComponentWithRelations();
        $holder->setPublishedAt(new \DateTime('-1 day'));

        return $holder;
    }
}
