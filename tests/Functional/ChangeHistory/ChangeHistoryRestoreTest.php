<?php

/*
 * This file is part of the CWA API Bundle
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Cwa\ApiBundle\Tests\Functional\ChangeHistory;

use Cwa\ApiBundle\Command\PurgeChangeHistoryCommand;
use Cwa\ApiBundle\Tests\Functional\Component\ComponentSiteTrait;
use Cwa\ApiBundle\Tests\Functional\Concurrency\ConcurrencyTrait;
use Cwa\ApiBundle\Tests\Functional\FunctionalTestCase;
use Cwa\ApiBundle\Tests\Functional\TestBundle\Doctrine\QueryCountingMiddleware;
use Cwa\ApiBundle\Tests\Functional\TestBundle\Entity\DummyHtmlContent;
use Cwa\ApiBundle\Tests\Functional\TestBundle\Entity\DummyPublishableComponent;
use Cwa\ApiBundle\Tests\Functional\Trait\ApiRequestTrait;
use Cwa\ApiBundle\Tests\Functional\Trait\AuthenticationTrait;
use Cwa\ApiBundle\Tests\Functional\Trait\ConsoleTrait;
use Cwa\ApiBundle\Tests\Functional\Trait\PublishableTrait;
use Cwa\ApiBundle\Tests\Functional\Trait\ResourceTrait;
use Cwa\ApiBundle\Tests\Functional\Trait\SiteTrait;

final class ChangeHistoryRestoreTest extends FunctionalTestCase
{
    use ApiRequestTrait;
    use AuthenticationTrait;
    use ChangeHistoryTrait;
    use ComponentSiteTrait;
    use ConcurrencyTrait;
    use ConsoleTrait;
    use PublishableTrait;
    use ResourceTrait;
    use SiteTrait;

    public function test_restoring_a_version_overwrites_later_edits_and_is_recorded_as_the_newest_change(): void
    {
        $client = self::createHistoryClient();
        self::loginAsAdmin($client);
        $component = self::iriOf(self::createRoutedPageWithComponent('/restore', new DummyHtmlContent())['component']);
        self::clearHistory();
        static::rebootKernel();
        self::requestJsonLd($client, 'PATCH', $component, ['html' => '<p>First</p>']);
        $first = self::entriesFor($client, $component)[0];
        self::loginWithRoles($client, ['ROLE_ADMIN'], 'someone_else', 'else@example.com');
        self::requestJsonLd($client, 'PATCH', $component, ['html' => '<p>Second</p>']);

        $response = self::restore($client, $first['id']);

        self::assertSame(200, $response->getStatusCode(), $response->getContent(false));
        self::assertSame('no-store, private', $response->getHeaders()['cache-control'][0]);
        $body = $response->toArray();
        self::assertSame(['live', 'restore', ['id' => $first['id'], 'createdAt' => $first['createdAt'], 'version' => 'after'], ['html' => '<p>Second</p>'], ['html' => '<p>First</p>'], $component, '<p>First</p>'], [$body['result'], $body['entry']['kind'], $body['entry']['restoredFrom'], $body['entry']['before'], $body['entry']['after'], $body['resource']['@id'], $body['resource']['html']]);
        self::assertSame('<p>First</p>', self::findByIri($component)->html);
        self::assertSame(['restore', 'update', 'update'], array_column(self::entriesFor($client, $component), 'kind'));
    }

    public function test_content_whose_history_starts_with_an_edit_is_put_back_as_it_was_before_it(): void
    {
        $client = self::createHistoryClient();
        self::loginAsAdmin($client);
        $html = new DummyHtmlContent();
        $html->html = '<p>From the fixtures</p>';
        $component = self::iriOf(self::createRoutedPageWithComponent('/before', $html)['component']);
        self::clearHistory();
        static::rebootKernel();
        self::requestJsonLd($client, 'PATCH', $component, ['html' => '<p>Edited</p>']);
        $edit = self::entriesFor($client, $component)[0];

        self::assertSame([], $client->request('GET', '/_/change_history_entries/' . $edit['id'] . '/restore')->toArray()['changes']);
        self::assertSame(['html' => ['now' => '<p>Edited</p>', 'restored' => '<p>From the fixtures</p>']], $client->request('GET', '/_/change_history_entries/' . $edit['id'] . '/restore?version=before')->toArray()['changes']);
        $response = $client->request('POST', '/_/change_history_entries/' . $edit['id'] . '/restore?version=before', ['json' => []]);

        self::assertSame(200, $response->getStatusCode(), $response->getContent(false));
        self::assertSame(['id' => $edit['id'], 'createdAt' => $edit['createdAt'], 'version' => 'before'], $response->toArray()['entry']['restoredFrom']);
        self::assertSame('<p>From the fixtures</p>', self::findByIri($component)->html);
        self::assertSame(400, $client->request('GET', '/_/change_history_entries/' . $edit['id'] . '/restore?version=first')->getStatusCode());
    }

    public function test_restoring_the_entry_below_a_restore_takes_the_restore_back(): void
    {
        $client = self::createHistoryClient();
        self::loginAsAdmin($client);
        $component = self::iriOf(self::createRoutedPageWithComponent('/take-back', new DummyHtmlContent())['component']);
        self::clearHistory();
        static::rebootKernel();
        self::requestJsonLd($client, 'PATCH', $component, ['html' => '<p>First</p>']);
        self::loginWithRoles($client, ['ROLE_ADMIN'], 'someone_else', 'else@example.com');
        self::requestJsonLd($client, 'PATCH', $component, ['html' => '<p>Second</p>']);
        [$second, $first] = self::entriesFor($client, $component);
        self::assertSame(200, self::restore($client, $first['id'])->getStatusCode());

        $below = self::entriesFor($client, $component)[1];
        self::assertSame($second['id'], $below['id']);
        self::assertSame(200, self::restore($client, $below['id'])->getStatusCode());

        self::assertSame('<p>Second</p>', self::findByIri($component)->html);
        $entries = self::entriesFor($client, $component);
        self::assertSame([['restore', $second['id']], ['restore', $first['id']], ['update', null], ['update', null]], array_map(static fn (array $entry): array => [$entry['kind'], $entry['restoredFrom']['id'] ?? null], $entries));
        self::assertSame([['html' => '<p>First</p>'], ['html' => '<p>Second</p>']], [$entries[0]['before'], $entries[0]['after']]);
    }

    public function test_the_preview_lists_what_would_change_and_writes_nothing(): void
    {
        $client = self::createHistoryClient();
        self::loginAsAdmin($client);
        $component = self::iriOf(self::createRoutedPageWithComponent('/preview', new DummyHtmlContent())['component']);
        self::clearHistory();
        static::rebootKernel();
        self::requestJsonLd($client, 'PATCH', $component, ['html' => '<p>First</p>']);
        $first = self::entriesFor($client, $component)[0]['id'];
        self::loginWithRoles($client, ['ROLE_ADMIN'], 'someone_else', 'else@example.com');
        self::requestJsonLd($client, 'PATCH', $component, ['html' => '<p>Second</p>']);
        QueryCountingMiddleware::reset();

        $response = self::previewRestore($client, $first);

        self::assertSame(200, $response->getStatusCode(), $response->getContent(false));
        self::assertSame(['changes' => ['html' => ['now' => '<p>Second</p>', 'restored' => '<p>First</p>']], 'result' => 'live'], $response->toArray());
        self::assertSame('no-store, private', $response->getHeaders()['cache-control'][0]);
        self::assertNotSame([], QueryCountingMiddleware::queries());
        self::assertSame([], array_values(array_filter(QueryCountingMiddleware::queries(), static fn (string $sql): bool => 1 === preg_match('/^\s*(INSERT|UPDATE|DELETE)\b/i', $sql))));
        self::assertSame('<p>Second</p>', self::findByIri($component)->html);
        self::assertCount(2, self::entriesFor($client, $component));
    }

    public function test_a_component_with_drafts_is_restored_into_its_draft_and_never_published(): void
    {
        $client = self::createHistoryClient();
        self::loginAsAdmin($client);
        $published = self::iriOf(self::createPublishable(new \DateTime('-1 day')));
        self::clearHistory();
        static::rebootKernel();
        self::requestJsonLd($client, 'PATCH', $published, ['reference' => 'second']);
        $draft = json_decode((string) $client->getResponse()?->getContent(), true)['@id'];
        $second = self::entriesFor($client, $published)[0]['id'];
        self::loginWithRoles($client, ['ROLE_ADMIN'], 'someone_else', 'else@example.com');
        self::requestJsonLd($client, 'PATCH', $draft, ['reference' => 'third']);

        self::assertSame(['changes' => ['reference' => ['now' => 'third', 'restored' => 'second']], 'result' => 'draft'], self::previewRestore($client, $second)->toArray());
        $response = self::restore($client, $second);

        self::assertSame(200, $response->getStatusCode(), $response->getContent(false));
        self::assertSame(['draft', $draft], [$response->toArray()['result'], $response->toArray()['resource']['@id']]);
        $live = self::getEntityManager()->find(DummyPublishableComponent::class, self::findByIri($published)->getId());
        self::assertSame(['is_published', 'second', null], [$live->reference, $live->getDraftResource()?->reference, $live->getDraftResource()?->getPublishedAt()]);

        self::requestJsonLd($client, 'PATCH', $draft, ['publishedAt' => 'now']);
        self::requestJsonLd($client, 'PATCH', $published, ['reference' => 'fourth']);
        self::requestJsonLd($client, 'PATCH', json_decode((string) $client->getResponse()?->getContent(), true)['@id'], ['publishedAt' => 'now']);
        static::getEntityManager()->clear();
        self::assertSame(200, self::restore($client, $second)->getStatusCode());
        $live = self::getEntityManager()->find(DummyPublishableComponent::class, self::findByIri($published)->getId());
        self::assertSame(['fourth', 'second'], [$live->reference, $live->getDraftResource()?->reference]);
    }

    public function test_restoring_a_route_schedule_puts_back_the_end_it_set_with_its_live_at(): void
    {
        $client = self::createHistoryClient();
        self::loginAsAdmin($client);
        $route = self::iriOf(self::createRoutedPageWithComponent('/window')['route']);
        self::clearHistory();
        static::rebootKernel();
        [$firstAt, $firstUntil, $laterAt] = [gmdate(\DATE_ATOM, time() + 86400), gmdate(\DATE_ATOM, time() + 2 * 86400), gmdate(\DATE_ATOM, time() + 3 * 86400)];
        self::requestJsonLd($client, 'PATCH', $route, ['liveAt' => $firstAt, 'liveUntil' => $firstUntil]);
        self::assertResponseIsSuccessful();
        $first = self::entriesFor($client, $route)[0];
        self::assertSame(['schedule', ['liveAt' => $firstAt, 'liveUntil' => $firstUntil]], [$first['kind'], $first['after']]);
        self::requestJsonLd($client, 'PATCH', $route, ['liveAt' => $laterAt, 'liveUntil' => null]);
        self::assertResponseIsSuccessful();

        self::assertSame(['liveAt' => ['now' => $laterAt, 'restored' => $firstAt], 'liveUntil' => ['now' => null, 'restored' => $firstUntil]], self::previewRestore($client, $first['id'])->toArray()['changes']);
        $response = self::restore($client, $first['id']);

        self::assertSame(200, $response->getStatusCode(), $response->getContent(false));
        $restored = self::findByIri($route);
        self::assertSame([$firstAt, $firstUntil], [$restored->getLiveAt()?->format(\DATE_ATOM), $restored->getLiveUntil()?->format(\DATE_ATOM)]);
    }

    public function test_a_reorder_puts_back_that_order_live(): void
    {
        $client = self::createHistoryClient();
        self::loginAsAdmin($client);
        $site = self::createGroupWithComponentIris(2);
        self::clearHistory();
        static::rebootKernel();
        self::requestJsonLd($client, 'PATCH', $site['group'] . '/order', ['componentPositions' => array_reverse($site['positions'])]);
        $reorder = self::entriesFor($client, $site['group'])[0]['id'];
        self::loginWithRoles($client, ['ROLE_ADMIN'], 'someone_else', 'else@example.com');
        self::requestJsonLd($client, 'PATCH', $site['group'] . '/order', ['componentPositions' => $site['positions']]);

        self::assertSame(['changes' => ['componentPositions' => ['now' => $site['positions'], 'restored' => array_reverse($site['positions'])]], 'result' => 'live'], self::previewRestore($client, $reorder)->toArray());
        self::assertSame(200, self::restore($client, $reorder)->getStatusCode());

        self::assertSame(array_reverse($site['positions']), $client->request('GET', $site['group'] . '/order')->toArray()['componentPositions']);
    }

    public function test_a_version_of_a_resource_that_is_gone_is_a_conflict(): void
    {
        $client = self::createHistoryClient();
        self::loginAsAdmin($client);
        $component = self::iriOf(self::createRoutedPageWithComponent('/gone', new DummyHtmlContent())['component']);
        self::clearHistory();
        static::rebootKernel();
        self::requestJsonLd($client, 'PATCH', $component, ['html' => '<p>Changed</p>']);
        $id = self::entriesFor($client, $component)[0]['id'];
        self::requestJsonLd($client, 'DELETE', $component);

        foreach ([self::previewRestore($client, $id), self::restore($client, $id)] as $response) {
            self::assertSame(409, $response->getStatusCode());
            self::assertSame(['title' => 'An error occurred', 'status' => 409, 'reason' => 'gone', 'detail' => 'The resource of this version no longer exists.', 'current' => null], $response->toArray(false));
        }
    }

    public function test_a_version_of_a_route_that_had_the_same_path_is_a_conflict_and_never_read_into_the_new_route(): void
    {
        $client = self::createHistoryClient();
        self::loginAsAdmin($client);
        $page = self::iriOf(self::createRoutedPageWithComponent('/reused', new DummyHtmlContent())['page']);
        $iri = self::iriOf(self::routeAt('/reused'));
        self::clearHistory();
        static::rebootKernel();
        self::requestJsonLd($client, 'PATCH', $iri, ['liveAt' => null]);
        self::assertResponseIsSuccessful();
        $previous = self::entriesFor($client, $iri)[0]['id'];
        self::requestJsonLd($client, 'DELETE', $iri);
        self::assertResponseIsSuccessful();
        self::requestJsonLd($client, 'POST', '/_/routes', ['path' => '/reused', 'name' => 'reused-again', 'page' => $page]);
        self::assertResponseIsSuccessful();

        foreach ([self::previewRestore($client, $previous), self::restore($client, $previous)] as $response) {
            self::assertSame(409, $response->getStatusCode());
            self::assertSame(['title' => 'An error occurred', 'status' => 409, 'reason' => 'address_reused', 'detail' => 'A different item now has this address, so this version is not one of its own.', 'current' => null], $response->toArray(false));
        }
        self::assertNotContains($previous, array_column(self::entriesFor($client, $iri), 'id'), 'The new route lists no change of the old one.');
    }

    public function test_a_write_that_loses_a_race_with_the_restore_is_a_conflict_with_the_current_state(): void
    {
        $client = self::createHistoryClient();
        self::loginAsAdmin($client);
        $component = self::iriOf(self::createRoutedPageWithComponent('/race', new DummyHtmlContent())['component']);
        self::clearHistory();
        static::rebootKernel();
        self::requestJsonLd($client, 'PATCH', $component, ['html' => '<p>First</p>']);
        $id = self::entriesFor($client, $component)[0]['id'];
        self::loginWithRoles($client, ['ROLE_ADMIN'], 'someone_else', 'else@example.com');
        self::requestJsonLd($client, 'PATCH', $component, ['html' => '<p>Changed</p>']);
        self::setVersionBeforeTheNextWrite(self::findByIri($component), 99);

        $response = self::restore($client, $id);

        self::assertSame(409, $response->getStatusCode(), $response->getContent(false));
        self::assertSame(['changed', 'The content changed while this version was being restored. Compare it with the current state.', ['html' => '<p>Changed</p>']], [$response->toArray(false)['reason'] ?? null, $response->toArray(false)['detail'], $response->toArray(false)['current']]);
        self::assertSame('no-store, private', $response->getHeaders(false)['cache-control'][0]);
        self::assertSame('<p>Changed</p>', self::findByIri($component)->html);
        self::assertCount(2, self::entriesFor($client, $component));
    }

    public function test_a_delete_has_no_version_to_restore(): void
    {
        $client = self::createHistoryClient();
        self::loginAsAdmin($client);
        $site = self::createRoutedPageWithComponent('/no-restore');
        self::clearHistory();
        static::rebootKernel();
        self::requestJsonLd($client, 'DELETE', self::iriOf($site['component']));
        $id = self::historyEntries($client)[0]['id'];

        foreach ([self::previewRestore($client, $id), self::restore($client, $id)] as $response) {
            self::assertSame([422, 'A delete has no version to restore.'], [$response->getStatusCode(), $response->toArray(false)['detail']]);
        }
        self::assertSame(415, $client->request('POST', '/_/change_history_entries/' . $id . '/restore', ['body' => 'x', 'headers' => ['content-type' => 'text/plain']])->getStatusCode());
        self::assertSame(404, self::restore($client, '00000000-0000-4000-8000-000000000000')->getStatusCode());
        self::assertSame(404, $client->request('POST', '/_/change_history_entries/' . $id . '/undo', ['json' => []])->getStatusCode());
    }

    public function test_the_purge_removes_old_entries_and_the_oldest_over_the_limit_but_keeps_the_latest_publish(): void
    {
        self::createHistoryClient(['change_history' => ['max_age_days' => 30, 'max_entries' => 100]]);
        $writer = static::getContainer()->get('cwa_api.change_history.writer');
        [$connection, $table, $columns] = static::getContainer()->get('cwa_api.repository.change_history_entry')->table();
        $author = ['userId' => null, 'username' => 'console', 'agentId' => null, 'agentName' => null];
        $change = static fn (string $iri, string $kind): array => ['resourceIri' => $iri, 'resourceClass' => DummyHtmlContent::class, 'kind' => $kind, 'label' => null, 'before' => [], 'after' => []];
        $writer->write([$change('/published', 'publish'), $change('/published', 'publish'), $change('/old', 'update')], $author, false);
        $connection->executeStatement(\sprintf('UPDATE %s SET %s = ?', $table, $columns['modifiedAt']), [new \DateTimeImmutable('-31 days')], ['datetime_immutable']);
        $writer->write(array_map(static fn (int $i): array => $change('/recent/' . $i, 'update'), range(1, 102)), $author, false);

        $tester = self::runConsoleCommand(PurgeChangeHistoryCommand::NAME);

        self::assertSame('Deleted 2 expired entries and 3 over the limit.', trim($tester->getDisplay()));
        $left = $connection->fetchFirstColumn(\sprintf('SELECT %s FROM %s', $columns['resourceIri'], $table));
        self::assertCount(100, $left);
        self::assertContains('/published', $left);
        self::assertNotContains('/old', $left);
        self::assertNotContains('/recent/1', $left);
        self::assertNotContains('/recent/2', $left);
        self::assertNotContains('/recent/3', $left);
        self::assertContains('/recent/4', $left);
    }
}
