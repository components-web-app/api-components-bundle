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

use Cwa\ApiBundle\Entity\Core\ComponentGroup;
use Cwa\ApiBundle\Entity\Core\ComponentPosition;
use Cwa\ApiBundle\Entity\Core\Page;
use Cwa\ApiBundle\Fixture\Builder\GroupBuilder;
use Cwa\ApiBundle\Fixture\CwaFixtureBuilder;
use Cwa\ApiBundle\Tests\Functional\FunctionalTestCase;
use Cwa\ApiBundle\Tests\Functional\TestBundle\Doctrine\QueryCountingMiddleware;
use Cwa\ApiBundle\Tests\Functional\TestBundle\Entity\DummyComponent;
use Cwa\ApiBundle\Tests\Functional\TestBundle\Entity\DummyHtmlContent;
use Cwa\ApiBundle\Tests\Functional\TestBundle\Entity\DummyNavigationLink;
use PHPUnit\Framework\Attributes\DataProvider;

final class BinListTest extends FunctionalTestCase
{
    use ComponentBinTrait;

    public function test_the_list_says_what_was_binned_by_whom_when_it_goes_and_whether_its_place_still_exists(): void
    {
        $link = new DummyNavigationLink();
        $link->label = ' About us ';
        $plain = new DummyComponent();
        self::buildPage('home', $link, $plain);
        $home = self::iriOf(static::getEntityManager()->getRepository(Page::class)->findOneBy(['reference' => 'home']));
        [$linkPosition, $plainPosition] = [self::positionOnPage($link, 'home'), self::positionOnPage($plain, 'home')];
        self::binInDatabase($plainPosition, '2020-01-02T03:04:05+02:00');
        $client = static::createClient();
        $user = self::loginAsAdmin($client);
        self::bin($client, $linkPosition);

        $response = $client->request('GET', '/_/component_bin');

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('no-store, private', $response->getHeaders()['cache-control'][0]);
        $list = $response->toArray();
        self::assertSame(['/_/component_bin', 'ComponentBin', 2, 30, 1], [$list['@id'], $list['@type'], $list['totalItems'], $list['itemsPerPage'], $list['page']]);
        [$first, $second] = $list['entries'];
        self::assertSame(new \DateTimeImmutable($first['deletedAt'])->modify('+30 days')->format(\DATE_ATOM), $first['removedAt']);
        unset($first['deletedAt'], $first['removedAt']);
        self::assertSame([
            'position' => $linkPosition,
            'component' => self::iriOf($link),
            'componentType' => 'DummyNavigationLink',
            'label' => 'About us',
            'deletedBy' => ['@id' => self::iriOf($user), 'username' => 'new_user'],
            'originalPlaceExists' => true,
            'layout' => null,
            'renderedOn' => [['iri' => $home, 'title' => 'home', 'routePath' => '/home']],
            'renderedOnCount' => 1,
        ], $first);
        self::assertSame([
            'position' => $plainPosition,
            'component' => self::iriOf($plain),
            'componentType' => 'DummyComponent',
            'label' => null,
            'deletedBy' => null,
            'deletedAt' => '2020-01-02T01:04:05+00:00',
            'removedAt' => '2020-02-01T01:04:05+00:00',
            'originalPlaceExists' => true,
            'layout' => null,
            'renderedOn' => [['iri' => $home, 'title' => 'home', 'routePath' => '/home']],
            'renderedOnCount' => 1,
        ], $second);
    }

    public function test_rich_text_is_labelled_with_its_first_words_in_the_bin_and_in_the_change_history(): void
    {
        $text = new DummyHtmlContent();
        $text->html = '<h2>Opening&nbsp;hours</h2><p>We are open every day of the week except for the holidays</p>';
        self::buildPage('home', $text);
        $client = self::adminClient();
        $changed = $client->request('PATCH', self::iriOf($text), ['json' => ['html' => $text->html . '<p>Closed on Sundays</p>'], 'headers' => ['Content-Type' => 'application/merge-patch+json']]);
        self::assertSame(200, $changed->getStatusCode());
        self::bin($client, self::positionsOf($text)[0]);

        $label = 'Opening hours We are open every day of the week except for…';
        self::assertSame($label, self::binned($client)['entries'][0]['label']);
        self::assertSame([$label, $label], array_column($client->request('GET', '/_/change_history_entries?resource=' . self::iriOf($text))->toArray()['entries'], 'label'));
    }

