<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Tests\Functional\Identifier;

use PHPUnit\Framework\Attributes\DataProvider;
use Silverback\ApiComponentsBundle\Entity\Core\AbstractComponent;
use Silverback\ApiComponentsBundle\Entity\Core\ComponentGroup;
use Silverback\ApiComponentsBundle\Entity\Core\ComponentPosition;
use Silverback\ApiComponentsBundle\Entity\Core\Route;
use Silverback\ApiComponentsBundle\Exception\UnresolvableRelationException;
use Silverback\ApiComponentsBundle\Tests\Functional\FunctionalTestCase;
use Silverback\ApiComponentsBundle\Tests\Functional\TestBundle\Entity\DummyComponent;
use Silverback\ApiComponentsBundle\Tests\Functional\TestBundle\Entity\PageDataWithParentTypedComponent;
use Silverback\ApiComponentsBundle\Tests\Functional\Trait\ApiRequestTrait;
use Silverback\ApiComponentsBundle\Tests\Functional\Trait\AuthenticationTrait;
use Silverback\ApiComponentsBundle\Tests\Functional\Trait\JsonTrait;
use Silverback\ApiComponentsBundle\Tests\Functional\Trait\ResourceTrait;
use Silverback\ApiComponentsBundle\Tests\Functional\Trait\SiteTrait;
use Symfony\Contracts\HttpClient\ResponseInterface;

final class UnresolvableRelationIriTest extends FunctionalTestCase
{
    use ApiRequestTrait;
    use AuthenticationTrait;
    use JsonTrait;
    use ResourceTrait;
    use SiteTrait;

    /**
     * @return iterable<string, array{string}>
     */
    public static function unresolvableIris(): iterable
    {
        yield 'a placeholder that is not a path' => ['__new__'];
        yield 'a path no route matches' => ['/no/such/route'];
        yield 'a path whose route is not an API resource' => ['/_/health'];
        yield 'an item that does not exist' => ['missing'];
        yield 'an item of another class' => ['wrong class'];
    }

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function relations(): iterable
    {
        yield 'a component position component, typed abstract' => ['position', 'POST', 'component'];
        yield 'a component position group, typed concrete' => ['position', 'POST', 'componentGroup'];
        yield 'a route page data, typed abstract' => ['route', 'POST', 'pageData'];
        yield 'a route page, typed concrete' => ['route', 'POST', 'page'];
        yield 'a page data parent page data, typed abstract' => ['pageData', 'PATCH', 'parentPageData'];
        yield 'a page data component property, typed abstract' => ['pageData', 'PATCH', 'component'];
        yield 'a page data template page, typed concrete' => ['pageData', 'PATCH', 'page'];
        yield 'a collaboration state component, typed abstract' => ['collaborationState', 'POST', 'component'];
        yield 'a collaboration state page data, typed abstract' => ['collaborationState', 'POST', 'pageData'];
    }

    /**
     * @return iterable<string, array{string, string, string, string}>
     */
    public static function relationsWithUnresolvableIris(): iterable
    {
        foreach (self::relations() as $relation => $relationArguments) {
            foreach (self::unresolvableIris() as $iri => $iriArguments) {
                yield $relation . ' given ' . $iri => [...$relationArguments, ...$iriArguments];
            }
        }
    }

    #[DataProvider('relationsWithUnresolvableIris')]
    public function test_a_relation_that_does_not_resolve_is_one_violation_at_its_field(string $resource, string $method, string $property, string $iri): void
    {
        $client = static::createClient();
        self::loginAsAdmin($client);
        [$url, $body] = self::request($resource);
        $iri = match ($iri) {
            'missing' => self::missingItemIri($property),
            'wrong class' => self::wrongClassIri($property),
            default => $iri,
        };

        $response = self::requestJsonLd($client, $method, $url, [$property => $iri] + $body);

        self::assertRelationViolation($response, $property, $iri);
    }

