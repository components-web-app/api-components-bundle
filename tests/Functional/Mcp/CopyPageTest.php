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

use ApiPlatform\Test\Client;
use PHPUnit\Framework\Attributes\DataProvider;
use Silverback\ApiComponentsBundle\Fixture\CwaFixtureBuilder;
use Silverback\ApiComponentsBundle\Tests\Functional\FunctionalTestCase;
use Silverback\ApiComponentsBundle\Tests\Functional\TestBundle\Entity\DummyHtmlContent;
use Silverback\ApiComponentsBundle\Tests\Functional\TestBundle\Entity\DummyPublishableComponent;
use Silverback\ApiComponentsBundle\Tests\Functional\Trait\ApiRequestTrait;
use Silverback\ApiComponentsBundle\Tests\Functional\Trait\AuthenticationTrait;
use Silverback\ApiComponentsBundle\Tests\Functional\Trait\CwaFixtureTrait;

class CopyPageTest extends FunctionalTestCase
{
    use ApiRequestTrait;
    use AuthenticationTrait;
    use CwaFixtureTrait;
    use McpTrait;

    public static function routePrefixes(): iterable
    {
        yield 'no prefix' => [''];
        yield 'the prefix of the template' => ['/_api'];
    }

    #[DataProvider('routePrefixes')]
    public function test_an_assistant_makes_a_page_like_this_one_for_the_cardiff_shop(string $prefix): void
    {
        $client = self::createMcpClient([], $prefix);
        $endpoint = $prefix . '/mcp';
        self::buildSite(static function (CwaFixtureBuilder $cwa): void {
            $intro = $cwa->publish(new DummyPublishableComponent(), new \DateTimeImmutable('-1 day'));
            $intro->reference = 'Our Bristol shop';
            $intro->uiClassNames = ['wide'];
            $container = new DummyHtmlContent();
            $container->html = 'Bristol opening hours';
            $nested = new DummyHtmlContent();
            $nested->html = 'Bristol parking';
            $cwa->component($container)->group('rows', [DummyHtmlContent::class], static function ($group) use ($nested): void {
                $group->add($nested);
            });
            $cwa->layout('main', 'Main');
            $page = $cwa->page('bristol', 'Shop', 'main', route: '/shops/bristol', uiClassNames: ['shop']);
            $page->title('Bristol shop')->group('primary', static function ($group) use ($intro, $container): void {
                $group->add($intro)->add($container);
            }, allow: [DummyPublishableComponent::class, DummyHtmlContent::class], max: 5);
        });
        self::loginToMcp($client);

        $routes = self::callToolSuccessfully($client, 'list_routes', ['search' => 'bristol'], $endpoint);
        $originalIri = $routes['member'][0]['page'];
        $before = self::readTree($client, $originalIri, $endpoint);
        $publicBefore = self::publicManifest($prefix, '/shops/bristol');
        $original = $before['resource'];

        $copy = self::callToolSuccessfully($client, 'create_page', [
            'reference' => 'cardiff',
            'title' => 'Cardiff shop',
            'path' => '/shops/cardiff',
            'layout' => $original['layout'],
            'uiComponent' => $original['uiComponent'],
            'uiClassNames' => $original['uiClassNames'],
        ], $endpoint);
        self::copyGroups($client, $before['groups'], $copy['@id'], $endpoint);

        $copied = self::readTree($client, $copy['@id'], $endpoint);
        self::assertSame(self::withoutShop(self::describe($before)), self::withoutShop(self::describe($copied)));
        self::assertSame(['Our Cardiff shop', 'Cardiff opening hours', 'Cardiff parking'], self::texts($copied));
        self::assertSame([], array_intersect(self::componentIris($before), self::componentIris($copied)));
        self::assertCount(3, self::componentIris($copied));

        self::assertSame($before, self::readTree($client, $originalIri, $endpoint));
        self::assertSame($publicBefore, self::publicManifest($prefix, '/shops/bristol'));

        $visitor = static::createClient();
        foreach ([$prefix . '/_/routes//shops/cardiff', $prefix . '/_/resource_manifest//shops/cardiff'] as $hiddenUrl) {
            self::assertSame(404, self::requestJsonLd($visitor, 'GET', $hiddenUrl)->getStatusCode(), $hiddenUrl);
        }
        foreach ([$copy['@id'], ...self::componentIris($copied)] as $hiddenUrl) {
            self::assertContains(self::requestJsonLd($visitor, 'GET', $hiddenUrl)->getStatusCode(), [401, 404], $hiddenUrl);
        }
        self::assertStringNotContainsString('ardiff', self::requestJsonLd($visitor, 'GET', $prefix . '/_/routes')->getContent());
        self::assertStringNotContainsString('ardiff', self::requestJsonLd($visitor, 'GET', $prefix . '/_/pages')->getContent());

        $route = self::callToolSuccessfully($client, 'get_resource', ['iri' => $prefix . '/_/routes//shops/cardiff'], $endpoint);
        self::assertSame($copy['@id'], $route['page']);
        self::assertNull($route['liveAt'] ?? null);
    }