    public function test_a_place_that_has_gone_is_said_so(): void
    {
        $component = new DummyComponent();
        self::buildPage('home', $component);
        self::binInDatabase(self::positionOnPage($component, 'home'));
        static::getEntityManager()->getConnection()->executeStatement('DELETE FROM ' . static::getEntityManager()->getClassMetadata(ComponentGroup::class)->getTableName());

        $entry = self::binned(self::adminClient())['entries'][0];
        self::assertSame([false, null, [], 0], [$entry['originalPlaceExists'], $entry['layout'], $entry['renderedOn'], $entry['renderedOnCount']]);
    }

    public function test_the_old_place_names_every_page_a_container_is_on_and_none_once_the_container_is_binned_too(): void
    {
        $container = new DummyComponent();
        $inner = new DummyNavigationLink();
        self::buildSite(static function (CwaFixtureBuilder $cwa) use ($container, $inner): void {
            $cwa->component($container)->group('inside', [], static fn (GroupBuilder $group) => $group->add($inner));
            self::addPage($cwa, 'about', $container);
            self::addPage($cwa, 'contact', $container);
        });
        self::binInDatabase(self::positionsOf($inner)[0]);
        $client = self::adminClient();

        [$entry] = self::binned($client)['entries'];
        self::assertSame([['/about', '/contact'], 2], [array_column($entry['renderedOn'], 'routePath'), $entry['renderedOnCount']]);

        foreach (self::positionsOf($container) as $position) {
            self::bin($client, $position);
        }
        $entries = array_column(self::binned($client)['entries'], null, 'component');
        $entry = $entries[self::iriOf($inner)];
        self::assertSame([true, [], 0], [$entry['originalPlaceExists'], $entry['renderedOn'], $entry['renderedOnCount']]);
    }

    public function test_the_list_is_paged_newest_first_with_the_same_number_of_queries_for_any_page_size(): void
    {
        $components = array_map(static fn (): DummyNavigationLink => new DummyNavigationLink(), range(1, 32));
        self::buildPage('home', ...$components);
        $entityManager = static::getEntityManager();
        $positions = $entityManager->getRepository(ComponentPosition::class)->findBy([], ['id' => 'ASC']);
        $positions[0]->bin(new \DateTimeImmutable('2020-01-01T00:00:00Z'));
        $entityManager->flush();
        $count = static function (): int {
            $client = self::adminClient();
            QueryCountingMiddleware::reset();
            self::assertSame(200, $client->request('GET', '/_/component_bin')->getStatusCode());

            return QueryCountingMiddleware::count();
        };
        $one = $count();
        foreach (static::getEntityManager()->getRepository(ComponentPosition::class)->findBy([], ['id' => 'ASC']) as $index => $position) {
            if (!$position->isBinned()) {
                $position->bin(new \DateTimeImmutable('2020-01-01T00:00:00Z')->modify(\sprintf('+%d minutes', $index)));
            }
        }
        static::getEntityManager()->flush();

        self::assertSame($one, $count());

        $client = self::adminClient();
        $pages = [self::binned($client), self::binned($client, 2), self::binned($client, 3)];
        self::assertSame([32, 32, 32], array_column($pages, 'totalItems'));
        self::assertSame([30, 2, 0], array_map(static fn (array $page): int => \count($page['entries']), $pages));
        $dates = [...array_column($pages[0]['entries'], 'deletedAt'), ...array_column($pages[1]['entries'], 'deletedAt')];
        $sorted = $dates;
        rsort($sorted);
        self::assertSame($sorted, $dates);
        self::assertCount(32, array_unique($dates));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideInvalidPages(): iterable
    {
        yield 'zero' => ['page=0'];
        yield 'a word' => ['page=one'];
        yield 'a list' => ['page[]=1'];
    }

    #[DataProvider('provideInvalidPages')]
    public function test_an_invalid_page_is_refused(string $query): void
    {
        self::assertSame(400, self::adminClient()->request('GET', '/_/component_bin?' . $query)->getStatusCode());
    }

    public function test_the_list_works_and_names_no_one_with_the_change_history_off(): void
    {
        static::bootKernel(['bundleConfig' => ['change_history' => ['enabled' => false], 'bin' => ['max_age_days' => 7]]]);
        $link = new DummyNavigationLink();
        $link->label = 'About';
        self::buildSite(static fn (CwaFixtureBuilder $cwa) => self::addPage($cwa, 'home', $link));
        $client = self::adminClient();
        self::bin($client, self::positionOnPage($link, 'home'));

        [$entry] = self::binned($client)['entries'];

        self::assertSame(['About', null], [$entry['label'], $entry['deletedBy']]);
        self::assertSame(new \DateTimeImmutable($entry['deletedAt'])->modify('+7 days')->format(\DATE_ATOM), $entry['removedAt']);
    }
}
