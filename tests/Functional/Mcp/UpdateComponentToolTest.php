<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Tests\Functional\Mcp;

use Silverback\ApiComponentsBundle\Tests\Functional\FunctionalTestCase;
use Silverback\ApiComponentsBundle\Tests\Functional\TestBundle\Entity\DummyPublishableComponent;
use Silverback\ApiComponentsBundle\Tests\Functional\TestBundle\Stub\HubStub;
use Silverback\ApiComponentsBundle\Tests\Functional\Trait\ApiRequestTrait;
use Silverback\ApiComponentsBundle\Tests\Functional\Trait\AuthenticationTrait;
use Silverback\ApiComponentsBundle\Tests\Functional\Trait\CacheTagsTrait;
use Silverback\ApiComponentsBundle\Tests\Functional\Trait\MercureTrait;
use Silverback\ApiComponentsBundle\Tests\Functional\Trait\PublishableTrait;
use Symfony\Component\Mercure\Update;

class UpdateComponentToolTest extends FunctionalTestCase
{
    use ApiRequestTrait;
    use AuthenticationTrait;
    use CacheTagsTrait;
    use McpTrait;
    use MercureTrait;
    use PublishableTrait;

    public function test_a_published_component_gets_a_draft_and_its_live_row_is_unchanged(): void
    {
        $client = self::createMcpClient();
        $published = self::createPublishable(new \DateTimeImmutable('-1 day'));
        $iri = self::iriOf($published);
        self::loginToMcp($client);

        $draft = self::callToolSuccessfully($client, 'update_component', ['iri' => $iri, 'fields' => ['reference' => 'Cardiff']]);

        self::assertNotSame($iri, $draft['@id']);
        self::assertSame('Cardiff', $draft['reference']);
        self::assertSame($iri, $draft['publishedResource']);
        self::assertFalse($draft['_metadata']['publishable']['published']);
        $live = self::getEntityManager()->find(DummyPublishableComponent::class, $published->getId());
        self::assertSame('is_published', $live->reference);
        self::assertSame('Cardiff', $live->getDraftResource()->reference);
        self::assertNull($live->getDraftResource()->getPublishedAt());
    }

    public function test_an_invalid_value_is_a_tool_error_naming_the_field(): void
    {
        $client = self::createMcpClient();
        $published = self::createPublishable(new \DateTimeImmutable('-1 day'));
        self::loginToMcp($client);

        self::assertToolRefuses('uiComponent: This value is too long.', $client, 'update_component', ['iri' => self::iriOf($published), 'fields' => ['uiComponent' => str_repeat('a', 256)]]);

        self::assertSame(1, self::countEntities(DummyPublishableComponent::class));
    }

    public function test_the_purges_and_mercure_updates_are_those_of_the_same_rest_patch(): void
    {
        $client = self::createMcpClient();
        [$overRest, $overMcp] = [self::newPublishable(new \DateTimeImmutable('-1 day')), self::newPublishable(new \DateTimeImmutable('-1 day'))];
        self::persistAndFlush($overRest, $overMcp);
        [$restIri, $mcpIri] = [self::iriOf($overRest), self::iriOf($overMcp)];
        self::loginToMcp($client);
        $session = self::startMcpSession($client);
        $client->enableProfiler();

        HubStub::clearPublished();
        $rest = self::requestJsonLd($client, 'PATCH', $restIri, ['reference' => 'Cardiff'])->toArray();
        $expected = self::propagated([$restIri => 'PUBLISHED', $rest['@id'] => 'DRAFT']);

        HubStub::clearPublished();
        $client->enableProfiler();
        $message = self::postJsonRpc($client, '/mcp', self::toolCall('update_component', ['iri' => $mcpIri, 'fields' => ['reference' => 'Cardiff']]), $session)->toArray();
        $draft = json_decode($message['result']['content'][0]['text'], true);

        self::assertNotEmpty($expected['purged']);
        self::assertNotEmpty($expected['mercure']);
        self::assertSame($expected, self::propagated([$mcpIri => 'PUBLISHED', $draft['@id'] => 'DRAFT']));
    }

    public function test_a_user_who_is_not_an_admin_sees_no_tools_and_is_refused(): void
    {
        $client = self::createMcpClient();
        $published = self::createPublishable(new \DateTimeImmutable('-1 day'));
        $iri = self::iriOf($published);
        self::loginToMcp($client, ['ROLE_USER']);
        $session = self::startMcpSession($client);

        $tools = self::postJsonRpc($client, '/mcp', ['jsonrpc' => '2.0', 'id' => 'list', 'method' => 'tools/list'], $session)->toArray();
        $call = self::callTool($client, 'update_component', ['iri' => $iri, 'fields' => ['reference' => 'Cardiff']]);

        self::assertSame([], $tools['result']['tools']);
        self::assertSame('Access Denied.', $call['error']['message']);
        self::assertSame(1, self::countEntities(DummyPublishableComponent::class));
    }

    public function test_an_anonymous_caller_is_refused(): void
    {
        $client = self::createMcpClient();

        $response = self::postJsonRpc($client, '/mcp', self::toolCall('update_component', ['iri' => '/x', 'fields' => []]));

        self::assertSame(401, $response->getStatusCode());
    }

    /**
     * @param array<string, string> $names
     *
     * @return array{purged: list<string>, mercure: list<string>}
     */
    private static function propagated(array $names): array
    {
        $purged = array_unique(array_map(static fn (string $tag): string => strtr($tag, $names), self::purgedCacheTags()));
        sort($purged);
        $mercure = array_map(static fn (Update $update): string => preg_replace(
            ['#genid\\\\?/[0-9a-f]+#', '#\d{4}-\d\d-\d\dT[^"]+#', '#component_positions\\\\?/[0-9a-f-]+#'],
            ['genid', 'DATE', 'POSITION'],
            strtr(json_encode([$update->isPrivate(), $update->getTopics(), json_decode($update->getData(), true)], \JSON_UNESCAPED_SLASHES), $names),
        ), self::mercureUpdates());

        return ['purged' => $purged, 'mercure' => $mercure];
    }
}
