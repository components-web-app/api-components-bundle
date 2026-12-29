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

use Cwa\ApiBundle\EventListener\Console\FixtureLoadListener;
use Cwa\ApiBundle\Helper\Privacy\UserErasure;
use Cwa\ApiBundle\Tests\Functional\FunctionalTestCase;
use Cwa\ApiBundle\Tests\Functional\TestBundle\Entity\DummyHtmlContent;
use Cwa\ApiBundle\Tests\Functional\TestBundle\Entity\DummyNavigationLink;
use Cwa\ApiBundle\Tests\Functional\TestBundle\Entity\User;
use Cwa\ApiBundle\Tests\Functional\Trait\ApiRequestTrait;
use Cwa\ApiBundle\Tests\Functional\Trait\AuthenticationTrait;
use Cwa\ApiBundle\Tests\Functional\Trait\MercureTrait;
use Cwa\ApiBundle\Tests\Functional\Trait\PublishableTrait;
use Cwa\ApiBundle\Tests\Functional\Trait\ResourceTrait;
use Cwa\ApiBundle\Tests\Functional\Trait\SiteTrait;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Event\ConsoleCommandEvent;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\NullOutput;

final class ChangeHistoryRecordingTest extends FunctionalTestCase
{
    use ApiRequestTrait;
    use AuthenticationTrait;
    use ChangeHistoryTrait;
    use MercureTrait;
    use PublishableTrait;
    use ResourceTrait;
    use SiteTrait;

    public function test_nothing_is_recorded_or_routed_when_the_history_is_off(): void
    {
        $client = self::createHistoryClient(['change_history' => ['enabled' => false]]);
        self::loginAsAdmin($client);

        self::assertSame(404, $client->request('GET', '/_/change_history_entries')->getStatusCode());
        self::assertFalse(self::getEntityManager()->getMetadataFactory()->isTransient(DummyHtmlContent::class));
        self::assertFalse(self::getEntityManager()->getMetadataFactory()->hasMetadataFor(\Cwa\ApiBundle\ChangeHistory\Entity\ChangeHistoryEntry::class));
    }

    public function test_each_kind_of_change_creates_one_entry_with_before_and_after(): void
    {
        $client = self::createHistoryClient();
        $user = self::loginAsAdmin($client);
        $site = self::createRoutedPageWithComponent('/history', new DummyHtmlContent());
        $other = self::otherPage();
        $second = self::newComponentPosition(self::findByIri(self::iriOf($site['group'])), new DummyHtmlContent(), 1);
        self::persistAndFlush($second->component, $second);
        $published = self::createPublishable(new \DateTime('-1 day'));
        [$component, $position, $group] = [self::iriOf($site['component']), self::iriOf($site['position']), self::iriOf($site['group'])];
        $layout = self::iriOf(self::createLayout('history-layout'));
        self::clearHistory();
        static::rebootKernel();

        self::requestJsonLd($client, 'PATCH', $component, ['html' => '<p>New</p>']);
        self::assertResponseIsSuccessful();
        self::requestJsonLd($client, 'PATCH', self::iriOf($published), ['reference' => 'draft']);
        $draft = self::jsonFrom($client)['@id'];
        self::requestJsonLd($client, 'PATCH', $draft, ['publishedAt' => 'now']);
        self::assertResponseIsSuccessful();
        self::requestJsonLd($client, 'PATCH', $group . '/order', ['componentPositions' => [self::iriOf($second), $position]]);
        self::assertResponseIsSuccessful();
        self::requestJsonLd($client, 'POST', $component . '/move', ['from' => ['componentPosition' => $position], 'to' => ['componentGroup' => self::iriOf($other['group'])]]);
        self::assertResponseIsSuccessful();
        self::requestJsonLd($client, 'POST', '/_/pages', ['layout' => $layout, 'reference' => 'new-page', 'title' => 'New page', 'uiComponent' => 'Primary', 'isTemplate' => false, 'route' => ['path' => '/new-page']]);
        self::assertResponseStatusCodeSame(201);
        $page = self::jsonFrom($client)['@id'];
        self::requestJsonLd($client, 'DELETE', self::iriOf($other['component']));
        self::assertResponseStatusCodeSame(204);

        $entries = self::historyEntries($client);
        $byKind = [];
        foreach ($entries as $entry) {
            $byKind[$entry['kind']][] = $entry;
        }
        self::assertSame(['delete', 'create', 'move', 'reorder', 'publish', 'update', 'update'], array_column($entries, 'kind'), json_encode($entries));
        self::assertSame([$component, ['html' => null], ['html' => '<p>New</p>']], [$byKind['update'][1]['resource'], $byKind['update'][1]['before'], $byKind['update'][1]['after']]);
        self::assertSame([self::iriOf($published), ['reference' => 'is_published'], ['reference' => 'draft']], [$byKind['update'][0]['resource'], $byKind['update'][0]['before'], $byKind['update'][0]['after']]);
        self::assertSame([self::iriOf($published), ['reference' => 'is_published'], ['reference' => 'draft']], [$byKind['publish'][0]['resource'], $byKind['publish'][0]['before'], $byKind['publish'][0]['after']]);
        self::assertSame([$group, ['componentPositions' => [$position, self::iriOf($second)]], ['componentPositions' => [self::iriOf($second), $position]]], [$byKind['reorder'][0]['resource'], $byKind['reorder'][0]['before'], $byKind['reorder'][0]['after']]);
        self::assertSame([$position, ['componentGroup' => $group], ['componentGroup' => self::iriOf($other['group'])]], [$byKind['move'][0]['resource'], $byKind['move'][0]['before'], $byKind['move'][0]['after']]);
        self::assertSame([$page, 'New page', null, true], [$byKind['create'][0]['resource'], $byKind['create'][0]['label'], $byKind['create'][0]['before'], $byKind['create'][0]['canRestore']]);
        self::assertSame('/new-page', self::findByIri($page)->getRoute()->getPath());
        self::assertSame([self::iriOf($other['component']), null, null, false], [$byKind['delete'][0]['resource'], $byKind['delete'][0]['before'], $byKind['delete'][0]['after'], $byKind['delete'][0]['canRestore']]);
        foreach ($entries as $entry) {
            self::assertSame([['@id' => self::iriOf($user), 'username' => $user->getUsername()], null], [$entry['user'], $entry['agent']]);
        }
    }