    private static function copyGroups(Client $client, array $groups, string $owner, string $endpoint): void
    {
        foreach ($groups as $group) {
            $settings = array_intersect_key($group['resource'], array_flip(['allowedComponents', 'maxComponents']));
            $name = strstr($group['resource']['reference'], '_', true);
            $newGroup = self::callToolSuccessfully($client, 'create_component_group', ['owner' => $owner, 'name' => $name] + $settings, $endpoint);
            self::assertSame($name . '_' . $owner, $newGroup['reference']);

            foreach ($group['components'] as $component) {
                $fields = array_intersect_key($component['resource'], array_flip(['reference', 'html', 'uiComponent', 'uiClassNames']));
                $fields = json_decode(str_replace('Bristol', 'Cardiff', json_encode($fields)), true);
                $newComponent = self::callToolSuccessfully($client, 'add_component', ['group' => $newGroup['@id'], 'type' => $component['resource']['@type'], 'fields' => $fields], $endpoint);
                self::copyGroups($client, $component['groups'], $newComponent['@id'], $endpoint);
            }
        }
    }

    private static function readTree(Client $client, string $iri, string $endpoint): array
    {
        $resource = self::read($client, $iri, $endpoint);
        $groups = [];
        foreach ($resource['componentGroups'] ?? [] as $groupIri) {
            $group = self::read($client, \is_array($groupIri) ? $groupIri['@id'] : $groupIri, $endpoint);
            $components = [];
            foreach ($group['componentPositions'] as $position) {
                $components[] = self::readTree($client, self::read($client, $position, $endpoint)['component'], $endpoint);
            }
            $groups[] = ['resource' => $group, 'components' => $components];
        }

        return ['resource' => $resource, 'groups' => $groups];
    }

    private static function read(Client $client, string $iri, string $endpoint): array
    {
        $resource = self::callToolSuccessfully($client, 'get_resource', ['iri' => $iri], $endpoint);
        unset($resource['_metadata']);

        return $resource;
    }

    private static function describe(array $tree): array
    {
        return [
            'resource' => array_intersect_key($tree['resource'], array_flip(['@type', 'layout', 'uiComponent', 'uiClassNames', 'html'])),
            'groups' => array_map(static fn (array $group): array => [
                'name' => strstr($group['resource']['reference'], '_', true),
                'allowedComponents' => $group['resource']['allowedComponents'] ?? null,
                'maxComponents' => $group['resource']['maxComponents'] ?? null,
                'components' => array_map(self::describe(...), $group['components']),
            ], $tree['groups']),
        ];
    }

    private static function withoutShop(array $description): string
    {
        return str_replace(['Bristol', 'Cardiff'], 'SHOP', json_encode($description));
    }

    /**
     * @return list<array<string, mixed>>
     */
    private static function components(array $tree): array
    {
        $components = [];
        foreach ($tree['groups'] as $group) {
            foreach ($group['components'] as $component) {
                array_push($components, $component['resource'], ...self::components($component));
            }
        }

        return $components;
    }

    private static function componentIris(array $tree): array
    {
        return array_column(self::components($tree), '@id');
    }

    private static function texts(array $tree): array
    {
        return array_map(static fn (array $component): string => $component['html'] ?? $component['reference'], self::components($tree));
    }

    private static function publicManifest(string $prefix, string $path): array
    {
        return self::requestJsonLd(static::createClient(), 'GET', $prefix . '/_/resource_manifest/' . $path)->toArray()['resource_iris'];
    }
}
