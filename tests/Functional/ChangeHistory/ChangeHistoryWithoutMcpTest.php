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

use Silverback\ApiComponentsBundle\Tests\Functional\Component\ComponentSiteTrait;
use Silverback\ApiComponentsBundle\Tests\Functional\FunctionalTestCase;
use Silverback\ApiComponentsBundle\Tests\Functional\TestBundle\Entity\DummyHtmlContent;
use Silverback\ApiComponentsBundle\Tests\Functional\Trait\ApiRequestTrait;
use Silverback\ApiComponentsBundle\Tests\Functional\Trait\AuthenticationTrait;
use Silverback\ApiComponentsBundle\Tests\Functional\Trait\ResourceTrait;
use Silverback\ApiComponentsBundle\Tests\Functional\Trait\SiteTrait;
use Symfony\AI\McpBundle\McpBundle;

final class ChangeHistoryWithoutMcpTest extends FunctionalTestCase
{
    use ApiRequestTrait;
    use AuthenticationTrait;
    use ChangeHistoryTrait;
    use ComponentSiteTrait;
    use ResourceTrait;
    use SiteTrait;

    public function test_the_change_history_lists_previews_and_restores_with_the_mcp_tools_off(): void
    {
        $client = self::createHistoryClient();
        self::assertNotContains(McpBundle::class, array_map(static fn (object $bundle): string => $bundle::class, static::$kernel->getBundles()));
        self::loginAsAdmin($client);
        $component = self::iriOf(self::createRoutedPageWithComponent('/without-mcp', new DummyHtmlContent())['component']);
        self::clearHistory();
        static::rebootKernel();
        self::requestJsonLd($client, 'PATCH', $component, ['html' => '<p>First</p>']);
        self::loginWithRoles($client, ['ROLE_ADMIN'], 'someone_else', 'else@example.com');
        self::requestJsonLd($client, 'PATCH', $component, ['html' => '<p>Second</p>']);
        [, $first] = self::entriesFor($client, $component);

        self::assertSame(['@id', 'username'], array_keys($first['user']));
        self::assertSame(['html' => ['now' => '<p>Second</p>', 'restored' => '<p>First</p>']], self::previewRestore($client, $first['id'])->toArray()['changes']);
        $response = self::restore($client, $first['id']);

        self::assertSame(200, $response->getStatusCode(), $response->getContent(false));
        self::assertSame('<p>First</p>', self::findByIri($component)->html);
        self::assertSame(['restore', 'update', 'update'], array_column(self::entriesFor($client, $component), 'kind'));
    }
}
