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

use Cwa\ApiBundle\Entity\Core\AbstractComponent;
use Cwa\ApiBundle\Entity\Core\ComponentGroup;
use Cwa\ApiBundle\Entity\Core\ComponentPosition;
use Cwa\ApiBundle\Fixture\CwaFixtureBuilder;
use Cwa\ApiBundle\Tests\Functional\FunctionalTestCase;
use Cwa\ApiBundle\Tests\Functional\TestBundle\Entity\DummyComponent;
use Cwa\ApiBundle\Tests\Functional\TestBundle\Entity\DummyComponentWithRelations;

final class BinnedOrphansTest extends FunctionalTestCase
{
    use ComponentBinTrait;

    public function test_the_health_check_reports_nothing_in_the_bin_and_deleting_every_orphan_keeps_it(): void
    {
        [$container, $child, $grandchild, $held] = [new DummyComponentWithRelations(), new DummyComponent(), new DummyComponent(), new DummyComponentWithRelations()];
        $container->hold('photo', $held);
        self::buildSite(static function (CwaFixtureBuilder $cwa) use ($container, $child, $grandchild): void {
            $cwa->component($container)->group('outer')->add($child);
            $cwa->component($child)->group('inner')->add($grandchild);
            self::addPage($cwa, 'home', $container);
        });
        self::binInDatabase(self::positionOnPage($container, 'home'));
        $orphan = new DummyComponent();
        self::persistAndFlush($orphan);
        $count = static fn (): array => array_map(self::countEntities(...), [ComponentGroup::class, ComponentPosition::class, AbstractComponent::class]);
        [$groups, $positions, $components] = $count();
        $client = self::adminClient();

        self::requestJsonLd($client, 'POST', '/_/content_health/scan');
        $report = self::requestJsonLd($client, 'GET', '/_/content_health')->toArray();
        self::assertSame([], $report['componentGroups']);
        self::assertSame([], $report['componentPositions']);
        self::assertSame([self::iriOf($orphan)], $report['components']);

        self::requestJsonLd($client, 'POST', '/_/content_health/delete', ['all' => true]);
        self::assertResponseStatusCodeSame(200);
        self::assertSame([$groups, $positions, $components - 1], $count());
    }

    public function test_a_binned_position_whose_original_group_and_component_have_gone_is_no_orphan(): void
    {
        $component = new DummyComponent();
        $group = new ComponentGroup();
        $group->reference = 'gone';
        $group->location = 'gone';
        $position = new ComponentPosition();
        $position->component = $component;
        $position->componentGroup = $group;
        $position->sortValue = 0;
        self::persistAndFlush($group, $component, $position);
        $iri = self::iriOf($position);
        self::binInDatabase($iri);
        static::getEntityManager()->getConnection()->executeStatement('DELETE FROM ' . static::getEntityManager()->getClassMetadata(ComponentGroup::class)->getTableName());
        self::assertNull(self::storedPosition($iri)->getDeletedFrom());
        $client = self::adminClient();

        self::requestJsonLd($client, 'POST', '/_/content_health/scan');
        $report = self::requestJsonLd($client, 'GET', '/_/content_health')->toArray();

        self::assertSame([[], [], []], [$report['componentGroups'], $report['componentPositions'], $report['components']]);
    }
}
