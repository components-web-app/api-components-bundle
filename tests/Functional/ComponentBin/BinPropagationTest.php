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
use Cwa\ApiBundle\Entity\Core\Page;
use Cwa\ApiBundle\Fixture\CwaFixtureBuilder;
use Cwa\ApiBundle\Tests\Functional\FunctionalTestCase;
use Cwa\ApiBundle\Tests\Functional\TestBundle\Entity\DummyComponent;
use Cwa\ApiBundle\Tests\Functional\TestBundle\Entity\DummyComponentWithRelations;
use Cwa\ApiBundle\Tests\Functional\TestBundle\Entity\DummyPublishableComponent;
use Cwa\ApiBundle\Tests\Functional\TestBundle\Stub\HubStub;
use Cwa\ApiBundle\Tests\Functional\Trait\CacheTagsTrait;
use Cwa\ApiBundle\Tests\Functional\Trait\MercureTrait;
use PHPUnit\Framework\Attributes\DataProvider;

final class BinPropagationTest extends FunctionalTestCase
{
    use CacheTagsTrait;
    use ComponentBinTrait;
    use MercureTrait;

    private const string CLIENT_ID = '6f1d7c62-9f5b-4c0e-8f9e-0d2a7a3c1b11';

    /**
     * @return iterable<string, array{\Closure(): AbstractComponent}>
     */
    public static function provideComponents(): iterable
    {
        yield 'a component' => [static fn (): DummyComponent => new DummyComponent()];
        yield 'a published component' => [static fn (): DummyPublishableComponent => self::newPublishable('published', '-1 day')];
        yield 'a draft nobody has seen' => [static fn (): DummyPublishableComponent => self::newPublishable('draft', null)];
    }

    /**
     * @param \Closure(): AbstractComponent $create
     */
    #[DataProvider('provideComponents')]
    public function test_an_open_page_sees_the_same_public_messages_for_a_bin_as_for_a_delete(\Closure $create): void
    {
        [$deleted, $binned] = [$create(), $create()];
        self::buildSite(static function (CwaFixtureBuilder $cwa) use ($deleted, $binned): void {
            self::addPage($cwa, 'one', $deleted);
            self::addPage($cwa, 'two', $binned);
        });
        $published = [];
        foreach (['one' => $deleted, 'two' => $binned] as $page => $component) {
            $position = self::positionOnPage($component, $page);
            $names = [$position => 'position', self::iriOf($component) => 'component', self::iriOf(self::storedPosition($position)->componentGroup) => 'group'];
            $client = self::adminClient();
            HubStub::clearPublished();
            'one' === $page ? $client->request('DELETE', $position) : self::bin($client, $position);
            self::assertResponseIsSuccessful();
            $published[$page] = self::publicMessages($names);
        }

        self::assertSame(['@id'], $published['two']['position'] ?? null);
        self::assertSame($published['one'], $published['two']);
    }

    public function test_the_position_is_deleted_for_everyone_and_the_group_is_published_without_it(): void
    {
        [$component, $kept] = [self::newPublishable('gone', '-1 day'), self::newPublishable('kept', '-1 day')];
        self::buildPage('home', $component, $kept);
        $position = self::positionOnPage($component, 'home');
        $group = self::iriOf(self::storedPosition($position)->componentGroup);
        $client = self::adminClient();
        HubStub::clearPublished();

        $client->request('POST', $position . '/bin', ['headers' => ['X-CWA-Client-Id' => self::CLIENT_ID]]);

        self::assertResponseIsSuccessful();
        self::assertSame(['@id' => $position], self::mercureUpdateData(self::mercureUpdateFor($position, false)));
        $private = self::mercureUpdateFor($position, true);
        self::assertStringEndsWith('?draft=1', self::mercureTopicsWithoutOrigin($private)[0]);
        $data = self::mercureUpdateData($private);
        self::assertSame([$position, true, self::CLIENT_ID], [$data['@id'], $data['_metadata']['deleted'], $data['_metadata']['lastWrite']['clientId']]);
        self::assertSame([self::positionOnPage($kept, 'home')], self::mercureUpdateData(self::mercureUpdateFor($group, false))['componentPositions']);
        self::assertSame(['@id' => self::iriOf($component)], self::mercureUpdateData(self::mercureUpdateFor(self::iriOf($component), false)));
        self::assertNotContains($position, self::mercureUpdateData(self::mercureUpdateFor(self::iriOf($component), true))['componentPositions']);
    }

    public function test_a_component_still_on_another_live_page_is_not_deleted_for_everyone(): void
    {
        $component = self::newPublishable('shared', '-1 day');
        self::buildSite(static function (CwaFixtureBuilder $cwa) use ($component): void {
            self::addPage($cwa, 'home', $component);
            self::addPage($cwa, 'other', $component);
        });
        $client = self::adminClient();
        HubStub::clearPublished();

        self::bin($client, self::positionOnPage($component, 'home'));

        $data = self::mercureUpdateData(self::mercureUpdateFor(self::iriOf($component), false));
        self::assertSame('DummyPublishableComponent', $data['@type']);
        self::assertSame([self::positionOnPage($component, 'other')], $data['componentPositions']);
    }

