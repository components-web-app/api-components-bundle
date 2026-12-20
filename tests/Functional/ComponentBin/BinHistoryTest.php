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

use Cwa\ApiBundle\Entity\Core\Page;
use Cwa\ApiBundle\Tests\Functional\ChangeHistory\ChangeHistoryTrait;
use Cwa\ApiBundle\Tests\Functional\FunctionalTestCase;
use Cwa\ApiBundle\Tests\Functional\TestBundle\Entity\DummyComponent;

final class BinHistoryTest extends FunctionalTestCase
{
    use ChangeHistoryTrait;
    use ComponentBinTrait;

    public function test_binning_and_restoring_are_their_own_kinds_and_no_history_restore_takes_anything_out_of_the_bin(): void
    {
        [$component, $other] = [new DummyComponent(), new DummyComponent()];
        self::buildPage('home', $component, $other);
        $position = self::positionOnPage($component, 'home');
        $group = self::iriOf(self::storedPosition($position)->componentGroup);
        $client = self::adminClient();
        self::clearHistory();
        self::requestJsonLd($client, 'PATCH', $position, ['component' => self::iriOf($other)]);
        self::assertResponseIsSuccessful();

        self::bin($client, $position);

        $entries = self::historyEntries($client);
        self::assertSame(['bin', 'update'], array_column($entries, 'kind'));
        self::assertSame([$position, ['componentGroup' => $group], ['componentGroup' => null], false], [$entries[0]['resource'], $entries[0]['before'], $entries[0]['after'], $entries[0]['canRestore']]);
        self::assertSame(422, self::restore($client, $entries[0]['id'])->getStatusCode());
        foreach ([self::previewRestore($client, $entries[1]['id']), self::restore($client, $entries[1]['id'])] as $response) {
            self::assertSame([409, 'binned'], [$response->getStatusCode(), $response->toArray(false)['reason']]);
        }
        self::assertTrue(self::storedPosition($position)->isBinned());
        self::assertSame(['bin'], array_column(self::historyEntries($client, ['kind' => 'bin']), 'kind'));

        self::restoreFromBin($client, $position);

        [$unbin] = self::historyEntries($client);
        self::assertSame(['unbin', ['componentGroup' => null], ['componentGroup' => $group], true], [$unbin['kind'], $unbin['before'], $unbin['after'], $unbin['canRestore']]);
        self::assertSame(200, self::previewRestore($client, $unbin['id'])->getStatusCode());
    }

    public function test_moving_a_binned_component_to_another_place_is_recorded_as_taking_it_out(): void
    {
        $component = new DummyComponent();
        self::buildPage('home', $component);
        self::buildPage('other', new DummyComponent());
        $position = self::positionOnPage($component, 'home');
        $pages = static::getEntityManager()->getRepository(Page::class);
        $group = self::iriOf($pages->findOneBy(['reference' => 'other'])->getComponentGroups()->first());
        $client = self::adminClient();
        self::bin($client, $position);

        self::requestJsonLd($client, 'POST', self::iriOf($component) . '/move', ['from' => ['componentPosition' => $position], 'to' => ['componentGroup' => $group]]);

        self::assertResponseIsSuccessful();
        self::assertSame('unbin', self::historyEntries($client, ['resource' => $position])[0]['kind']);
    }
}