    public function test_a_relation_inside_a_collection_is_a_violation_at_its_index(): void
    {
        $client = static::createClient();
        self::loginAsAdmin($client);
        $component = self::iriOf(self::createComponent());
        $missing = self::missingItemIri('component');

        $response = self::requestJsonLd($client, 'POST', '/_/component_groups', ['reference' => 'unresolvable', 'location' => 'unresolvable', 'components' => [$component, $missing]]);

        self::assertRelationViolation($response, 'components[1]', $missing);
        self::assertSame(0, self::countEntities(ComponentGroup::class));
    }

    public function test_a_relation_inside_a_nested_document_is_a_violation_at_its_nested_path(): void
    {
        $client = static::createClient();
        self::loginAsAdmin($client);
        $component = self::createComponent();
        $missing = self::missingItemIri('componentGroup');

        $response = self::requestJsonLd($client, 'PATCH', self::iriOf($component), ['componentPositions' => [['componentGroup' => $missing]]]);

        self::assertRelationViolation($response, 'componentPositions[0].componentGroup', $missing);
        self::assertSame(0, self::countEntities(ComponentPosition::class));
    }

    public function test_a_route_given_a_missing_page_is_not_created(): void
    {
        $client = static::createClient();
        self::loginAsAdmin($client);

        self::requestJsonLd($client, 'POST', '/_/routes', ['path' => '/unresolvable', 'name' => 'unresolvable', 'page' => self::missingItemIri('page')]);

        self::assertResponseStatusCodeSame(422);
        self::assertSame(0, self::countEntities(Route::class));
    }

    public function test_malformed_json_stays_a_400(): void
    {
        $client = static::createClient();
        self::loginAsAdmin($client);

        self::requestJsonLd($client, 'POST', '/_/component_positions', '{"component": ');

        self::assertResponseStatusCodeSame(400);
    }

    private static function assertRelationViolation(ResponseInterface $response, string $propertyPath, string $iri): void
    {
        self::assertSame(422, $response->getStatusCode());
        self::assertStringStartsWith('application/problem+json', $response->getHeaders(false)['content-type'][0] ?? '');
        self::assertJsonNodeCount('violations', 1);
        self::assertJsonNodeSame('violations[0].propertyPath', $propertyPath);
        self::assertJsonNodeSame('violations[0].code', UnresolvableRelationException::CODE);
        self::assertJsonNodeSame('violations[0].message', \sprintf('The item "%s" does not exist.', $iri));
    }

    /**
     * @return array{string, array<string, string>}
     */
    private static function request(string $resource): array
    {
        return match ($resource) {
            'position' => ['/_/component_positions', ['componentGroup' => self::iriOf(self::createComponentGroupWithComponents(0)['group']), 'component' => self::iriOf(self::createComponent())]],
            'route' => ['/_/routes', ['path' => '/unresolvable', 'name' => 'unresolvable']],
            'pageData' => [self::iriOf(self::createPageData()), []],
            'collaborationState' => ['/_/collaboration_states', ['field' => 'html', 'state' => 'AQID', 'htmlHash' => 'abc']],
        };
    }

    private static function missingItemIri(string $property): string
    {
        $component = self::createComponent();
        $iri = self::iriOf($component);
        $replacement = match ($property) {
            'component' => '/component/dummy_components/',
            'componentGroup' => '/_/component_groups/',
            'pageData', 'parentPageData' => '/page_data/page_data_with_parent_typed_components/',
            'page' => '/_/pages/',
        };
        $manager = static::getEntityManager();
        $manager->getConnection()->delete($manager->getClassMetadata(AbstractComponent::class)->getTableName(), ['id' => (string) $component->getId()]);

        return $replacement . substr($iri, (int) strrpos($iri, '/') + 1);
    }

    private static function wrongClassIri(string $property): string
    {
        return match ($property) {
            'component' => self::iriOf(self::createComponentGroupWithComponents(0, 'wrong-class')['group']),
            default => self::iriOf(self::createComponent()),
        };
    }

    private static function createComponent(): DummyComponent
    {
        $component = new DummyComponent();
        static::persistAndFlush($component);

        return $component;
    }

    private static function createPageData(): PageDataWithParentTypedComponent
    {
        $pageData = new PageDataWithParentTypedComponent();
        $pageData->page = self::newPage('unresolvable-template', true);
        static::persistAndFlush($pageData->page, $pageData);

        return $pageData;
    }
}
