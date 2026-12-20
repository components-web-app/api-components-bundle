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

use ApiPlatform\Test\Client;
use Cwa\ApiBundle\Entity\Component\Collection;
use Cwa\ApiBundle\Entity\Core\ComponentGroup;
use Cwa\ApiBundle\Entity\Core\Page;
use Cwa\ApiBundle\Entity\Core\Route;
use Cwa\ApiBundle\Fixture\CwaFixtureBuilder;
use Cwa\ApiBundle\Tests\Functional\Concurrency\ConcurrencyTrait;
use Cwa\ApiBundle\Tests\Functional\FunctionalTestCase;
use Cwa\ApiBundle\Tests\Functional\Mcp\McpTrait;
use Cwa\ApiBundle\Tests\Functional\Mcp\SignInTrait;
use Cwa\ApiBundle\Tests\Functional\TestBundle\Entity\DummyComponentWithRelations;
use Cwa\ApiBundle\Tests\Functional\TestBundle\Entity\DummyHtmlContent;
use Cwa\ApiBundle\Tests\Functional\TestBundle\Entity\DummyImageComponent;
use Cwa\ApiBundle\Tests\Functional\TestBundle\Entity\DummyNavigationLink;
use Cwa\ApiBundle\Tests\Functional\TestBundle\Entity\DummyPublishableComponent;
use Cwa\ApiBundle\Tests\Functional\TestBundle\Entity\DummyUploadableAndPublishable;
use Cwa\ApiBundle\Tests\Functional\TestBundle\Entity\User;
use Cwa\ApiBundle\Tests\Functional\Trait\ApiRequestTrait;
use Cwa\ApiBundle\Tests\Functional\Trait\AuthenticationTrait;
use Cwa\ApiBundle\Tests\Functional\Trait\CwaFixtureTrait;
use Cwa\ApiBundle\Tests\Functional\Trait\ResourceTrait;
use Cwa\ApiBundle\Tests\Functional\Trait\SiteTrait;
use Cwa\ApiBundle\Tests\Functional\Trait\UploadsTrait;

final class ChangeHistoryToolsTest extends FunctionalTestCase
{
    use ApiRequestTrait;
    use AuthenticationTrait;
    use ChangeHistoryTrait;
    use ConcurrencyTrait;
    use CwaFixtureTrait;
    use McpTrait;
    use ResourceTrait;
    use SignInTrait;
    use SiteTrait;
    use UploadsTrait;

    public function test_a_change_by_an_assistant_names_the_user_and_the_assistant_even_after_it_is_disconnected(): void
    {
        $client = self::createToolsClient();
        $components = self::buildPages();
        $user = self::signIn($client);
        self::connectAssistant($client);

        self::callToolSuccessfully($client, 'update_component', ['iri' => $components['hidden'], 'fields' => ['html' => '<p>By the assistant</p>']]);
        $connection = self::withoutAssistant($client, static fn (): array => $client->request('GET', '/_/assistant_connections')->toArray()['connections'][0]);
        $listed = self::callToolSuccessfully($client, 'list_changes', ['resource' => $components['hidden']]);
        $rest = self::withoutAssistant($client, static fn (): array => $client->request('GET', '/_/change_history_entries?resource=' . rawurlencode($components['hidden']))->toArray());

        $withoutPeople = static fn (array $entry): array => array_diff_key($entry, ['user' => true, 'agent' => true]);
        self::assertSame(array_map($withoutPeople, $rest['entries']), array_map($withoutPeople, $listed['entries']));
        self::assertSame([['@id' => self::iriOf($user), 'username' => 'new_user'], 'Claude'], [$rest['entries'][0]['user'], $rest['entries'][0]['agent']['name']]);
        self::assertSame([['self' => true], ['self' => true, 'name' => 'Claude']], [$listed['entries'][0]['user'], $listed['entries'][0]['agent']]);
        self::withoutAssistant($client, static fn (): int => $client->request('DELETE', $connection['@id'])->getStatusCode());
        self::assertSame('Claude', self::withoutAssistant($client, static fn (): array => self::entriesFor($client, $components['hidden']))[0]['agent']['name']);
    }

