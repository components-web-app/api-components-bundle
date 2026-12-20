<?php

/*
 * This file is part of the CWA API Bundle
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Cwa\ApiBundle\Tests\Functional\Mcp;

use ApiPlatform\Test\Client;
use Cwa\ApiBundle\ChangeHistory\Entity\ChangeHistoryEntry;
use Cwa\ApiBundle\Entity\Core\ComponentGroup;
use Cwa\ApiBundle\Entity\Core\ComponentPosition;
use Cwa\ApiBundle\Entity\Core\Route;
use Cwa\ApiBundle\Fixture\CwaFixtureBuilder;
use Cwa\ApiBundle\Helper\TwoFactor\TotpAuthenticator;
use Cwa\ApiBundle\Helper\TwoFactor\TwoFactorStore;
use Cwa\ApiBundle\Mcp\SignIn\Entity\AssistantConnection;
use Cwa\ApiBundle\Security\Http\ProblemResponses;
use Cwa\ApiBundle\Tests\Functional\FunctionalTestCase;
use Cwa\ApiBundle\Tests\Functional\TestBundle\Entity\DummyHtmlContent;
use Cwa\ApiBundle\Tests\Functional\TestBundle\Entity\DummyImageComponent;
use Cwa\ApiBundle\Tests\Functional\TestBundle\Entity\DummyPublishableComponent;
use Cwa\ApiBundle\Tests\Functional\TestBundle\Entity\PageDataWithComponent;
use Cwa\ApiBundle\Tests\Functional\TestBundle\Entity\User;
use Cwa\ApiBundle\Tests\Functional\Trait\AuthenticationTrait;
use Cwa\ApiBundle\Tests\Functional\Trait\CwaFixtureTrait;
use Cwa\ApiBundle\Tests\Functional\Trait\PublishableTrait;
use Cwa\ApiBundle\Tests\Functional\Trait\ResourceTrait;
use Cwa\ApiBundle\Tests\Functional\Trait\SiteTrait;
use Cwa\ApiBundle\Tests\Functional\Trait\UploadsTrait;
use Symfony\Contracts\HttpClient\ResponseInterface;

class LiveChangesTest extends FunctionalTestCase
{
    use AuthenticationTrait;
    use CwaFixtureTrait;
    use McpTrait;
    use PublishableTrait;
    use ResourceTrait;
    use SignInTrait;
    use SiteTrait;
    use UploadsTrait;

    private const array LIVE_CHANGES = ['mcp' => ['sign_in' => ['live_changes' => true]]];
    private const string REFUSED = 'This needs the permission to make live changes';

    public function test_a_new_connection_cannot_change_anything_live(): void
    {
        $client = self::createSignInClient(bundleConfig: self::LIVE_CHANGES);
        $site = self::buildLiveSite();
        self::signIn($client);
        self::connectAssistant($client);

        self::assertSame([false], array_column(self::settings($client)['connections'], 'liveChanges'));
        self::assertEveryLiveChangeIsRefused($client, $site);
        self::assertNull(self::routeAt('/hidden')->getLiveAt());
    }

    public function test_with_the_site_switch_off_the_permission_is_not_offered_cannot_be_turned_on_and_does_nothing(): void
    {
        $client = self::createSignInClient();
        $site = self::buildLiveSite();
        self::signIn($client);
        $id = self::startAuthorization($client);

        self::assertFalse($client->request('GET', '/_/assistant_authorization_requests/' . $id)->toArray()['liveChangesOffered']);
        self::assertViolation('liveChanges', self::requestDecision($client, $id, ['liveChanges' => true, 'password' => 'password']));
        $tokens = self::redeemUrl($client, self::decideWith($client, $id, []));
        $connection = self::settings($client)['connections'][0];
        self::assertFalse(self::settings($client)['liveChangesOffered']);
        self::assertViolation('liveChanges', self::patchConnection($client, $connection['@id'], ['liveChanges' => true, 'password' => 'password']));
        self::assertFalse(self::settings($client)['connections'][0]['liveChanges']);

        self::getEntityManager()->createQuery(\sprintf('UPDATE %s c SET c.liveChanges = true', AssistantConnection::class))->execute();
        self::useAssistant($client, $tokens);

        self::assertEveryLiveChangeIsRefused($client, $site);
        self::assertFalse(self::settings($client)['connections'][0]['liveChanges']);
    }

    public function test_turning_it_on_needs_the_current_password(): void
    {
        $client = self::createSignInClient(bundleConfig: self::LIVE_CHANGES);
        self::buildLiveSite();
        self::signIn($client);
        $id = self::startAuthorization($client);

        self::assertTrue($client->request('GET', '/_/assistant_authorization_requests/' . $id)->toArray()['liveChangesOffered']);
        self::assertViolation('password', self::requestDecision($client, $id, ['liveChanges' => true]));
        self::assertViolation('password', self::requestDecision($client, $id, ['liveChanges' => true, 'password' => 'wrong']));
        self::redeemUrl($client, self::decideWith($client, $id, []));
        $connection = self::settings($client)['connections'][0]['@id'];

        self::assertViolation('password', self::patchConnection($client, $connection, ['liveChanges' => true]));
        self::assertViolation('password', self::patchConnection($client, $connection, ['liveChanges' => true, 'password' => 'wrong']));
        self::assertFalse(self::settings($client)['connections'][0]['liveChanges']);

        $response = self::patchConnection($client, $connection, ['liveChanges' => true, 'password' => 'password']);
        self::assertSame(200, $response->getStatusCode(), $response->getContent(false));
        self::assertTrue($response->toArray()['liveChanges']);
        self::assertSame(['content:read', 'content:draft', 'content:live'], $response->toArray()['permissions']);
    }

    public function test_turning_it_on_needs_the_second_factor_of_an_admin_who_has_one(): void
    {
        $client = self::createSignInClient(bundleConfig: self::LIVE_CHANGES);
        self::buildLiveSite();
        $user = self::signIn($client);
        $store = static::getContainer()->get(TwoFactorStore::class);
        $managed = static::getEntityManager()->find(User::class, $user->getId());
        $secret = $store->startEnrolment($managed);
        $store->claimTotpStep($managed, 1);
        $store->enable($managed);
        static::rebootKernel();
        self::redeemUrl($client, self::decideWith($client, self::startAuthorization($client), []));
        $connection = self::settings($client)['connections'][0]['@id'];

        $response = self::patchConnection($client, $connection, ['liveChanges' => true, 'password' => 'password']);
        self::assertViolation(ProblemResponses::CODE_PROPERTY, $response);
        self::assertSame('totp,recovery', $response->toArray(false)['violations'][0]['hint']);
        self::assertViolation(ProblemResponses::CODE_PROPERTY, self::patchConnection($client, $connection, ['liveChanges' => true, 'password' => 'password', ProblemResponses::CODE_PROPERTY => '000000']));
        self::assertFalse(self::settings($client)['connections'][0]['liveChanges']);

        $response = self::patchConnection($client, $connection, ['liveChanges' => true, 'password' => 'password', ProblemResponses::CODE_PROPERTY => TotpAuthenticator::codeAt($secret, time())]);
        self::assertSame(200, $response->getStatusCode(), $response->getContent(false));
        self::assertTrue($response->toArray()['liveChanges']);
    }

    public function test_a_csrf_token_that_is_not_valid_is_refused_with_its_own_reason(): void
    {
        $client = self::createSignInClient(bundleConfig: self::LIVE_CHANGES);
        self::buildLiveSite();
        self::signIn($client);
        $id = self::startAuthorization($client);

        self::assertForbidden('csrf', self::requestDecision($client, $id, ['csrfToken' => 'wrong', 'liveChanges' => true, 'password' => 'password']));
        self::redeemUrl($client, self::decideWith($client, $id, []));
        self::assertForbidden('csrf', self::patchConnection($client, self::settings($client)['connections'][0]['@id'], ['csrfToken' => 'wrong', 'liveChanges' => true, 'password' => 'password']));
        self::assertFalse(self::settings($client)['connections'][0]['liveChanges']);
    }

    public function test_a_connection_is_patched_as_json_or_as_a_merge_patch(): void
    {
        $client = self::createSignInClient(bundleConfig: self::LIVE_CHANGES);
        self::buildLiveSite();
        self::signIn($client);
        self::redeemUrl($client, self::decideWith($client, self::startAuthorization($client), []));
        $settings = self::settings($client);
        $patch = static fn (string $type, array $body): ResponseInterface => $client->request('PATCH', $settings['connections'][0]['@id'], ['headers' => ['content-type' => $type], 'body' => json_encode(['csrfToken' => $settings['csrfToken']] + $body)]);

        self::assertTrue($patch('application/merge-patch+json', ['liveChanges' => true, 'password' => 'password'])->toArray()['liveChanges']);
        self::assertFalse($patch('application/json', ['liveChanges' => false])->toArray()['liveChanges']);
        foreach (['text/plain', 'application/ld+json', 'application/merge-patch+jsonx'] as $type) {
            self::assertSame(415, $patch($type, ['liveChanges' => false])->getStatusCode(), $type);
        }
        self::assertSame(415, $client->request('POST', '/_/assistant_allowed_hosts', ['headers' => ['content-type' => 'application/merge-patch+json'], 'body' => json_encode(['host' => 'a.example', 'csrfToken' => $settings['csrfToken']])])->getStatusCode());
    }

    public function test_a_connection_approved_with_the_permission_has_it(): void
    {
        $client = self::createSignInClient(bundleConfig: self::LIVE_CHANGES);
        $site = self::buildLiveSite();
        self::signIn($client);
        $id = self::startAuthorization($client);
        self::useAssistant($client, self::redeemUrl($client, self::decideWith($client, $id, ['liveChanges' => true, 'password' => 'password'])));

        self::assertSame([true], array_column(self::settings($client)['connections'], 'liveChanges'));
        self::callToolSuccessfully($client, 'set_route_live_at', ['iri' => $site['hiddenRoute'], 'liveAt' => 'now']);
        self::assertNotNull(self::routeAt('/hidden')->getLiveAt());
    }

    public function test_an_admin_who_cannot_publish_cannot_turn_it_on_and_loses_it_with_the_role(): void
    {
        $bundleConfig = self::LIVE_CHANGES + ['publishable' => ['permission' => "is_granted('ROLE_PUBLISHER')"]];
        $client = self::createSignInClient(bundleConfig: $bundleConfig);
        $site = self::buildLiveSite();
        self::signIn($client, ['ROLE_CMS_ADMIN'], 'editor');
        $id = self::startAuthorization($client);
        self::assertFalse($client->request('GET', '/_/assistant_authorization_requests/' . $id)->toArray()['liveChangesOffered']);
        self::assertForbidden('cannot_publish', self::requestDecision($client, $id, ['liveChanges' => true, 'password' => 'password']));
        self::redeemUrl($client, self::decideWith($client, $id, []));
        self::assertFalse(self::settings($client)['liveChangesOffered']);
        self::assertForbidden('cannot_publish', self::patchConnection($client, self::settings($client)['connections'][0]['@id'], ['liveChanges' => true, 'password' => 'password']));

        $publisher = self::signIn($client, ['ROLE_CMS_ADMIN', 'ROLE_PUBLISHER'], 'publisher');
        $id = self::startAuthorization($client);
        self::useAssistant($client, self::redeemUrl($client, self::decideWith($client, $id, ['liveChanges' => true, 'password' => 'password'])));
        self::callToolSuccessfully($client, 'set_route_live_at', ['iri' => $site['hiddenRoute'], 'liveAt' => 'now']);
        self::setRouteLiveAt('/hidden', null);

        $user = self::getEntityManager()->find(User::class, $publisher->getId());
        $user->setRoles(['ROLE_CMS_ADMIN']);
        self::getEntityManager()->flush();

        self::assertToolRefuses(self::REFUSED, $client, 'set_route_live_at', ['iri' => $site['hiddenRoute'], 'liveAt' => 'now']);
        self::assertNull(self::routeAt('/hidden')->getLiveAt());
    }

    public function test_with_the_permission_an_assistant_publishes_schedules_makes_pages_live_and_edits_live_pages(): void
    {
        $client = self::createSignInClient(bundleConfig: self::LIVE_CHANGES);
        $site = self::buildLiveSite();
        [$published, $draft] = self::createPublishedWithDraft();
        $publishedIri = self::iriOf($published);
        $unpublished = self::iriOf(self::createPublishable());
        self::signIn($client);
        self::useAssistant($client, self::redeemUrl($client, self::decideWith($client, self::startAuthorization($client), ['liveChanges' => true, 'password' => 'password'])));

        self::callToolSuccessfully($client, 'update_component', ['iri' => $site['components'][0], 'fields' => ['html' => '<p>Live</p>']]);
        self::assertSame('<p>Live</p>', self::findByIri($site['components'][0])->html);

        $livePage = self::iriOf(self::routeAt('/live')->getPage());
        self::callToolSuccessfully($client, 'update_page', ['iri' => $livePage, 'title' => 'Retitled']);
        self::assertSame('Retitled', self::findByIri($livePage)->getTitle());

        $added = self::callToolSuccessfully($client, 'add_component', ['group' => $site['group'], 'type' => 'DummyHtmlContent', 'fields' => ['html' => '<p>New</p>']]);
        self::assertCount(3, self::positionsOf($site['group']));

        self::callToolSuccessfully($client, 'set_route_live_at', ['iri' => $site['hiddenRoute'], 'liveAt' => 'now']);
        self::assertNotNull(self::routeAt('/hidden')->getLiveAt());

        $liveRoute = self::iriOf(self::routeAt('/live'));
        self::callToolSuccessfully($client, 'set_route_live_until', ['iri' => $liveRoute, 'liveUntil' => 'now']);
        self::assertLessThanOrEqual(new \DateTimeImmutable(), self::routeAt('/live')->getLiveUntil());
        self::callToolSuccessfully($client, 'set_route_live_until', ['iri' => $liveRoute, 'liveUntil' => null]);
        self::assertNull(self::routeAt('/live')->getLiveUntil());

        self::callToolSuccessfully($client, 'publish_component', ['iri' => $publishedIri]);
        $live = self::findByIri($publishedIri);
        self::assertSame('is_draft', $live->reference);
        self::assertNull($live->getDraftResource());
        self::assertSame(2, self::countEntities(DummyPublishableComponent::class));

        $at = (new \DateTimeImmutable('+1 day'))->format(\DATE_ATOM);
        self::callToolSuccessfully($client, 'publish_component', ['iri' => $unpublished, 'at' => $at]);
        self::assertEquals(new \DateTimeImmutable($at), self::findByIri($unpublished)->getPublishedAt());

        $positions = self::positionsOf($site['group']);
        $order = self::callToolSuccessfully($client, 'reorder_component_group', ['group' => $site['group'], 'componentPositions' => array_reverse($positions)]);
        self::assertSame(array_reverse($positions), $order['componentPositions']);

        self::callToolSuccessfully($client, 'move_component', ['iri' => $added['@id'], 'from' => ['componentPosition' => self::positionsOf($site['group'])[0]], 'to' => ['componentGroup' => $site['otherGroup']]]);
        self::assertCount(2, self::positionsOf($site['group']));
        self::assertCount(1, self::positionsOf($site['otherGroup']));
        self::assertNotNull($draft);
    }

    public function test_with_the_permission_nothing_is_deleted_on_the_way(): void
    {
        $client = self::createSignInClient(bundleConfig: self::LIVE_CHANGES);
        $routed = self::createRoutedPageWithComponent('/routed');
        $pageData = self::createPageDataWithRoute('/page-data')['pageData'];
        $pageDataIri = self::iriOf($pageData);
        self::getEntityManager()->createQuery(\sprintf('UPDATE %s p SET p.component = NULL', PageDataWithComponent::class))->execute();
        self::signIn($client);
        self::useAssistant($client, self::redeemUrl($client, self::decideWith($client, self::startAuthorization($client), ['liveChanges' => true, 'password' => 'password'])));
        [$position, $component] = [self::iriOf($routed['position']), self::iriOf($routed['component'])];

        self::assertToolRefuses('Assistants cannot delete', $client, 'move_component', ['iri' => $component, 'from' => ['componentPosition' => $position], 'to' => ['pageData' => $pageDataIri, 'property' => 'component']]);

        self::assertNotNull(self::findByIri($position));
        self::assertNull(self::getEntityManager()->find(PageDataWithComponent::class, $pageData->getId())->component);
    }

    public function test_with_the_permission_nothing_is_taken_out_of_the_bin(): void
    {
        $client = self::createSignInClient(bundleConfig: self::LIVE_CHANGES);
        $site = self::buildLiveSite();
        [$positionIri] = self::positionsOf($site['group']);
        $position = self::findByIri($positionIri);
        self::assertInstanceOf(ComponentPosition::class, $position);
        $component = self::iriOf($position->component);
        $position->bin(new \DateTimeImmutable());
        self::getEntityManager()->flush();
        static::rebootKernel();
        self::signIn($client);
        self::useAssistant($client, self::redeemUrl($client, self::decideWith($client, self::startAuthorization($client), ['liveChanges' => true, 'password' => 'password'])));

        self::assertToolRefuses('Assistants cannot put anything in the bin or take anything out of it', $client, 'move_component', ['iri' => $component, 'from' => ['componentPosition' => $positionIri], 'to' => ['componentGroup' => $site['otherGroup']]]);

        self::assertTrue(self::findByIri($positionIri)->isBinned());
    }

    public function test_with_the_permission_an_assistant_copies_a_file_into_a_live_place_recorded_as_its_change(): void
    {
        $client = self::createSignInClient(bundleConfig: self::LIVE_CHANGES);
        $site = self::buildLiveSite();
        $source = self::iriOf(self::createUploadable(new DummyImageComponent()));
        self::signIn($client);
        $arguments = ['group' => $site['group'], 'type' => 'DummyImageComponent', 'copyFiles' => ['file' => ['from' => $source]]];
        self::connectAssistant($client);
        self::assertToolRefuses('Visitors can see this place', $client, 'add_component', $arguments);
        self::assertSame(1, self::countEntities(DummyImageComponent::class));

        $client->getKernelBrowser()->setServerParameter('HTTP_AUTHORIZATION', '');
        self::useAssistant($client, self::redeemUrl($client, self::decideWith($client, self::startAuthorization($client), ['liveChanges' => true, 'password' => 'password'])));
        $copy = self::callToolSuccessfully($client, 'add_component', $arguments);

        self::assertSame(file_get_contents(self::assetPath()), self::filesystem()->read(self::storedPathOf(self::findByIri($copy['@id']))));
        self::assertCount(3, self::positionsOf($site['group']));
        $entry = self::getEntityManager()->getRepository(ChangeHistoryEntry::class)->findOneBy(['resourceIri' => $copy['@id']]);
        self::assertSame(['create', 'Claude'], [$entry?->kind, $entry?->agentName]);
    }

    public function test_turning_it_off_needs_no_password_and_stops_the_next_request_and_disconnecting_removes_it(): void
    {
        $client = self::createSignInClient(bundleConfig: self::LIVE_CHANGES);
        $site = self::buildLiveSite();
        self::signIn($client);
        $tokens = self::redeemUrl($client, self::decideWith($client, self::startAuthorization($client), ['liveChanges' => true, 'password' => 'password']));
        self::useAssistant($client, $tokens);
        $connection = self::settings($client)['connections'][0]['@id'];

        $off = self::patchConnection($client, $connection, ['liveChanges' => false]);
        self::assertSame(200, $off->getStatusCode(), $off->getContent(false));
        self::assertSame(['content:read', 'content:draft'], $off->toArray()['permissions']);
        self::assertToolRefuses(self::REFUSED, $client, 'set_route_live_at', ['iri' => $site['hiddenRoute'], 'liveAt' => 'now']);

        self::patchConnection($client, $connection, ['liveChanges' => true, 'password' => 'password']);
        self::callToolSuccessfully($client, 'set_route_live_at', ['iri' => $site['hiddenRoute'], 'liveAt' => null]);
        $client->getKernelBrowser()->setServerParameter('HTTP_AUTHORIZATION', '');
        self::assertSame(204, $client->request('DELETE', $connection)->getStatusCode());

        self::assertSame(0, self::countEntities(AssistantConnection::class));
        self::assertSame(401, self::callEndpoint($client, $tokens['access_token'])->getStatusCode());
    }

    public function test_one_assistants_permission_never_applies_to_another_of_the_same_admin(): void
    {
        $client = self::createSignInClient(bundleConfig: self::LIVE_CHANGES);
        $site = self::buildLiveSite();
        self::signIn($client);
        $withPermission = self::redeemUrl($client, self::decideWith($client, self::startAuthorization($client), ['liveChanges' => true, 'password' => 'password']));
        $without = self::redeemUrl($client, self::decideWith($client, self::startAuthorization($client), []));

        self::useAssistant($client, $without);
        self::assertToolRefuses(self::REFUSED, $client, 'set_route_live_at', ['iri' => $site['hiddenRoute'], 'liveAt' => 'now']);
        self::useAssistant($client, $withPermission);
        self::callToolSuccessfully($client, 'set_route_live_at', ['iri' => $site['hiddenRoute'], 'liveAt' => 'now']);
        self::useAssistant($client, $without);
        self::assertToolRefuses(self::REFUSED, $client, 'set_route_live_at', ['iri' => $site['hiddenRoute'], 'liveAt' => null]);

        self::assertEqualsCanonicalizing([true, false], array_column(self::settings($client)['connections'], 'liveChanges'));
    }

    /**
     * @return array{group: string, otherGroup: string, components: list<string>, hiddenRoute: string}
     */
    private static function buildLiveSite(): array
    {
        self::buildSite(static function (CwaFixtureBuilder $cwa): void {
            $cwa->layout('main', 'Main');
            $page = $cwa->page('live', 'Primary', 'main', route: '/live');
            $page->title('Live');
            $page->group('primary', static function ($group): void {
                $group->add(new DummyHtmlContent());
                $group->add(new DummyHtmlContent());
            });
            $page->group('secondary');
            $cwa->page('hidden', 'Primary', 'main', route: '/hidden')->title('Hidden')->liveAt(null);
        });
        $groups = [];
        foreach (self::getEntityManager()->getRepository(ComponentGroup::class)->findAll() as $group) {
            $groups[strtok((string) $group->reference, '_')] = self::iriOf($group);
        }

        return [
            'group' => $groups['primary'],
            'otherGroup' => $groups['secondary'],
            'components' => array_map(self::iriOf(...), self::getEntityManager()->getRepository(DummyHtmlContent::class)->findBy([], ['id' => 'ASC'])),
            'hiddenRoute' => self::iriOf(self::getEntityManager()->getRepository(Route::class)->findOneBy(['path' => '/hidden'])),
        ];
    }

    /**
     * @param array{group: string, otherGroup: string, components: list<string>, hiddenRoute: string} $site
     */
    private static function assertEveryLiveChangeIsRefused(Client $client, array $site): void
    {
        [$published] = self::createPublishedWithDraft();
        $position = self::positionsOf($site['group'])[0];
        $component = self::iriOf(self::findByIri($position)->component);
        foreach ([
            ['set_route_live_at', ['iri' => $site['hiddenRoute'], 'liveAt' => 'now']],
            ['set_route_live_until', ['iri' => self::iriOf(self::routeAt('/live')), 'liveUntil' => 'now']],
            ['publish_component', ['iri' => self::iriOf($published)]],
            ['publish_component', ['iri' => self::iriOf($published), 'at' => (new \DateTimeImmutable('+1 day'))->format(\DATE_ATOM)]],
            ['reorder_component_group', ['group' => $site['group'], 'componentPositions' => array_reverse(self::positionsOf($site['group']))]],
            ['move_component', ['iri' => $component, 'from' => ['componentPosition' => $position], 'to' => ['componentGroup' => $site['otherGroup']]]],
        ] as [$tool, $arguments]) {
            self::assertToolRefuses(self::REFUSED, $client, $tool, $arguments);
        }
        self::assertToolRefuses('Visitors can see this place', $client, 'update_component', ['iri' => $site['components'][0], 'fields' => ['html' => '<p>Live</p>']]);
        self::assertToolRefuses('Visitors can see this place', $client, 'add_component', ['group' => $site['group'], 'type' => 'DummyHtmlContent', 'fields' => ['html' => '<p>New</p>']]);
        self::assertToolRefuses('Visitors can see this page', $client, 'update_page', ['iri' => self::iriOf(self::routeAt('/live')->getPage()), 'title' => 'Retitled']);
        self::assertSame($position, self::positionsOf($site['group'])[0]);
        self::assertCount(0, self::positionsOf($site['otherGroup']));
        self::assertNull(self::routeAt('/live')->getLiveUntil());
    }

    /**
     * @return list<string>
     */
    private static function positionsOf(string $groupIri): array
    {
        $group = self::findByIri($groupIri);
        self::assertInstanceOf(ComponentGroup::class, $group);
        $positions = $group->componentPositions->toArray();
        usort($positions, static fn (ComponentPosition $a, ComponentPosition $b): int => [$a->sortValue, (string) $a->getId()] <=> [$b->sortValue, (string) $b->getId()]);

        return array_map(self::iriOf(...), $positions);
    }

    private static function connectAssistant(Client $client): void
    {
        self::useAssistant($client, self::redeemUrl($client, self::decideWith($client, self::startAuthorization($client), [])));
    }

    /**
     * @param array<string, mixed> $tokens
     */
    private static function useAssistant(Client $client, array $tokens): void
    {
        $client->getKernelBrowser()->setServerParameter('HTTP_AUTHORIZATION', 'Bearer ' . $tokens['access_token']);
    }

    /**
     * @return array<string, mixed>
     */
    private static function redeemUrl(Client $client, string $redirectUrl): array
    {
        $client->getKernelBrowser()->setServerParameter('HTTP_AUTHORIZATION', '');
        $response = self::redeem($client, self::queryOf($redirectUrl)['code']);
        self::assertSame(200, $response->getStatusCode(), $response->getContent(false));

        return $response->toArray();
    }

    /**
     * @param array<string, mixed> $extra
     */
    private static function decideWith(Client $client, string $id, array $extra): string
    {
        $response = self::requestDecision($client, $id, $extra);
        self::assertSame(200, $response->getStatusCode(), $response->getContent(false));

        return $response->toArray()['redirectUrl'];
    }

    private static function assertForbidden(string $reason, ResponseInterface $response): void
    {
        self::assertSame([403, 'application/problem+json', $reason], [$response->getStatusCode(), $response->getHeaders(false)['content-type'][0], $response->toArray(false)['reason'] ?? null], $response->getContent(false));
    }

    /**
     * @param array<string, mixed> $extra
     */
    private static function requestDecision(Client $client, string $id, array $extra): ResponseInterface
    {
        $client->getKernelBrowser()->setServerParameter('HTTP_AUTHORIZATION', '');
        $path = '/_/assistant_authorization_requests/' . $id;
        $csrfToken = $client->request('GET', $path)->toArray()['csrfToken'];

        return $client->request('POST', $path . '/decision', self::json($extra + ['approved' => true, 'csrfToken' => $csrfToken]));
    }

    /**
     * @param array<string, mixed> $body
     */
    private static function patchConnection(Client $client, string $connection, array $body): ResponseInterface
    {
        $authorization = $client->getKernelBrowser()->getServerParameter('HTTP_AUTHORIZATION', '');
        $client->getKernelBrowser()->setServerParameter('HTTP_AUTHORIZATION', '');
        $csrfToken = self::settings($client)['csrfToken'];
        $response = $client->request('PATCH', $connection, self::json($body + ['csrfToken' => $csrfToken]));
        $response->getStatusCode();
        $client->getKernelBrowser()->setServerParameter('HTTP_AUTHORIZATION', $authorization);

        return $response;
    }

    /**
     * @return array<string, mixed>
     */
    private static function settings(Client $client): array
    {
        $authorization = $client->getKernelBrowser()->getServerParameter('HTTP_AUTHORIZATION', '');
        $client->getKernelBrowser()->setServerParameter('HTTP_AUTHORIZATION', '');
        $settings = $client->request('GET', '/_/assistant_connections')->toArray();
        $client->getKernelBrowser()->setServerParameter('HTTP_AUTHORIZATION', $authorization);

        return $settings;
    }

    private static function assertViolation(string $propertyPath, ResponseInterface $response): void
    {
        self::assertSame(422, $response->getStatusCode(), $response->getContent(false));
        self::assertSame([$propertyPath], array_column($response->toArray(false)['violations'], 'propertyPath'));
    }
}