    public function test_a_component_never_public_and_used_elsewhere_is_not_named_publicly_as_for_a_delete(): void
    {
        [$deleted, $binned] = [new DummyComponent(), new DummyComponent()];
        self::buildSite(static function (CwaFixtureBuilder $cwa) use ($deleted, $binned): void {
            foreach (['one', 'two'] as $page) {
                self::addPage($cwa, $page, $deleted, $binned)->liveAt(null);
            }
        });
        foreach ([$deleted, $binned] as $component) {
            $position = self::positionOnPage($component, 'one');
            $client = self::adminClient();
            HubStub::clearPublished();
            $component === $deleted ? $client->request('DELETE', $position) : self::bin($client, $position);
            self::assertResponseIsSuccessful();
            self::assertArrayHasKey('position', self::publicMessages([$position => 'position']));
            self::assertArrayNotHasKey('component', self::publicMessages([self::iriOf($component) => 'component']));
        }
    }

    public function test_restoring_publishes_the_position_the_group_and_the_component_like_a_new_placement(): void
    {
        $component = self::newPublishable('shared', '-1 day');
        self::buildPage('home', $component);
        $position = self::positionOnPage($component, 'home');
        $group = self::iriOf(self::storedPosition($position)->componentGroup);
        self::binInDatabase($position);
        $client = self::adminClient();
        HubStub::clearPublished();

        self::restoreFromBin($client, $position);

        self::assertResponseIsSuccessful();
        $data = self::mercureUpdateData(self::mercureUpdateFor($position, false));
        self::assertSame(['ComponentPosition', $group, self::iriOf($component)], [$data['@type'], $data['componentGroup'], $data['component']]);
        self::assertSame([$position], self::mercureUpdateData(self::mercureUpdateFor($group, false))['componentPositions']);
        self::assertSame('DummyPublishableComponent', self::mercureUpdateData(self::mercureUpdateFor(self::iriOf($component), false))['@type']);
    }

    public function test_a_write_to_a_binned_component_publishes_nothing_publicly(): void
    {
        $component = self::newPublishable('in the bin', '-1 day');
        self::buildPage('home', $component);
        $position = self::positionOnPage($component, 'home');
        self::binInDatabase($position);
        $client = self::adminClient();
        HubStub::clearPublished();

        self::requestJsonLd($client, 'PATCH', self::iriOf($component) . '?published=true', ['reference' => 'changed']);

        self::assertResponseIsSuccessful();
        foreach (self::mercureUpdates() as $update) {
            self::assertTrue($update->isPrivate(), $update->getData());
        }
    }

    public function test_binning_and_restoring_purge_the_group_the_manifest_and_everything_inside_the_component(): void
    {
        [$container, $child, $grandchild, $held] = [self::newHolder(), new DummyComponent(), new DummyComponent(), self::newHolder()];
        $container->hold('photo', $held);
        self::buildSite(static function (CwaFixtureBuilder $cwa) use ($container, $child, $grandchild): void {
            $cwa->component($container)->group('outer')->add($child);
            $cwa->component($child)->group('inner')->add($grandchild);
            self::addPage($cwa, 'home', $container);
        });
        $position = self::positionOnPage($container, 'home');
        $tags = [
            $position,
            self::iriOf(self::storedPosition($position)->componentGroup),
            self::manifestCacheTag(self::iriOf(static::getEntityManager()->getRepository(Page::class)->findOneBy(['reference' => 'home']))),
            ...array_map(self::iriOf(...), [$container, $child, $grandchild, $held]),
        ];

        foreach ([self::bin(...), self::restoreFromBin(...)] as $write) {
            $client = self::adminClient();
            $write($client, $position);
            self::assertResponseIsSuccessful();
            foreach ($tags as $tag) {
                self::assertCacheTagPurged($tag);
            }
        }
        self::assertSame([200, 200, 200, 200], self::anonymousStatuses($container, $child, $grandchild, $held));
    }

    /**
     * @param array<string, string> $names
     *
     * @return array<string, list<string>>
     */
    private static function publicMessages(array $names): array
    {
        $messages = [];
        foreach (self::mercureUpdates() as $update) {
            if (!$update->isPrivate()) {
                $data = self::mercureUpdateData($update);
                $messages[$names[$data['@id']] ?? $data['@id']] = array_keys($data);
            }
        }
        ksort($messages);

        return $messages;
    }

    private static function newPublishable(string $reference, ?string $publishedAt): DummyPublishableComponent
    {
        $component = new DummyPublishableComponent();
        $component->reference = $reference;
        $component->setPublishedAt(null === $publishedAt ? null : new \DateTime($publishedAt));

        return $component;
    }

    private static function newHolder(): DummyComponentWithRelations
    {
        $holder = new DummyComponentWithRelations();
        $holder->setPublishedAt(new \DateTime('-1 day'));

        return $holder;
    }
}