    public function test_a_tool_names_no_one_and_says_only_whether_a_change_was_the_callers_own(): void
    {
        $client = self::createToolsClient();
        $components = self::buildPages();
        self::clearHistory();
        self::signIn($client, ['ROLE_CMS_ADMIN'], 'other@example.com');
        self::requestJsonLd($client, 'PATCH', $components['hidden'], ['html' => '<p>By another admin</p>']);
        self::signIn($client);
        self::connectAssistant($client);
        self::callToolSuccessfully($client, 'update_component', ['iri' => $components['hidden'], 'fields' => ['html' => '<p>By the first assistant</p>']]);
        self::connectAssistant($client);
        self::callToolSuccessfully($client, 'update_component', ['iri' => $components['hidden'], 'fields' => ['html' => '<p>By the second assistant</p>']]);

        $listed = self::callToolSuccessfully($client, 'list_changes', ['resource' => $components['hidden']]);

        self::assertSame([
            [['self' => true], ['self' => true, 'name' => 'Claude']],
            [['self' => true], ['self' => false, 'name' => null]],
            [['self' => false], null],
        ], array_map(static fn (array $entry): array => [$entry['user'], $entry['agent']], $listed['entries']));
        self::assertStringNotContainsString('other@example.com', json_encode($listed));
        self::assertSame('other@example.com', self::withoutAssistant($client, static fn (): array => self::entriesFor($client, $components['hidden']))[2]['user']['username']);
    }

    public function test_an_assistant_without_the_live_permission_cannot_restore_a_live_version_and_can_restore_a_hidden_one(): void
    {
        $client = self::createToolsClient();
        $components = self::buildPages();
        $live = self::versionBefore($components['live']);
        $hidden = self::versionBefore($components['hidden']);
        self::signIn($client);
        self::requestJsonLd($client, 'PATCH', $components['live'], ['html' => '<p>Live edit</p>']);
        self::requestJsonLd($client, 'PATCH', $components['hidden'], ['html' => '<p>Hidden edit</p>']);
        self::connectAssistant($client);

        self::assertToolRefuses('This needs the permission to make live changes', $client, 'restore_version', ['id' => $live]);
        self::assertSame('<p>Live edit</p>', self::findByIri($components['live'])->html);
        self::callToolSuccessfully($client, 'restore_version', ['id' => $hidden]);
        self::assertNull(self::findByIri($components['hidden'])->html);
        $entry = self::withoutAssistant($client, static fn (): array => self::entriesFor($client, $components['hidden'])[0]);
        self::assertSame(['restore', $hidden], [$entry['kind'], $entry['restoredFrom']['id']]);
        self::assertToolRefuses('There is no such change.', $client, 'restore_version', ['id' => 'not-an-id']);
    }

    public function test_a_write_that_loses_a_race_with_an_assistants_restore_is_refused_with_the_current_state(): void
    {
        $client = self::createToolsClient();
        $components = self::buildPages();
        $id = self::versionBefore($components['hidden']);
        self::signIn($client);
        self::requestJsonLd($client, 'PATCH', $components['hidden'], ['html' => '<p>Hidden edit</p>']);
        self::connectAssistant($client);
        self::setVersionBeforeTheNextWrite(self::findByIri($components['hidden']), 99);

        self::assertToolRefuses('The content changed while this version was being restored', $client, 'restore_version', ['id' => $id]);
        self::assertSame('<p>Hidden edit</p>', self::findByIri($components['hidden'])->html);
    }

    public function test_an_assistant_without_live_changes_restores_a_component_field_called_route_in_a_hidden_page(): void
    {
        $client = self::createToolsClient();
        self::buildSite(static function (CwaFixtureBuilder $cwa): void {
            $cwa->layout('main', 'Main');
            $cwa->page('live', 'Primary', 'main', route: '/live')->title('Live');
            $link = new DummyNavigationLink();
            $cwa->component($link)->linkRoute('route', routeName: 'live');
            $cwa->page('hidden', 'Primary', 'main', route: '/hidden')->title('Hidden')->liveAt(null)->group('primary', static fn ($group) => $group->add($link));
        });
        $link = self::iriOf(self::getEntityManager()->getRepository(DummyNavigationLink::class)->findAll()[0]);
        $liveRoute = self::iriOf(self::getEntityManager()->getRepository(Route::class)->findOneBy(['path' => '/live']));
        self::clearHistory();
        $id = self::versionBefore($link);
        self::signIn($client);
        self::requestJsonLd($client, 'PATCH', $link, ['route' => null]);
        self::connectAssistant($client);

        $result = self::callToolSuccessfully($client, 'restore_version', ['id' => $id]);

        self::assertSame($liveRoute, self::iriOf(self::findByIri($link)->route));
        self::assertSame([['self' => true], true], [$result['entry']['user'], $result['entry']['agent']['self']], 'A tool names no user or connection.');
    }