    public function test_making_a_route_live_scheduling_it_hiding_it_and_reaching_a_page_without_a_route_are_recorded(): void
    {
        $client = self::createHistoryClient();
        self::loginAsAdmin($client);
        $site = self::createRoutedPageWithComponent('/schedule');
        [$route, $page] = [self::iriOf($site['route']), self::iriOf($site['page'])];
        self::setRouteLiveAt('/schedule', null);
        self::clearHistory();
        static::rebootKernel();
        [$past, $future] = [gmdate(\DATE_ATOM, time() - 3600), gmdate(\DATE_ATOM, time() + 86400)];

        foreach ([$past, $future, null] as $liveAt) {
            self::requestJsonLd($client, 'PATCH', $route, ['liveAt' => $liveAt]);
            self::assertResponseIsSuccessful();
        }
        self::requestJsonLd($client, 'PATCH', $page, ['isReachableWithoutRoute' => true]);
        self::assertResponseIsSuccessful();

        self::assertSame([
            [$page, 'update', ['isReachableWithoutRoute' => false], ['isReachableWithoutRoute' => true], true],
            [$route, 'update', ['liveAt' => $future], ['liveAt' => null], true],
            [$route, 'schedule', ['liveAt' => $past], ['liveAt' => $future], true],
            [$route, 'publish', ['liveAt' => null], ['liveAt' => $past], true],
        ], array_map(static fn (array $entry): array => [$entry['resource'], $entry['kind'], $entry['before'], $entry['after'], $entry['canRestore']], self::historyEntries($client)));
    }

    public function test_a_links_route_is_recorded_as_its_iri_beside_its_raw_path(): void
    {
        $client = self::createHistoryClient();
        self::loginAsAdmin($client);
        $route = self::iriOf(self::createRouteWithPage('/about'));
        $link = new DummyNavigationLink();
        self::persistAndFlush($link);
        $linkIri = self::iriOf($link);
        self::clearHistory();

        self::requestJsonLd($client, 'PATCH', $linkIri, ['route' => $route, 'rawPath' => '#top']);
        self::assertResponseIsSuccessful();

        self::assertSame([[$linkIri, 'update', ['rawPath' => null, 'route' => null], ['rawPath' => '#top', 'route' => $route]]], array_map(static fn (array $entry): array => [$entry['resource'], $entry['kind'], $entry['before'], $entry['after']], self::historyEntries($client)));
    }

    public function test_only_the_deletes_asked_for_are_recorded(): void
    {
        $client = self::createHistoryClient();
        self::loginAsAdmin($client);
        $site = self::createRoutedPageWithComponent('/cascade');
        self::clearHistory();
        static::rebootKernel();

        self::requestJsonLd($client, 'DELETE', self::iriOf($site['group']));
        self::assertResponseStatusCodeSame(204);

        self::assertSame([[self::iriOf($site['group']), 'delete', null]], array_map(static fn (array $entry): array => [$entry['resource'], $entry['kind'], $entry['label']], self::historyEntries($client)));
    }

