<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Tests\Functional\Security;

use ApiPlatform\Test\Client;
use Silverback\ApiComponentsBundle\Tests\Functional\FunctionalTestCase;
use Silverback\ApiComponentsBundle\Tests\Functional\TestBundle\Entity\PageData;
use Silverback\ApiComponentsBundle\Tests\Functional\TestBundle\Entity\RestrictedPageData;
use Silverback\ApiComponentsBundle\Tests\Functional\TestBundle\Entity\UnguardedPageData;
use Silverback\ApiComponentsBundle\Tests\Functional\Trait\ApiRequestTrait;
use Silverback\ApiComponentsBundle\Tests\Functional\Trait\AuthenticationTrait;
use Silverback\ApiComponentsBundle\Tests\Functional\Trait\JsonTrait;

final class ItemReadSecurityTest extends FunctionalTestCase
{
    use ApiRequestTrait;
    use AuthenticationTrait;
    use JsonTrait;
    use SecuritySiteTrait;

    private const string MISSING_ID = '00000000-0000-4000-8000-000000000000';

    private const array MEMBERS_ONLY = ['bundleConfig' => ['route_security' => [['route' => '/members*', 'security' => "is_granted('ROLE_MEMBER')"]]]];

    public function test_an_admin_operation_refuses_a_caller_without_the_role_whether_or_not_the_item_exists(): void
    {
        $client = static::createClient();
        self::loginWithRoles($client, ['ROLE_USER'], 'reader', 'reader@example.com');
        $component = self::iriOf(self::createComponentInRoute('/my-page')['component']);

        self::requestJsonLd($client, 'GET', $component . '/usage');
        self::assertResponseStatusCodeSame(403);

        self::requestJsonLd($client, 'GET', self::missing($component) . '/usage');
        self::assertResponseStatusCodeSame(403);
    }

    public function test_a_missing_item_is_not_found_for_a_caller_the_operation_permits(): void
    {
        $client = static::createClient();
        self::loginAsAdmin($client);
        $created = self::createComponentInPageDataRoute('/page-data');

        self::requestJsonLd($client, 'GET', self::missing($created['component']) . '/usage');
        self::assertResponseStatusCodeSame(404);

        self::requestJsonLd($client, 'GET', self::missing($created['pageData']));
        self::assertResponseStatusCodeSame(404);

        self::requestJsonLd($client, 'GET', self::missing($created['page']));
        self::assertResponseStatusCodeSame(404);
    }

    public function test_an_applications_own_security_on_page_data_is_added_to_the_built_in_read_rule(): void
    {
        $client = static::createClient();
        $pageData = self::createComponentInRestrictedPageDataRoute(null)['pageData'];

        self::requestJsonLd($client, 'GET', $pageData);
        self::assertResponseStatusCodeSame(401);

        self::loginWithRoles($client, ['ROLE_USER'], 'reader', 'reader@example.com');
        self::requestJsonLd($client, 'GET', $pageData);
        self::assertResponseStatusCodeSame(403);

        self::loginAsAdmin($client);
        self::requestJsonLd($client, 'GET', $pageData);
        self::assertResponseStatusCodeSame(200);
    }

    public function test_page_data_with_its_own_security_is_readable_by_a_caller_both_rules_grant(): void
    {
        $client = static::createClient();
        self::loginAsUser($client);
        $pageData = self::createComponentInPageDataRoute('/restricted', new RestrictedPageData(), 'restricted_page_data_page', 'restricted_page_data_cc')['pageData'];

        self::requestJsonLd($client, 'GET', $pageData);

        self::assertResponseStatusCodeSame(200);
    }

    public function test_page_data_opted_out_of_the_read_rule_is_read_on_its_own_security_alone(): void
    {
        $client = static::createClient();
        $unguarded = self::createComponentInPageDataRoute('/unguarded', new UnguardedPageData(), 'unguarded_page', 'unguarded_cc')['pageData'];
        $guarded = self::createComponentInPageDataRoute('/guarded', new PageData())['pageData'];
        self::setRouteLiveAt('/unguarded', null);
        self::setRouteLiveAt('/guarded', null);

        self::requestJsonLd($client, 'GET', $unguarded);
        self::assertResponseStatusCodeSame(200);

        self::requestJsonLd($client, 'GET', $guarded);
        self::assertResponseStatusCodeSame(401);
    }