    public function test_the_restore_version_tool_tells_the_assistant_that_earlier_files_are_not_kept(): void
    {
        $client = self::createToolsClient();
        self::buildSite(static function (CwaFixtureBuilder $cwa): void {
            $cwa->layout('main', 'Main');
            $component = new DummyImageComponent();
            $component->caption = 'First';
            $cwa->page('hidden', 'Primary', 'main', route: '/hidden')->title('Hidden')->liveAt(null)->group('primary', static fn ($group) => $group->add($component));
        });
        $component = self::iriOf(self::getEntityManager()->getRepository(DummyImageComponent::class)->findAll()[0]);
        self::clearHistory();
        self::signIn($client);
        $version = self::versionBefore($component);
        self::requestJsonLd($client, 'PATCH', $component, ['caption' => 'Second']);
        self::assertResponseIsSuccessful();
        self::connectAssistant($client);

        $result = self::callToolSuccessfully($client, 'restore_version', ['id' => $version]);

        self::assertSame(['live', ['restorable' => false, 'reason' => 'not_kept', 'fields' => ['file']], 'First'], [$result['result'], $result['files'], $result['resource']['caption']]);
        self::assertSame('First', self::findByIri($component)->caption);
    }

    public function test_a_file_an_assistant_publishes_is_recorded_naming_the_user_and_the_assistant(): void
    {
        $client = self::createToolsClient();
        $published = new DummyUploadableAndPublishable();
        $published->setPublishedAt(new \DateTime('-1 day'));
        $component = self::iriOf(self::createRoutedPageWithComponent('/assistant-file', self::createUploadable($published))['component']);
        $first = self::storedPathOf(self::findByIri($component));
        $user = self::signIn($client);
        self::requestJsonLd($client, 'PATCH', $component, ['file' => self::dataUriOf('image.svg')]);
        self::assertResponseIsSuccessful();
        self::clearHistory();
        self::connectAssistant($client, true);

        self::callToolSuccessfully($client, 'publish_component', ['iri' => $component]);

        $entry = self::withoutAssistant($client, static fn (): array => self::entriesFor($client, $component))[0];
        self::assertSame(['publish', ['file' => $first], ['file' => self::storedPathOf(self::findByIri($component))]], [$entry['kind'], $entry['before'], $entry['after']]);
        self::assertSame([self::iriOf($user), 'Claude'], [$entry['user']['@id'], $entry['agent']['name']]);
    }

    public function test_list_changes_filters_by_the_calling_admin_and_never_by_a_user(): void
    {
        $client = self::createToolsClient();
        $components = self::buildPages();
        self::clearHistory();
        self::signIn($client, ['ROLE_CMS_ADMIN'], 'other@example.com');
        self::requestJsonLd($client, 'PATCH', $components['hidden'], ['html' => '<p>By another admin</p>']);
        $other = self::getEntityManager()->getRepository(User::class)->findOneBy(['username' => 'other@example.com']);
        self::signIn($client);
        self::requestJsonLd($client, 'PATCH', $components['live'], ['html' => '<p>Mine</p>']);
        self::connectAssistant($client);

        self::assertSame([$components['live']], array_column(self::callToolSuccessfully($client, 'list_changes', ['mine' => true])['entries'], 'resource'));
        self::assertCount(2, self::callToolSuccessfully($client, 'list_changes', ['mine' => false])['entries']);
        self::assertCount(2, self::callToolSuccessfully($client, 'list_changes', [])['entries']);
        self::assertToolRefuses('These arguments are not accepted: user.', $client, 'list_changes', ['user' => self::iriOf($other)]);
    }