    public function test_an_orphan_deleted_from_the_report_is_recorded_as_a_delete(): void
    {
        $client = self::createHistoryClient();
        self::loginAsAdmin($client);
        $orphan = new DummyHtmlContent();
        self::persistAndFlush($orphan);
        $iri = self::iriOf($orphan);
        self::clearHistory();
        static::rebootKernel();

        self::requestJsonLd($client, 'POST', '/_/content_health/delete', ['iris' => [$iri]]);
        self::assertResponseStatusCodeSame(200);

        self::assertSame([[$iri, 'delete']], array_map(static fn (array $entry): array => [$entry['resource'], $entry['kind']], self::historyEntries($client)));
    }

    public function test_edits_by_the_same_person_within_fifteen_minutes_merge_into_one_entry(): void
    {
        $client = self::createHistoryClient();
        $admin = self::loginAsAdmin($client);
        $component = self::iriOf(self::createRoutedPageWithComponent('/merge', new DummyHtmlContent())['component']);
        self::clearHistory();
        static::rebootKernel();

        self::requestJsonLd($client, 'PATCH', $component, ['html' => '<p>One</p>']);
        self::requestJsonLd($client, 'PATCH', $component, ['html' => '<p>Two</p>', 'uiComponent' => 'Wide']);
        $entries = self::entriesFor($client, $component);
        self::assertSame([[['html' => null, 'uiComponent' => null], ['html' => '<p>Two</p>', 'uiComponent' => 'Wide'], 2]], array_map(static fn (array $entry): array => [$entry['before'], $entry['after'], $entry['changeCount']], $entries));

        self::ageEntries(16);
        self::requestJsonLd($client, 'PATCH', $component, ['html' => '<p>Three</p>']);
        self::loginWithRoles($client, ['ROLE_ADMIN'], 'other_admin', 'other@example.com');
        self::requestJsonLd($client, 'PATCH', $component, ['html' => '<p>Four</p>']);

        $entries = self::entriesFor($client, $component);
        self::assertSame([
            ['other_admin', ['html' => '<p>Three</p>'], ['html' => '<p>Four</p>']],
            [$admin->getUsername(), ['html' => '<p>Two</p>'], ['html' => '<p>Three</p>']],
            [$admin->getUsername(), ['html' => null, 'uiComponent' => null], ['html' => '<p>Two</p>', 'uiComponent' => 'Wide']],
        ], array_map(static fn (array $entry): array => [$entry['user']['username'], $entry['before'], $entry['after']], $entries));
    }

    public function test_a_new_draft_after_its_draft_was_deleted_starts_its_own_entry(): void
    {
        $client = self::createHistoryClient();
        self::loginAsAdmin($client);
        $published = self::iriOf(self::createPublishable(new \DateTime('-1 day')));
        self::clearHistory();
        static::rebootKernel();

        self::requestJsonLd($client, 'PATCH', $published, ['reference' => 'one']);
        $draft = self::jsonFrom($client)['@id'];
        self::requestJsonLd($client, 'PATCH', $draft, ['reference' => 'two']);
        self::requestJsonLd($client, 'DELETE', $draft);
        self::assertResponseStatusCodeSame(204);
        self::requestJsonLd($client, 'PATCH', $published, ['reference' => 'three']);
        self::assertNotSame($draft, self::jsonFrom($client)['@id']);

        self::assertSame([
            [['reference' => 'is_published'], ['reference' => 'three'], 1],
            [['reference' => 'is_published'], ['reference' => 'two'], 2],
        ], array_map(static fn (array $entry): array => [$entry['before'], $entry['after'], $entry['changeCount']], self::entriesFor($client, $published)));
    }

    public function test_an_entry_stays_when_its_user_is_deleted_and_names_them_by_the_audit_log_pseudonym(): void
    {
        $client = self::createHistoryClient();
        $editor = self::loginWithRoles($client, ['ROLE_ADMIN'], 'editor', 'editor@example.com');
        $component = self::iriOf(self::createRoutedPageWithComponent('/kept', new DummyHtmlContent())['component']);
        self::clearHistory();
        static::rebootKernel();
        self::requestJsonLd($client, 'PATCH', $component, ['html' => '<p>Kept</p>']);

        $entityManager = self::getEntityManager();
        $entityManager->remove($entityManager->find(User::class, $editor->getId()));
        $entityManager->flush();
        $pseudonym = static::getContainer()->get(UserErasure::class)->pseudonym((string) $editor->getId());
        self::loginAsAdmin($client);

        self::assertSame([['@id' => null, 'username' => $pseudonym]], array_column(self::entriesFor($client, $component), 'user'));
        self::assertStringStartsWith(UserErasure::PSEUDONYM_PREFIX, $pseudonym);
    }