    public function test_page_data_behind_route_security_is_not_read_by_its_id(): void
    {
        $pageData = self::membersPageData();
        $client = static::createClient();

        self::requestJsonLd(self::asAdmin($client, false), 'GET', $pageData['pageData']);
        self::assertResponseStatusCodeSame(403);

        self::requestJsonLd(self::asAdmin($client, true), 'GET', $pageData['pageData']);
        self::assertResponseStatusCodeSame(200);
    }

    public function test_the_manifest_of_page_data_behind_route_security_is_refused_by_its_id(): void
    {
        $manifest = '/_/resource_manifest/' . self::findByIri(self::membersPageData()['pageData'])->getId();
        $client = static::createClient();

        self::requestJsonLd(self::asAdmin($client, false), 'GET', $manifest);
        self::assertResponseStatusCodeSame(403);

        self::requestJsonLd(self::asAdmin($client, true), 'GET', $manifest);
        self::assertResponseStatusCodeSame(200);
    }

    public function test_a_path_header_naming_page_data_behind_route_security_resolves_nothing(): void
    {
        $site = self::membersPageData();
        $client = static::createClient();

        self::requestJsonLd(self::asAdmin($client, false), 'GET', $site['position'], headers: ['path' => $site['pageData']]);
        self::assertResponseStatusCodeSame(200);
        self::assertArrayNotHasKey('component', self::lastJson());

        self::requestJsonLd(self::asAdmin($client, true), 'GET', $site['position'], headers: ['path' => $site['pageData']]);
        self::assertJsonNodeSame('component', $site['component']);
    }

    public function test_a_component_is_not_moved_out_of_page_data_behind_route_security(): void
    {
        $site = self::membersPageData();
        $client = static::createClient();
        $move = ['from' => ['pageData' => $site['pageData'], 'property' => 'component'], 'to' => ['componentGroup' => $site['group']]];

        self::requestJsonLd(self::asAdmin($client, false), 'POST', $site['component'] . '/move', $move);
        self::assertResponseStatusCodeSame(403);

        self::requestJsonLd(self::asAdmin($client, true), 'POST', $site['component'] . '/move', $move);
        self::assertResponseStatusCodeSame(200);
    }

    public function test_creating_a_page_or_page_data_is_decided_by_the_content_write_security_alone(): void
    {
        static::bootKernel(['bundleConfig' => ['routable_security' => "is_granted('ROLE_NOBODY')"]]);
        $layout = self::iriOf(self::createLayout());
        $client = static::createClient();

        self::loginWithRoles($client, ['ROLE_USER'], 'reader', 'reader@example.com');
        self::requestJsonLd($client, 'POST', '/_/pages', ['layout' => $layout, 'reference' => 'new-page', 'uiComponent' => 'Primary', 'isTemplate' => true]);
        self::assertResponseStatusCodeSame(403);

        self::loginAsAdmin($client);
        self::requestJsonLd($client, 'POST', '/_/pages', ['layout' => $layout, 'reference' => 'new-page', 'uiComponent' => 'Primary', 'isTemplate' => true]);
        self::assertResponseStatusCodeSame(201);
        $page = self::jsonNode('@id');

        self::requestJsonLd($client, 'POST', '/page_data/page_datas', ['page' => $page]);
        self::assertResponseStatusCodeSame(201);
    }

    /**
     * @return array{pageData: string, position: string, component: string, group: string}
     */
    private static function membersPageData(): array
    {
        static::bootKernel(self::MEMBERS_ONLY);
        $created = self::createPageDataWithRoute('/members/data');

        return [
            'pageData' => self::iriOf($created['pageData']),
            'position' => self::iriOf($created['position']),
            'component' => self::iriOf($created['component']),
            'group' => self::iriOf($created['group']),
        ];
    }

    private static function asAdmin(Client $client, bool $member): Client
    {
        $username = $member ? 'member' : 'admin';
        self::loginWithRoles($client, $member ? ['ROLE_ADMIN', 'ROLE_MEMBER'] : ['ROLE_ADMIN'], $username, $username . '@example.com');

        return $client;
    }

    private static function missing(string $iri): string
    {
        return substr($iri, 0, strrpos($iri, '/') + 1) . self::MISSING_ID;
    }
}