    public function test_an_assistant_restores_a_live_version_only_with_the_permission_to_make_live_changes(): void
    {
        $client = self::createToolsClient();
        $components = self::buildPages();
        $live = self::versionBefore($components['live']);
        self::signIn($client);
        self::requestJsonLd($client, 'PATCH', $components['live'], ['html' => '<p>Live edit</p>']);

        self::connectAssistant($client);
        self::assertToolRefuses('This needs the permission to make live changes', $client, 'restore_version', ['id' => $live]);
        self::assertSame('<p>Live edit</p>', self::findByIri($components['live'])->html);
        self::connectAssistant($client, true);
        self::callToolSuccessfully($client, 'restore_version', ['id' => $live]);
        self::assertNull(self::findByIri($components['live'])->html);
    }

    public function test_restoring_a_page_from_before_it_was_made_live_is_refused_to_an_assistant_without_live_changes_and_done_by_one_with_them_or_an_admin(): void
    {
        $client = self::createToolsClient();
        self::buildPages();
        $route = self::iriOf(self::routeAt('/hidden'));
        self::clearHistory();
        $madeLive = self::versionBefore($route);
        self::signIn($client);
        self::makeLive($client, $route);

        self::connectAssistant($client);
        self::assertToolRefuses('This needs the permission to make live changes', $client, 'restore_version', ['id' => $madeLive]);
        self::assertNotNull(self::routeAt('/hidden')->getLiveAt());
        self::connectAssistant($client, true);
        self::callToolSuccessfully($client, 'restore_version', ['id' => $madeLive]);
        self::assertNull(self::routeAt('/hidden')->getLiveAt());

        self::withoutAssistant($client, static fn (): string => self::makeLive($client, $route));
        self::assertNotNull(self::routeAt('/hidden')->getLiveAt());
        self::assertSame(200, self::withoutAssistant($client, static fn (): int => self::restore($client, $madeLive)->getStatusCode()));
        self::assertNull(self::routeAt('/hidden')->getLiveAt());
    }

    public function test_restoring_a_route_from_before_its_live_until_ended_it_is_refused_to_an_assistant_without_live_changes_and_done_by_one_with_them(): void
    {
        $client = self::createToolsClient();
        self::buildPages();
        self::setRouteLiveAt('/live', new \DateTimeImmutable('-1 day'));
        $route = self::iriOf(self::routeAt('/live'));
        self::clearHistory();
        $beforeTheEnd = self::versionBefore($route);
        self::signIn($client);
        self::requestJsonLd($client, 'PATCH', $route, ['liveUntil' => gmdate(\DATE_ATOM, time() - 60)]);
        self::assertResponseIsSuccessful();

        self::connectAssistant($client);
        self::assertToolRefuses('This needs the permission to make live changes', $client, 'restore_version', ['id' => $beforeTheEnd]);
        self::assertNotNull(self::routeAt('/live')->getLiveUntil());
        self::connectAssistant($client, true);
        self::callToolSuccessfully($client, 'restore_version', ['id' => $beforeTheEnd]);
        self::assertNull(self::routeAt('/live')->getLiveUntil());
    }

    public function test_an_assistant_without_live_changes_cannot_restore_a_component_into_a_live_page_it_moved_out_of(): void
    {
        $client = self::createToolsClient();
        self::buildPages();
        [$groups, $positions] = self::groupsAndPositions();
        self::clearHistory();
        $version = self::versionBefore($positions['live']);
        self::signIn($client);
        self::requestJsonLd($client, 'PATCH', $positions['live'], ['componentGroup' => $groups['hidden']]);
        self::assertResponseIsSuccessful();
        $move = self::entriesFor($client, $positions['live'])[0];
        self::assertSame(['move', ['componentGroup' => $groups['live']]], [$move['kind'], $move['before']]);

        self::connectAssistant($client);
        self::assertToolRefuses('This needs the permission to make live changes', $client, 'restore_version', ['id' => $version]);
        self::assertSame($groups['hidden'], self::iriOf(self::findByIri($positions['live'])->componentGroup));
        self::connectAssistant($client, true);
        self::callToolSuccessfully($client, 'restore_version', ['id' => $version]);
        self::assertSame($groups['live'], self::iriOf(self::findByIri($positions['live'])->componentGroup));
    }