    public function test_changes_from_the_console_are_recorded_and_fixture_loads_are_not(): void
    {
        $client = self::createHistoryClient();
        $component = self::createRoutedPageWithComponent('/console', new DummyHtmlContent())['component'];
        $iri = self::iriOf($component);
        self::clearHistory();
        $entityManager = self::getEntityManager();
        $managed = $entityManager->find(DummyHtmlContent::class, $component->getId());
        $managed->html = '<p>Console</p>';
        $entityManager->flush();

        $fixtureLoad = static::getContainer()->get(FixtureLoadListener::class);
        $fixtureLoad->onConsoleCommand(new ConsoleCommandEvent(new Command(FixtureLoadListener::COMMAND_NAME), new ArrayInput([]), new NullOutput()));
        $managed->html = '<p>Fixture</p>';
        $entityManager->flush();
        $fixtureLoad->reset();

        self::loginAsAdmin($client);
        self::assertSame([[null, ['html' => null], ['html' => '<p>Console</p>']]], array_map(static fn (array $entry): array => [$entry['user'], $entry['before'], $entry['after']], self::entriesFor($client, $iri)));
    }

    public function test_only_those_who_can_edit_drafts_read_the_history_and_it_is_never_stored_or_published(): void
    {
        $client = self::createHistoryClient(['publishable' => ['permission' => "is_granted('ROLE_PUBLISHER')", 'draft_permission' => "is_granted('ROLE_PUBLISHER')"]]);
        $component = self::iriOf(self::createRoutedPageWithComponent('/private', new DummyHtmlContent())['component']);
        self::clearHistory();
        static::rebootKernel();

        self::assertSame(401, $client->request('GET', '/_/change_history_entries')->getStatusCode());
        self::loginWithRoles($client, ['ROLE_CMS_ADMIN']);
        self::assertSame(403, $client->request('GET', '/_/change_history_entries')->getStatusCode());
        self::loginWithRoles($client, ['ROLE_CMS_ADMIN', 'ROLE_PUBLISHER'], 'publisher', 'publisher@example.com');
        self::requestJsonLd($client, 'PATCH', $component, ['html' => '<p>Private</p>']);
        $response = $client->request('GET', '/_/change_history_entries');

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('no-store, private', $response->getHeaders()['cache-control'][0]);
        self::assertCount(1, $response->toArray()['entries']);
        foreach (self::mercureUpdatesInLastRequest() as $update) {
            self::assertStringNotContainsString('change_history', $update->getData());
        }
    }

    /**
     * @return array{group: \Cwa\ApiBundle\Entity\Core\ComponentGroup, component: \Cwa\ApiBundle\Tests\Functional\TestBundle\Entity\DummyComponent}
     */
    private static function otherPage(): array
    {
        $page = self::newPage('other-page');
        $page->uiComponent = 'TestComponent';
        $page->layout = self::findByIri(self::iriOf(self::createLayout('other-layout')));
        $group = self::newComponentGroup('other-group');
        $page->addComponentGroup($group);
        $component = new \Cwa\ApiBundle\Tests\Functional\TestBundle\Entity\DummyComponent();
        $position = self::newComponentPosition($group, $component, 0);
        self::persistAndFlush($page, $group, $component, $position, self::newRoute('/other')->setPage($page));

        return ['group' => $group, 'component' => $component];
    }

    private static function ageEntries(int $minutes): void
    {
        [$connection, $table, $columns] = static::getContainer()->get('cwa_api.repository.change_history_entry')->table();
        foreach ($connection->fetchAllAssociative(\sprintf('SELECT %s, %s FROM %s', $columns['id'], $columns['modifiedAt'], $table)) as $row) {
            $connection->update($table, [$columns['modifiedAt'] => new \DateTimeImmutable($row[$columns['modifiedAt']])->modify(\sprintf('-%d minutes', $minutes))], [$columns['id'] => $row[$columns['id']]], [$columns['modifiedAt'] => 'datetime_immutable']);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private static function jsonFrom(\ApiPlatform\Test\Client $client): array
    {
        return json_decode((string) $client->getResponse()?->getContent(), true);
    }
}
