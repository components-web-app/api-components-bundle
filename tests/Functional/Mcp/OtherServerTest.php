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
use Cwa\ApiBundle\Entity\Core\Page;
use Cwa\ApiBundle\Tests\Functional\FunctionalTestCase;
use Cwa\ApiBundle\Tests\Functional\Trait\AuthenticationTrait;
use Cwa\ApiBundle\Tests\Functional\Trait\SiteTrait;
use PHPUnit\Framework\Attributes\DataProvider;

class OtherServerTest extends FunctionalTestCase
{
    use AuthenticationTrait;
    use McpTrait;
    use SignInTrait;
    use SiteTrait;

    private const string OTHER = '/other-mcp';

    /**
     * @return iterable<string, array{bool}>
     */
    public static function signIn(): iterable
    {
        yield 'sign-in on' => [true];
        yield 'sign-in off' => [false];
    }

    #[DataProvider('signIn')]
    public function test_no_content_tool_is_listed_or_run_by_another_server(bool $isSignInEnabled): void
    {
        $client = $isSignInEnabled ? self::createSignInClient() : self::createMcpClient();
        $layout = self::iriOf(self::createLayout('main'));
        self::signInAs($client, self::createUser(['ROLE_SUPER_ADMIN']));

        foreach ([
            'list_pages' => [],
            'list_routes' => [],
            'list_page_data_types' => [],
            'get_resource' => ['iri' => $layout],
            'create_page' => ['reference' => 'a', 'title' => 'A', 'path' => '/a', 'layout' => $layout, 'uiComponent' => 'Primary'],
            'create_page_data' => ['type' => 'AnnouncementPageData', 'title' => 'A', 'path' => '/announcements/a'],
            'create_component_group' => ['owner' => $layout, 'name' => 'a'],
            'add_component' => ['group' => $layout, 'type' => 'a', 'fields' => ['a' => 1]],
            'update_component' => ['iri' => $layout, 'fields' => ['a' => 1]],
            'update_page' => ['iri' => $layout, 'title' => 'A'],
        ] as $name => $arguments) {
            self::assertSame('Access Denied.', self::accessDenial(self::callTool($client, $name, $arguments, self::OTHER)), $name);
        }
        self::assertSame(0, self::countEntities(Page::class));
        self::assertSame(['greet'], self::listTools($client, self::OTHER));
    }

    #[DataProvider('signIn')]
    public function test_an_application_keeps_its_own_server_and_tools(bool $isSignInEnabled): void
    {
        $client = $isSignInEnabled ? self::createSignInClient() : self::createMcpClient();
        self::signInAs($client, self::createUser(['ROLE_USER']));

        self::assertSame(['greet'], self::listTools($client, self::OTHER));
        self::assertSame('Hello from the application', self::callTool($client, 'greet', [], self::OTHER)['result']['content'][0]['text'] ?? null);
    }

    /**
     * @return list<string>
     */
    private static function listTools(Client $client, string $endpoint): array
    {
        $session = self::startMcpSession($client, $endpoint);

        return array_column(self::postJsonRpc($client, $endpoint, ['jsonrpc' => '2.0', 'id' => 'list', 'method' => 'tools/list'], $session)->toArray()['result']['tools'], 'name');
    }
}