    public function test_an_assistant_without_live_changes_cannot_restore_a_page_to_a_live_route_it_was_unlinked_from(): void
    {
        $client = self::createToolsClient();
        self::buildPages();
        $page = self::getEntityManager()->getRepository(Page::class)->findOneBy(['reference' => 'live']);
        [$pageIri, $routeIri] = [self::iriOf($page), self::iriOf($page->getRoute())];
        self::clearHistory();
        $version = self::versionBefore($pageIri);
        self::signIn($client);
        self::requestJsonLd($client, 'PATCH', $pageIri, ['route' => null]);
        self::assertResponseIsSuccessful();
        $unlink = self::entriesFor($client, $pageIri)[0];
        self::assertSame(['route' => $routeIri], $unlink['before']);

        self::connectAssistant($client);
        self::assertToolRefuses('This needs the permission to make live changes', $client, 'restore_version', ['id' => $version]);
        self::assertNull(self::findByIri($pageIri)->getRoute());
        self::connectAssistant($client, true);
        self::callToolSuccessfully($client, 'restore_version', ['id' => $version]);
        self::assertSame($routeIri, self::iriOf(self::findByIri($pageIri)->getRoute()));
    }

    public function test_an_assistant_without_live_changes_cannot_restore_a_page_to_reachable_without_a_route(): void
    {
        $client = self::createToolsClient();
        self::buildSite(static function (CwaFixtureBuilder $cwa): void {
            $cwa->layout('main', 'Main');
            $cwa->page('reachable', 'Primary', 'main')->title('Reachable')->withoutRoute()->reachableWithoutRoute();
        });
        $pageIri = self::iriOf(self::getEntityManager()->getRepository(Page::class)->findOneBy(['reference' => 'reachable']));
        self::clearHistory();
        $version = self::versionBefore($pageIri);
        self::signIn($client);
        self::requestJsonLd($client, 'PATCH', $pageIri, ['isReachableWithoutRoute' => false]);
        self::assertResponseIsSuccessful();
        $entry = self::entriesFor($client, $pageIri)[0];

        self::connectAssistant($client);
        self::assertToolRefuses('This needs the permission to make live changes', $client, 'restore_version', ['id' => $version]);
        self::assertFalse(self::findByIri($pageIri)->isReachableWithoutRoute);
        self::connectAssistant($client, true);
        self::callToolSuccessfully($client, 'restore_version', ['id' => $version]);
        self::assertTrue(self::findByIri($pageIri)->isReachableWithoutRoute);
    }

    public function test_an_assistant_without_live_changes_cannot_restore_a_parent_even_between_hidden_pages(): void
    {
        $client = self::createToolsClient();
        self::buildSite(static function (CwaFixtureBuilder $cwa): void {
            $cwa->layout('main', 'Main');
            foreach (['first', 'second', 'child'] as $reference) {
                $cwa->page($reference, 'Primary', 'main')->title(ucfirst($reference))->withoutRoute();
            }
        });
        $repository = self::getEntityManager()->getRepository(Page::class);
        [$first, $second, $child] = array_map(static fn (string $reference): Page => $repository->findOneBy(['reference' => $reference]), ['first', 'second', 'child']);
        $child->setParentPage($first);
        self::getEntityManager()->flush();
        [$firstIri, $secondIri, $childIri] = array_map(self::iriOf(...), [$first, $second, $child]);
        self::clearHistory();
        $version = self::versionBefore($childIri);
        static::rebootKernel();
        self::signIn($client);
        self::requestJsonLd($client, 'PATCH', $childIri, ['parentPage' => $secondIri]);
        self::assertResponseIsSuccessful();
        $entry = self::entriesFor($client, $childIri)[0];
        self::assertSame(['parentPage' => $firstIri], $entry['before']);

        self::connectAssistant($client);
        self::assertToolRefuses('This needs the permission to make live changes', $client, 'restore_version', ['id' => $version]);
        self::assertSame($secondIri, self::iriOf(self::findByIri($childIri)->getParentPage()));
        self::connectAssistant($client, true);
        self::callToolSuccessfully($client, 'restore_version', ['id' => $version]);
        self::assertSame($firstIri, self::iriOf(self::findByIri($childIri)->getParentPage()));
    }

