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

use Cwa\ApiBundle\Entity\Core\Page;
use Cwa\ApiBundle\Tests\Functional\FunctionalTestCase;
use Cwa\ApiBundle\Tests\Functional\Trait\AuthenticationTrait;
use Cwa\ApiBundle\Tests\Functional\Trait\LogRecordsTrait;
use Cwa\ApiBundle\Tests\Functional\Trait\PublishableTrait;
use Cwa\ApiBundle\Tests\Functional\Trait\SiteTrait;

class ToolAccessTest extends FunctionalTestCase
{
    use AuthenticationTrait;
    use LogRecordsTrait;
    use McpTrait;
    use PublishableTrait;
    use SiteTrait;

    private const array TOOLS = ['add_component', 'create_component_group', 'create_page', 'create_page_data', 'get_resource', 'list_changes', 'list_page_data_types', 'list_pages', 'list_routes', 'move_component', 'publish_component', 'reorder_component_group', 'restore_version', 'set_route_live_at', 'set_route_live_until', 'update_component', 'update_page'];

    public function test_a_cms_admin_is_offered_exactly_the_content_tools(): void
    {
        $client = self::createMcpClient();
        self::loginToMcp($client);
        $session = self::startMcpSession($client);

        $tools = self::postJsonRpc($client, '/mcp', ['jsonrpc' => '2.0', 'id' => 'list', 'method' => 'tools/list'], $session)->toArray()['result']['tools'];

        $schemas = array_column($tools, 'inputSchema', 'name');
        ksort($schemas);
        self::assertSame(self::TOOLS, array_keys($schemas));
        self::assertSame(['iri', 'fields', 'copyFiles'], array_keys($schemas['update_component']['properties']), json_encode($schemas));
        self::assertSame(['iri'], $schemas['update_component']['required']);
        self::assertSame($schemas['add_component']['properties']['copyFiles'], $schemas['update_component']['properties']['copyFiles']);
        self::assertSame(['object', 'object'], [$schemas['update_component']['properties']['copyFiles']['type'], $schemas['update_component']['properties']['copyFiles']['additionalProperties']['type']]);
        self::assertSame('object', $schemas['update_component']['properties']['fields']['type']);
        self::assertSame([['iri', 'title', 'metaDescription', 'fields'], ['iri']], [array_keys($schemas['update_page']['properties']), $schemas['update_page']['required']]);
        self::assertSame(['type'], $schemas['add_component']['required']);
        self::assertSame(['type', 'title', 'path', 'template', 'metaDescription', 'parent', 'fields'], array_keys($schemas['create_page_data']['properties']));
        self::assertSame(['type', 'title', 'path'], $schemas['create_page_data']['required']);
        self::assertSame([], $schemas['list_page_data_types']['properties'] ?? []);
        $descriptions = array_column($tools, 'description', 'name');
        self::assertStringContainsString('such as a blog article, news, an event or a product, use create_page_data instead', $descriptions['create_page']);
        self::assertStringContainsString('such as a blog article, news, an event or a product', $descriptions['create_page_data']);
    }

    public function test_every_tool_refuses_a_user_who_is_not_a_cms_admin(): void
    {
        $client = self::createMcpClient();
        self::loginToMcp($client, ['ROLE_USER_ADMIN']);
        $arguments = ['iri' => '/x', 'owner' => '/x', 'group' => '/x', 'name' => 'x', 'type' => 'x', 'reference' => 'x', 'title' => 'x', 'path' => '/x', 'layout' => '/x', 'uiComponent' => 'x', 'fields' => ['a' => 1], 'from' => ['componentPosition' => '/x'], 'to' => ['componentGroup' => '/x'], 'componentPositions' => ['/x'], 'liveAt' => 'now', 'liveUntil' => 'now', 'id' => 'x'];

        foreach (self::TOOLS as $tool) {
            self::assertSame('Access Denied.', self::accessDenial(self::callTool($client, $tool, $arguments)), $tool);
        }
    }

    public function test_the_content_write_permission_still_applies_although_no_firewall_runs_for_the_write(): void
    {
        $client = self::createMcpClient(['publishable' => ['permission' => "is_granted('ROLE_SUPER_ADMIN')", 'draft_permission' => "is_granted('ROLE_SUPER_ADMIN')"]]);
        $layout = self::iriOf(self::createLayout('main'));
        $group = self::newComponentGroup('group');
        self::persistAndFlush($group);
        self::loginToMcp($client);

        self::assertToolRefuses('Access Denied', $client, 'create_page', ['reference' => 'cardiff', 'title' => 'Cardiff', 'path' => '/cardiff', 'layout' => $layout, 'uiComponent' => 'Primary']);
        self::assertToolRefuses('You may not edit drafts of this component', $client, 'add_component', ['group' => self::iriOf($group), 'type' => 'DummyPublishableComponent', 'fields' => ['reference' => 'Cardiff']]);

        self::assertSame(0, self::countEntities(Page::class));
    }

