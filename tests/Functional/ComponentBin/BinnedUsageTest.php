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

use Cwa\ApiBundle\Entity\Core\ComponentPosition;
use Cwa\ApiBundle\Fixture\CwaFixtureBuilder;
use Cwa\ApiBundle\Tests\Functional\FunctionalTestCase;
use Cwa\ApiBundle\Tests\Functional\TestBundle\Entity\DummyComponent;
use Cwa\ApiBundle\Tests\Functional\TestBundle\Entity\DummyPublishableComponent;

final class BinnedUsageTest extends FunctionalTestCase
{
    use ComponentBinTrait;

    public function test_usage_leaves_out_a_binned_placement(): void
    {
        $component = new DummyComponent();
        self::buildOnTwoPages($component);
        $kept = self::positionOnPage($component, 'other');
        self::binInDatabase(self::positionOnPage($component, 'home'));
        $client = self::adminClient();

        $usage = self::requestJsonLd($client, 'GET', self::iriOf($component) . '/usage')->toArray();

        self::assertSame([1, 1], [$usage['positionCount'], $usage['total']]);
        self::assertSame([$kept], array_column($usage['locations'], 'componentPosition'));
    }

    public function test_usage_of_what_a_binned_container_holds_names_no_page(): void
    {
        [$container, $child] = [new DummyComponent(), new DummyComponent()];
        self::buildSite(static function (CwaFixtureBuilder $cwa) use ($container, $child): void {
            $cwa->component($container)->group('outer')->add($child);
            self::addPage($cwa, 'home', $container);
        });
        self::binInDatabase(self::positionOnPage($container, 'home'));
        $client = self::adminClient();

        $usage = self::requestJsonLd($client, 'GET', self::iriOf($child) . '/usage')->toArray();

        self::assertSame(1, $usage['total']);
        self::assertSame([[]], array_column($usage['locations'], 'renderedOn'));
    }

    public function test_a_published_component_does_not_count_its_binned_placement(): void
    {
        $component = new DummyPublishableComponent();
        $component->reference = 'shared';
        $component->setPublishedAt(new \DateTime('-1 day'));
        self::buildOnTwoPages($component);
        $client = self::adminClient();
        $locations = static fn (): mixed => self::requestJsonLd($client, 'GET', self::iriOf($component))->toArray()['_metadata']['publishable']['locationCount'] ?? null;
        self::assertSame(2, $locations());
        self::binInDatabase(self::positionOnPage($component, 'home'));
        $client = self::adminClient();

        $locations = static fn (): mixed => self::requestJsonLd($client, 'GET', self::iriOf($component))->toArray()['_metadata']['publishable']['locationCount'] ?? null;
        self::assertSame(1, $locations());
    }

    public function test_deleting_the_live_placement_keeps_a_component_that_is_also_in_the_bin(): void
    {
        $component = new DummyComponent();
        self::buildOnTwoPages($component);
        $binned = self::positionOnPage($component, 'home');
        $live = self::positionOnPage($component, 'other');
        self::binInDatabase($binned);
        $client = self::adminClient();

        self::assertSame(204, $client->request('DELETE', $live)->getStatusCode());

        self::assertResourceExists(self::iriOf($component));
        self::assertResourceExists($binned);
    }

    public function test_deleting_one_binned_placement_for_good_keeps_a_component_placed_live_or_binned_elsewhere(): void
    {
        $component = new DummyComponent();
        self::buildOnTwoPages($component);
        [$home, $other] = [self::positionOnPage($component, 'home'), self::positionOnPage($component, 'other')];
        self::binInDatabase($home);
        $client = self::adminClient();

        self::assertSame(204, $client->request('DELETE', $home)->getStatusCode());
        self::assertResourceNotExists($home);
        self::assertResourceExists(self::iriOf($component));
        self::assertSame([200], self::anonymousStatuses($component));

        $second = self::addSecondBinnedPlacement($component, $other);
        self::binInDatabase($other);
        $client = self::adminClient();
        self::assertSame(204, $client->request('DELETE', $second)->getStatusCode());
        self::assertResourceExists(self::iriOf($component));
        self::assertResourceExists($other);

        self::assertSame(204, $client->request('DELETE', $other)->getStatusCode());
        self::assertResourceNotExists(self::iriOf($component));
    }

    public function test_deleting_the_container_a_placement_was_binned_from_keeps_it_in_the_bin_with_no_original_place(): void
    {
        [$container, $child] = [new DummyComponent(), new DummyComponent()];
        self::buildSite(static function (CwaFixtureBuilder $cwa) use ($container, $child): void {
            $cwa->component($container)->group('outer')->add($child);
            self::addPage($cwa, 'home', $container);
        });
        [$binned] = self::positionsOf($child);
        $containerPosition = self::positionOnPage($container, 'home');
        self::binInDatabase($binned);
        $client = self::adminClient();

        self::assertSame(204, $client->request('DELETE', $containerPosition)->getStatusCode());

        self::assertResourceNotExists(self::iriOf($container));
        self::assertResourceExists(self::iriOf($child));
        $stored = self::storedPosition($binned);
        self::assertTrue($stored->isBinned());
        self::assertNull($stored->getDeletedFrom());
    }

    private static function buildOnTwoPages(DummyComponent|DummyPublishableComponent $component): void
    {
        self::buildSite(static function (CwaFixtureBuilder $cwa) use ($component): void {
            self::addPage($cwa, 'home', $component);
            self::addPage($cwa, 'other', $component);
        });
    }

    private static function addSecondBinnedPlacement(DummyComponent $component, string $besideIri): string
    {
        $beside = self::storedPosition($besideIri);
        $position = new ComponentPosition();
        $position->component = $beside->component;
        $position->componentGroup = $beside->componentGroup;
        $position->sortValue = 5;
        $position->createdAt = new \DateTimeImmutable();
        $position->modifiedAt = new \DateTime();
        static::getEntityManager()->persist($position);
        static::getEntityManager()->flush();
        $iri = self::iriOf($position);
        self::binInDatabase($iri);

        return $iri;
    }
}