    public function test_an_assistant_cannot_restore_a_version_of_a_field_its_tools_cannot_write(): void
    {
        $client = self::createToolsClient();
        [$holder, $main] = [new DummyComponentWithRelations(), new DummyComponentWithRelations()];
        self::persistAndFlush($holder, $main);
        [$holderIri, $mainIri] = [self::iriOf($holder), self::iriOf($main)];
        self::clearHistory();
        $version = self::versionBefore($holderIri);
        static::rebootKernel();
        self::signIn($client);
        self::requestJsonLd($client, 'PATCH', $holderIri, ['main' => $mainIri]);
        self::assertResponseIsSuccessful();
        $entry = self::entriesFor($client, $holderIri)[0];
        self::assertSame(['main' => null], $entry['before']);

        self::connectAssistant($client, true);
        self::assertToolRefuses('An assistant cannot write main, so it cannot restore this version.', $client, 'restore_version', ['id' => $version]);
        self::assertSame($mainIri, self::iriOf(self::findByIri($holderIri)->main));
    }

    public function test_the_tools_refuse_when_the_history_is_off(): void
    {
        $client = self::createSignInClient(bundleConfig: ['change_history' => ['enabled' => false]]);
        self::signIn($client);
        self::connectAssistant($client);

        self::assertToolRefuses('The change history is not turned on for this site.', $client, 'list_changes', []);
        self::assertToolRefuses('The change history is not turned on for this site.', $client, 'restore_version', ['id' => '00000000-0000-4000-8000-000000000000']);
    }

    public function test_with_sign_in_off_a_tool_call_is_held_to_the_assistant_rules(): void
    {
        $client = self::createMcpClient();
        static::rebootKernel();
        $components = self::buildPages();
        [$groups, $positions] = self::groupsAndPositions();
        $publishable = new DummyPublishableComponent();
        $publishable->setPublishedAt(new \DateTime('-1 day'));
        self::persistAndFlush($publishable);
        self::clearHistory();
        $schedule = self::writeEntry(self::iriOf($publishable), 'schedule', ['publishedAt' => gmdate(\DATE_ATOM, time() + 86400)]);
        $edit = self::versionBefore($components['live']);
        $move = self::versionBefore($positions['live']);
        self::loginToMcp($client);
        self::requestJsonLd($client, 'PATCH', $components['live'], ['html' => '<p>Live edit</p>']);
        self::assertResponseIsSuccessful();

        foreach ([$schedule, $edit] as $id) {
            self::assertToolRefuses('This needs the permission to make live changes', $client, 'restore_version', ['id' => $id]);
        }
        self::assertSame('<p>Live edit</p>', self::findByIri($components['live'])->html);
        self::requestJsonLd($client, 'PATCH', $positions['live'], ['componentGroup' => $groups['hidden']]);
        self::assertResponseIsSuccessful();
        self::assertToolRefuses('This needs the permission to make live changes', $client, 'restore_version', ['id' => $move]);
        self::assertSame($groups['hidden'], self::iriOf(self::findByIri($positions['live'])->componentGroup));
        self::assertNull(self::findByIri(self::iriOf($publishable))->getDraftResource());
    }

    public function test_a_restore_by_a_tool_never_puts_back_or_returns_a_listing_of_users(): void
    {
        $client = self::createMcpClient();
        static::rebootKernel();
        self::buildSite(static function (CwaFixtureBuilder $cwa): void {
            $cwa->layout('main', 'Main');
            $cwa->page('hidden', 'Primary', 'main', route: '/hidden')->title('Hidden')->liveAt(null)->group('primary', static fn ($group) => $group->add((new Collection())->setResourceIri('/users')));
        });
        self::createUser(['ROLE_USER'], 'victim', 'victim@example.com');
        $listing = self::iriOf(self::getEntityManager()->getRepository(Collection::class)->findOneBy([]));
        self::clearHistory();
        self::loginToMcp($client, ['ROLE_SUPER_ADMIN']);
        $listingUsers = self::versionBefore($listing);
        self::requestJsonLd($client, 'PATCH', $listing, ['resourceIri' => '/_/pages']);
        self::assertResponseIsSuccessful();

        self::assertToolRefuses('"/users" does not list site content', $client, 'restore_version', ['id' => $listingUsers]);
        self::assertSame('/_/pages', self::findByIri($listing)->getResourceIri());

        self::requestJsonLd($client, 'PATCH', $listing, ['resourceIri' => '/users']);
        self::assertResponseIsSuccessful();
        $withoutPerPage = self::versionBefore($listing);
        self::requestJsonLd($client, 'PATCH', $listing, ['perPage' => 5]);
        self::assertResponseIsSuccessful();
        $result = self::callTool($client, 'restore_version', ['id' => $withoutPerPage])['result'];
        self::assertFalse($result['isError'] ?? false, json_encode($result));
        self::assertNull(self::findByIri($listing)->getPerPage());
        self::assertArrayNotHasKey('collection', json_decode($result['content'][0]['text'], true)['resource']);
        self::assertSame('The listing of /users was refused: assistants can only read site content.', $result['content'][1]['text']);
        self::assertDoesNotMatchRegularExpression('/victim/', json_encode($result));
    }