    public function test_one_worker_keeps_the_permissions_of_each_caller_apart(): void
    {
        $client = self::createMcpClient();
        $iri = self::iriOf(self::createPublishable());
        $admin = self::createToken(self::createUser(['ROLE_CMS_ADMIN'], 'admin', 'admin@example.com'));
        $user = self::createToken(self::createUser(['ROLE_USER'], 'user', 'user@example.com'));
        $client->disableReboot();

        foreach ([[$admin, 'First', false], [$user, 'Refused', true], [$admin, 'Second', false], [$user, 'Refused', true]] as [$token, $reference, $isRefused]) {
            $client->setDefaultOptions(['base_uri' => 'http://example.com', 'headers' => ['authorization' => 'Bearer ' . $token]]);
            $session = self::startMcpSession($client);
            $tools = self::postJsonRpc($client, '/mcp', ['jsonrpc' => '2.0', 'id' => 'list', 'method' => 'tools/list'], $session)->toArray()['result']['tools'];
            $call = self::postJsonRpc($client, '/mcp', self::toolCall('update_component', ['iri' => $iri, 'fields' => ['reference' => $reference]]), $session)->toArray();

            self::assertCount($isRefused ? 0 : \count(self::TOOLS), $tools);
            self::assertSame($isRefused ? 'Access Denied.' : null, self::accessDenial($call), json_encode($call));
            if (!$isRefused) {
                self::assertSame($reference, json_decode($call['result']['content'][0]['text'], true)['reference']);
            }
        }
    }

    public function test_only_content_is_read_by_iri(): void
    {
        $client = self::createMcpClient();
        $parameter = self::iriOf(self::createSiteConfigParameter());
        $component = self::iriOf(self::createPublishable(new \DateTimeImmutable('-1 day')));
        $user = self::createUser(['ROLE_CMS_ADMIN']);
        self::addBearerToken($client, $user);
        $refused = [self::iriOf($user), '/me', $parameter, $component . '/usage', $component . '?published=true', '/_/content_health', '/_/pages', '/_/version', '/docs.jsonld', 'https://example.org/', '/nowhere', '../x', ''];

        foreach ($refused as $iri) {
            self::assertToolRefuses('is not the @id of an existing Page or PageData or Layout', $client, 'get_resource', ['iri' => $iri]);
        }
        self::assertSame($component, self::callToolSuccessfully($client, 'get_resource', ['iri' => $component])['@id']);
    }

    public function test_routes_and_pages_are_listed_and_searched(): void
    {
        $client = self::createMcpClient();
        self::createRoutedPageWithComponent('/bristol');
        self::createPage('cardiff');
        self::loginToMcp($client);

        self::assertSame(['/bristol'], array_column(self::callToolSuccessfully($client, 'list_routes', ['search' => 'bris'])['member'], 'path'));
        self::assertSame([], self::callToolSuccessfully($client, 'list_routes', ['search' => 'nowhere'])['member']);
        self::assertSame(['cardiff'], array_column(self::callToolSuccessfully($client, 'list_pages', ['search' => 'cardiff', 'isTemplate' => false])['member'], 'reference'));
        self::assertSame([], self::callToolSuccessfully($client, 'list_pages', ['isTemplate' => true])['member']);
    }

    public function test_a_call_is_logged_once_with_its_target_and_without_its_arguments(): void
    {
        $client = self::createMcpClient();
        $iri = self::iriOf(self::createPublishable());
        self::loginToMcp($client);
        $session = self::startMcpSession($client);

        foreach ([[['reference' => 'SECRET'], 200], [['nothing' => 'SECRET'], 422]] as [$fields, $status]) {
            self::postJsonRpc($client, '/mcp', self::toolCall('update_component', ['iri' => $iri, 'fields' => $fields]), $session);

            $records = array_values(array_filter(self::logRecords(), static fn ($record): bool => 'MCP tool call' === $record->message));
            self::assertCount(1, $records);
            self::assertSame('Info', $records[0]->level->name);
            self::assertSame(['user' => 'new_user', 'tool' => 'update_component', 'iri' => $iri, 'status' => $status], $records[0]->context);
            foreach (self::logRecords() as $record) {
                if ($record->level->value >= 200) {
                    self::assertStringNotContainsString('SECRET', json_encode($record->toArray()));
                }
            }
        }
    }

    public function test_a_2026_07_28_client_needs_no_session(): void
    {
        $client = self::createMcpClient();
        self::loginToMcp($client);
        $call = self::toolCall('list_pages', []);
        $call['params']['_meta'] = [
            'io.modelcontextprotocol/protocolVersion' => '2026-07-28',
            'io.modelcontextprotocol/clientInfo' => ['name' => 'test', 'version' => '1'],
            'io.modelcontextprotocol/clientCapabilities' => new \stdClass(),
        ];

        $response = self::postJsonRpc($client, '/mcp', $call, null, ['mcp-protocol-version' => '2026-07-28', 'mcp-method' => 'tools/call', 'mcp-name' => 'list_pages']);

        self::assertSame(200, $response->getStatusCode(), $response->getContent(false));
        self::assertArrayHasKey('content', $response->toArray()['result']);
        self::assertFalse($response->toArray()['result']['isError'] ?? false);
    }

    public function test_the_tools_add_nothing_to_the_api_documentation(): void
    {
        $client = self::createMcpClient();
        $documents = '';
        foreach (['/docs.jsonld' => 'application/ld+json', '/' => 'application/ld+json', '/docs.jsonopenapi' => 'application/vnd.openapi+json'] as $url => $accept) {
            $documents .= $client->request('GET', $url, ['headers' => ['accept' => $accept]])->getContent();
        }

        foreach (['ListRoutes', 'ListPages', 'CreatePage', 'UpdateComponent', 'Mcp'] as $name) {
            self::assertFalse(stripos($documents, $name), $name);
        }
    }
}
