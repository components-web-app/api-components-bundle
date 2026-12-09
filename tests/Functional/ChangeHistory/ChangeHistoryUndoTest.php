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

use Silverback\ApiComponentsBundle\Command\PurgeChangeHistoryCommand;
use Silverback\ApiComponentsBundle\Tests\Functional\Concurrency\ConcurrencyTrait;
use Silverback\ApiComponentsBundle\Tests\Functional\FunctionalTestCase;
use Silverback\ApiComponentsBundle\Tests\Functional\TestBundle\Entity\DummyHtmlContent;
use Silverback\ApiComponentsBundle\Tests\Functional\TestBundle\Entity\DummyPublishableComponent;
use Silverback\ApiComponentsBundle\Tests\Functional\Trait\ApiRequestTrait;
use Silverback\ApiComponentsBundle\Tests\Functional\Trait\AuthenticationTrait;
use Silverback\ApiComponentsBundle\Tests\Functional\Trait\ConsoleTrait;
use Silverback\ApiComponentsBundle\Tests\Functional\Trait\PublishableTrait;
use Silverback\ApiComponentsBundle\Tests\Functional\Trait\ResourceTrait;
use Silverback\ApiComponentsBundle\Tests\Functional\Trait\SiteTrait;

final class ChangeHistoryUndoTest extends FunctionalTestCase
{
    use ApiRequestTrait;
    use AuthenticationTrait;
    use ChangeHistoryTrait;
    use ConcurrencyTrait;
    use ConsoleTrait;
    use PublishableTrait;
    use ResourceTrait;
    use SiteTrait;

    public function test_undoing_a_change_without_drafts_applies_it_and_is_recorded_as_a_new_change(): void
    {
        $client = self::createHistoryClient();
        self::loginAsAdmin($client);
        $component = self::iriOf(self::createRoutedPageWithComponent('/undo', new DummyHtmlContent())['component']);
        self::clearHistory();
        static::rebootKernel();
        self::requestJsonLd($client, 'PATCH', $component, ['html' => '<p>Changed</p>']);

        $response = self::undo($client, self::entriesFor($client, $component)[0]['id']);

        self::assertSame(200, $response->getStatusCode(), $response->getContent(false));
        self::assertNull(self::findByIri($component)->html);
        self::assertSame([[['html' => '<p>Changed</p>'], ['html' => null]], [['html' => null], ['html' => '<p>Changed</p>']]], array_map(static fn (array $entry): array => [$entry['before'], $entry['after']], self::entriesFor($client, $component)));
        self::assertSame('no-store, private', $response->getHeaders()['cache-control'][0]);
    }

    public function test_undoing_a_change_to_a_publishable_component_makes_a_draft_and_never_publishes_it(): void
    {
        $client = self::createHistoryClient();
        self::loginAsAdmin($client);
        $published = self::iriOf(self::createPublishable(new \DateTime('-1 day')));
        self::clearHistory();
        static::rebootKernel();
        self::requestJsonLd($client, 'PATCH', $published, ['reference' => 'second']);
        $draft = json_decode((string) $client->getResponse()?->getContent(), true)['@id'];
        self::requestJsonLd($client, 'PATCH', $draft, ['publishedAt' => 'now']);
        [$publish] = self::entriesFor($client, $published);
        self::assertSame('publish', $publish['kind']);

        self::assertSame(200, self::undo($client, $publish['id'])->getStatusCode());

        $live = self::getEntityManager()->find(DummyPublishableComponent::class, self::findByIri($published)->getId());
        self::assertSame(['second', 'is_published'], [$live->reference, $live->getDraftResource()?->reference]);
        self::assertNull($live->getDraftResource()->getPublishedAt());
        $conflict = self::undo($client, $publish['id']);
        self::assertSame(409, $conflict->getStatusCode());
        self::assertSame('This component already has a draft. Publish or discard it before undoing this change.', $conflict->toArray(false)['detail']);
    }

    public function test_an_undo_is_refused_with_the_current_state_when_the_content_has_changed_since(): void
    {
        $client = self::createHistoryClient();
        self::loginAsAdmin($client);
        $component = self::iriOf(self::createRoutedPageWithComponent('/conflict', new DummyHtmlContent())['component']);
        self::clearHistory();
        static::rebootKernel();
        self::requestJsonLd($client, 'PATCH', $component, ['html' => '<p>First</p>']);
        $first = self::entriesFor($client, $component)[0]['id'];
        self::loginWithRoles($client, ['ROLE_ADMIN'], 'someone_else', 'else@example.com');
        self::requestJsonLd($client, 'PATCH', $component, ['html' => '<p>Second</p>']);

        $response = self::undo($client, $first);

        self::assertSame(409, $response->getStatusCode());
        self::assertSame(['title' => 'An error occurred', 'status' => 409, 'detail' => 'The content has changed since this change, so it cannot be undone. Compare it with the current state.', 'current' => ['html' => '<p>Second</p>']], $response->toArray(false));
        self::assertSame('<p>Second</p>', self::findByIri($component)->html);
    }

    public function test_a_write_between_the_comparison_and_the_undo_is_a_conflict_with_the_current_state(): void
    {
        $client = self::createHistoryClient();
        self::loginAsAdmin($client);
        $component = self::iriOf(self::createRoutedPageWithComponent('/race', new DummyHtmlContent())['component']);
        self::clearHistory();
        static::rebootKernel();
        self::requestJsonLd($client, 'PATCH', $component, ['html' => '<p>Changed</p>']);
        $id = self::entriesFor($client, $component)[0]['id'];
        self::setVersionBeforeTheNextWrite(self::findByIri($component), 99);

        $response = self::undo($client, $id);

        self::assertSame(409, $response->getStatusCode(), $response->getContent(false));
        self::assertSame(['The content has changed since this change, so it cannot be undone. Compare it with the current state.', ['html' => '<p>Changed</p>']], [$response->toArray(false)['detail'], $response->toArray(false)['current']]);
        self::assertSame('no-store, private', $response->getHeaders(false)['cache-control'][0]);
        self::assertSame('<p>Changed</p>', self::findByIri($component)->html);
        self::assertCount(1, self::entriesFor($client, $component));
    }

    public function test_creations_and_deletes_have_no_undo(): void
    {
        $client = self::createHistoryClient();
        self::loginAsAdmin($client);
        $site = self::createRoutedPageWithComponent('/no-undo');
        self::clearHistory();
        static::rebootKernel();
        self::requestJsonLd($client, 'DELETE', self::iriOf($site['component']));

        $response = self::undo($client, self::historyEntries($client)[0]['id']);

        self::assertSame([422, 'A delete cannot be undone.'], [$response->getStatusCode(), $response->toArray(false)['detail']]);
        self::assertSame(415, $client->request('POST', '/_/change_history_entries/' . self::historyEntries($client)[0]['id'] . '/undo', ['body' => 'x', 'headers' => ['content-type' => 'text/plain']])->getStatusCode());
        self::assertSame(404, self::undo($client, '00000000-0000-4000-8000-000000000000')->getStatusCode());
    }

    public function test_the_purge_removes_old_entries_and_the_oldest_over_the_limit_but_keeps_the_latest_publish(): void
    {
        self::createHistoryClient(['change_history' => ['max_age_days' => 30, 'max_entries' => 100]]);
        $writer = static::getContainer()->get('silverback.api_components.change_history.writer');
        [$connection, $table, $columns] = $writer->table();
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
