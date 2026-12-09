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
use Silverback\ApiComponentsBundle\Fixture\CwaFixtureBuilder;
use Silverback\ApiComponentsBundle\Tests\Functional\FunctionalTestCase;
use Silverback\ApiComponentsBundle\Tests\Functional\Mcp\McpTrait;
use Silverback\ApiComponentsBundle\Tests\Functional\Mcp\SignInTrait;
use Silverback\ApiComponentsBundle\Tests\Functional\TestBundle\Entity\DummyHtmlContent;
use Silverback\ApiComponentsBundle\Tests\Functional\Trait\ApiRequestTrait;
use Silverback\ApiComponentsBundle\Tests\Functional\Trait\AuthenticationTrait;
use Silverback\ApiComponentsBundle\Tests\Functional\Trait\CwaFixtureTrait;
use Silverback\ApiComponentsBundle\Tests\Functional\Trait\ResourceTrait;
use Silverback\ApiComponentsBundle\Tests\Functional\Trait\SiteTrait;

final class ChangeHistoryToolsTest extends FunctionalTestCase
{
    use ApiRequestTrait;
    use AuthenticationTrait;
    use ChangeHistoryTrait;
    use CwaFixtureTrait;
    use McpTrait;
    use ResourceTrait;
    use SignInTrait;
    use SiteTrait;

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

        self::assertSame($rest, $listed);
        self::assertSame([['@id' => self::iriOf($user), 'username' => 'new_user'], 'Claude'], [$listed['entries'][0]['user'], $listed['entries'][0]['agent']['name']]);
        self::withoutAssistant($client, static fn (): int => $client->request('DELETE', $connection['@id'])->getStatusCode());
        self::assertSame('Claude', self::withoutAssistant($client, static fn (): array => self::entriesFor($client, $components['hidden']))[0]['agent']['name']);
    }

    public function test_an_assistant_without_the_live_permission_cannot_undo_a_live_change_and_can_undo_a_hidden_one(): void
    {
        $client = self::createToolsClient();
        $components = self::buildPages();
        self::signIn($client);
        self::requestJsonLd($client, 'PATCH', $components['live'], ['html' => '<p>Live edit</p>']);
        self::requestJsonLd($client, 'PATCH', $components['hidden'], ['html' => '<p>Hidden edit</p>']);
        $live = self::entriesFor($client, $components['live'])[0]['id'];
        $hidden = self::entriesFor($client, $components['hidden'])[0]['id'];
        self::connectAssistant($client);

        self::assertToolRefuses('This needs the permission to make live changes', $client, 'undo_change', ['id' => $live]);
        self::assertSame('<p>Live edit</p>', self::findByIri($components['live'])->html);
        self::callToolSuccessfully($client, 'undo_change', ['id' => $hidden]);
        self::assertNull(self::findByIri($components['hidden'])->html);
        self::assertToolRefuses('The content has changed since this change', $client, 'undo_change', ['id' => $hidden]);
        self::assertToolRefuses('There is no such change.', $client, 'undo_change', ['id' => 'not-an-id']);
    }

    public function test_an_assistant_undoes_a_live_change_only_with_the_permission_to_make_live_changes(): void
    {
        $client = self::createToolsClient();
        $components = self::buildPages();
        self::signIn($client);
        self::requestJsonLd($client, 'PATCH', $components['live'], ['html' => '<p>Live edit</p>']);
        $live = self::entriesFor($client, $components['live'])[0]['id'];

        self::connectAssistant($client);
        self::assertToolRefuses('This needs the permission to make live changes', $client, 'undo_change', ['id' => $live]);
        self::assertSame('<p>Live edit</p>', self::findByIri($components['live'])->html);
        self::connectAssistant($client, true);
        self::callToolSuccessfully($client, 'undo_change', ['id' => $live]);
        self::assertNull(self::findByIri($components['live'])->html);
    }

    public function test_undoing_a_page_made_live_is_refused_to_an_assistant_without_live_changes_and_done_by_one_with_them_or_an_admin(): void
    {
        $client = self::createToolsClient();
        self::buildPages();
        $route = self::iriOf(self::routeAt('/hidden'));
        self::clearHistory();
        self::signIn($client);
        $madeLive = self::makeLive($client, $route);

        self::connectAssistant($client);
        self::assertToolRefuses('This needs the permission to make live changes', $client, 'undo_change', ['id' => $madeLive]);
        self::assertNotNull(self::routeAt('/hidden')->getLiveAt());
        self::connectAssistant($client, true);
        self::callToolSuccessfully($client, 'undo_change', ['id' => $madeLive]);
        self::assertNull(self::routeAt('/hidden')->getLiveAt());

        $madeLive = self::withoutAssistant($client, static fn (): string => self::makeLive($client, $route));
        self::assertNotNull(self::routeAt('/hidden')->getLiveAt());
        self::assertSame(200, self::withoutAssistant($client, static fn (): int => self::undo($client, $madeLive)->getStatusCode()));
        self::assertNull(self::routeAt('/hidden')->getLiveAt());
    }

    public function test_the_tools_refuse_when_the_history_is_off(): void
    {
        $client = self::createSignInClient();
        self::signIn($client);
        self::connectAssistant($client);

        self::assertToolRefuses('The change history is not turned on for this site.', $client, 'list_changes', []);
        self::assertToolRefuses('The change history is not turned on for this site.', $client, 'undo_change', ['id' => '00000000-0000-4000-8000-000000000000']);
    }

    private static function createToolsClient(): Client
    {
        $client = self::createSignInClient(bundleConfig: ['change_history' => ['enabled' => true], 'mcp' => ['sign_in' => ['live_changes' => true]]]);
        self::createHistoryTable();
        static::rebootKernel();

        return $client;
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