    private static function createToolsClient(): Client
    {
        return self::createSignInClient(bundleConfig: ['mcp' => ['sign_in' => ['live_changes' => true]]]);
    }

    /**
     * @return array{live: string, hidden: string}
     */
    private static function buildPages(): array
    {
        self::buildSite(static function (CwaFixtureBuilder $cwa): void {
            $cwa->layout('main', 'Main');
            $cwa->page('live', 'Primary', 'main', route: '/live')->title('Live')->group('primary', static fn ($group) => $group->add(new DummyHtmlContent()));
            $cwa->page('hidden', 'Primary', 'main', route: '/hidden')->title('Hidden')->liveAt(null)->group('primary', static fn ($group) => $group->add(new DummyHtmlContent()));
        });
        $components = [];
        foreach (self::getEntityManager()->getRepository(DummyHtmlContent::class)->findAll() as $component) {
            $page = $component->getComponentPositions()->first()->componentGroup->pages->first();
            $components[$page->reference] = self::iriOf($component);
        }

        return $components;
    }

    /**
     * @return array{array<string, string>, array<string, string>}
     */
    private static function groupsAndPositions(): array
    {
        [$groups, $positions] = [[], []];
        foreach (self::getEntityManager()->getRepository(ComponentGroup::class)->findAll() as $group) {
            $groups[$group->pages->first()->reference] = self::iriOf($group);
            $positions[$group->pages->first()->reference] = self::iriOf($group->componentPositions->first());
        }

        return [$groups, $positions];
    }

    private static function makeLive(Client $client, string $route): string
    {
        self::requestJsonLd($client, 'PATCH', $route, ['liveAt' => gmdate(\DATE_ATOM, time() - 3600)]);
        self::assertResponseIsSuccessful();
        $entry = self::entriesFor($client, $route)[0];
        self::assertSame('publish', $entry['kind']);

        return $entry['id'];
    }

    private static function connectAssistant(Client $client, bool $liveChanges = false): void
    {
        $client->getKernelBrowser()->setServerParameter('HTTP_AUTHORIZATION', '');
        $id = self::startAuthorization($client);
        $path = '/_/assistant_authorization_requests/' . $id;
        $csrfToken = $client->request('GET', $path)->toArray()['csrfToken'];
        $decision = ['approved' => true, 'csrfToken' => $csrfToken] + ($liveChanges ? ['liveChanges' => true, 'password' => 'password'] : []);
        $redirect = $client->request('POST', $path . '/decision', self::json($decision))->toArray()['redirectUrl'];
        $tokens = self::redeem($client, self::queryOf($redirect)['code'])->toArray();
        $client->getKernelBrowser()->setServerParameter('HTTP_AUTHORIZATION', 'Bearer ' . $tokens['access_token']);
    }

    /**
     * @template T
     *
     * @param \Closure(): T $request
     *
     * @return T
     */
    private static function withoutAssistant(Client $client, \Closure $request): mixed
    {
        $authorization = $client->getKernelBrowser()->getServerParameter('HTTP_AUTHORIZATION', '');
        $client->getKernelBrowser()->setServerParameter('HTTP_AUTHORIZATION', '');
        try {
            return $request();
        } finally {
            $client->getKernelBrowser()->setServerParameter('HTTP_AUTHORIZATION', $authorization);
        }
    }
}
