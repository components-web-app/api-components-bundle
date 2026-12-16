<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Tests\Functional\ChangeHistory;

use ApiPlatform\Test\Client;
use PHPUnit\Framework\Attributes\DataProvider;
use Silverback\ApiComponentsBundle\Tests\Functional\FunctionalTestCase;
use Silverback\ApiComponentsBundle\Tests\Functional\TestBundle\Doctrine\QueryCountingMiddleware;
use Silverback\ApiComponentsBundle\Tests\Functional\TestBundle\Entity\DummyHtmlContent;
use Silverback\ApiComponentsBundle\Tests\Functional\Trait\ApiRequestTrait;
use Silverback\ApiComponentsBundle\Tests\Functional\Trait\AuthenticationTrait;
use Silverback\ApiComponentsBundle\Tests\Functional\Trait\ResourceTrait;

final class ChangeHistoryEndpointTest extends FunctionalTestCase
{
    use ApiRequestTrait;
    use AuthenticationTrait;
    use ChangeHistoryTrait;
    use ResourceTrait;

    /**
     * @return iterable<string, array{string}>
     */
    public static function accepts(): iterable
    {
        yield 'JSON-LD' => ['application/ld+json'];
        yield 'JSON' => ['application/json'];
        yield 'anything' => ['*/*'];
    }

    #[DataProvider('accepts')]
    public function test_the_list_and_an_entry_are_private_json_whichever_json_is_accepted(string $accept): void
    {
        $client = self::clientWithEdits(1);

        $list = $client->request('GET', '/_/change_history_entries', ['headers' => ['accept' => $accept]]);
        $entry = $list->toArray()['entries'][0];
        $read = $client->request('GET', $entry['@id'], ['headers' => ['accept' => $accept]]);

        self::assertSame(['application/json', 'no-store, private'], [$list->getHeaders()['content-type'][0], $list->getHeaders()['cache-control'][0]]);
        self::assertSame(['@id' => '/_/change_history_entries', '@type' => 'ChangeHistory', 'totalItems' => 1, 'itemsPerPage' => 30, 'page' => 1], array_diff_key($list->toArray(), ['entries' => true]));
        self::assertSame(['application/json', 'no-store, private', $entry], [$read->getHeaders()['content-type'][0], $read->getHeaders()['cache-control'][0], $read->toArray()]);
    }

    public function test_a_bad_query_and_an_unknown_entry_name_what_is_wrong(): void
    {
        $client = self::clientWithEdits(0);

        $badPage = $client->request('GET', '/_/change_history_entries?page=0');
        $missing = $client->request('GET', '/_/change_history_entries/00000000-0000-4000-8000-000000000000');

        self::assertSame([400, 'page must be a positive integer.'], [$badPage->getStatusCode(), $badPage->toArray(false)['detail']]);
        self::assertSame([404, 'There is no such change.'], [$missing->getStatusCode(), $missing->toArray(false)['detail']]);
        self::assertSame(404, $client->request('GET', '/_/change_history_entries/not-a-uuid')->getStatusCode());
    }

    public function test_the_list_reads_the_history_in_the_same_queries_however_many_entries_it_holds(): void
    {
        $client = self::clientWithEdits(0);
        $counts = [];
        foreach ([1, 3] as $edits) {
            self::writeEdits($edits);
            [, $table] = static::getContainer()->get('silverback.api_components.change_history.writer')->table();
            QueryCountingMiddleware::reset();

            self::assertCount($edits, $client->request('GET', '/_/change_history_entries')->toArray()['entries']);
            $counts[] = \count(QueryCountingMiddleware::queriesOnTable($table));
        }

        self::assertSame([$counts[0], $counts[0]], $counts);
        self::assertGreaterThan(0, $counts[0]);
    }

    private static function clientWithEdits(int $edits): Client
    {
        $client = self::createHistoryClient();
        self::loginAsAdmin($client);
        self::writeEdits($edits);

        return $client;
    }

    private static function writeEdits(int $edits): void
    {
        self::clearHistory();
        $changes = [];
        for ($i = 0; $i < $edits; ++$i) {
            $changes[] = ['resourceIri' => '/component/dummy_html_contents/' . $i, 'resourceClass' => DummyHtmlContent::class, 'kind' => 'update', 'label' => null, 'before' => ['html' => null], 'after' => ['html' => '<p>' . $i . '</p>']];
        }
        static::getContainer()->get('silverback.api_components.change_history.writer')->write($changes, ['userId' => null, 'username' => null, 'agentId' => null, 'agentName' => null], false);
        static::rebootKernel();
    }
}
