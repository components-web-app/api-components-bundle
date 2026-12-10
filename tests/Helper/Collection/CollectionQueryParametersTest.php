<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Tests\Helper\Collection;

use ApiPlatform\Doctrine\Orm\State\Options;
use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\FilterInterface;
use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\GetCollection;
use ApiPlatform\Metadata\HeaderParameter;
use ApiPlatform\Metadata\Operations;
use ApiPlatform\Metadata\Parameters;
use ApiPlatform\Metadata\QueryParameter;
use ApiPlatform\Metadata\Resource\Factory\ResourceMetadataCollectionFactoryInterface;
use ApiPlatform\Metadata\Resource\ResourceMetadataCollection;
use ApiPlatform\State\Pagination\Pagination;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Silverback\ApiComponentsBundle\Entity\Component\Collection;
use Silverback\ApiComponentsBundle\Helper\Collection\CollectionQueryParameters;
use Silverback\ApiComponentsBundle\Helper\Collection\GetCollectionOperationFinder;
use Silverback\ApiComponentsBundle\Mcp\ToolRequest;
use Silverback\ApiComponentsBundle\Tests\Functional\TestBundle\Entity\DummyComponent;
use Silverback\ApiComponentsBundle\Tests\Functional\TestBundle\Entity\DummyResourceWithFilters;
use Silverback\ApiComponentsBundle\Tests\Functional\TestBundle\Entity\User;
use Silverback\ApiComponentsBundle\Utility\ApiResourceRouteFinder;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Routing\Exception\ResourceNotFoundException;
use Symfony\Component\Routing\RouterInterface;

final class CollectionQueryParametersTest extends TestCase
{
    private string $resourceClass = DummyComponent::class;
    private RequestStack $requestStack;
    /** @var list<string> */
    private array $describedClasses = [];

    protected function setUp(): void
    {
        $this->requestStack = new RequestStack();
        $this->requestStack->push(Request::create('/page'));
    }

    public function test_a_collection_with_no_resource_iri_lists_no_query_parameters(): void
    {
        self::assertSame([], $this->queryParameters(new GetCollection())->of((new Collection())->setResourceIri(null)));
    }

    public function test_a_resource_iri_that_matches_no_resource_lists_no_query_parameters(): void
    {
        $router = $this->createStub(RouterInterface::class);
        $router->method('match')->willThrowException(new ResourceNotFoundException());

        self::assertSame([], $this->queryParameters(new GetCollection(), router: $router)->of($this->collection()));
    }

    public function test_a_resource_with_no_get_collection_operation_lists_no_query_parameters(): void
    {
        self::assertSame([], $this->queryParameters(new Get())->of($this->collection()));
    }

    public function test_the_filters_parameters_and_pagination_are_listed_sorted_and_once(): void
    {
        $operation = new GetCollection(
            filters: ['app.reference_filter', 'app.missing_filter'],
            parameters: new Parameters([
                'search' => new QueryParameter(),
                'reference' => new QueryParameter(property: 'reference'),
                'page' => new QueryParameter(property: 'page'),
                'hidden' => new QueryParameter(hydra: false),
                'X-Header' => new HeaderParameter(),
            ]),
        );

        self::assertSame(['hidden', 'page', 'reference', 'search', 'tags', 'tags[]'], $this->queryParameters($operation)->of($this->collection()));
        self::assertSame([DummyComponent::class], $this->describedClasses);
    }

    public function test_a_parameter_whose_filter_is_a_service_is_listed_as_hydra_names_its_variables(): void
    {
        $operation = new GetCollection(parameters: new Parameters([
            'q' => new QueryParameter(filter: 'app.title_filter', property: 'title'),
        ]));

        self::assertSame(['page', 'q', 'q[exact]'], $this->queryParameters($operation)->of($this->collection()));
    }

    public function test_the_filters_describe_the_entity_class_of_the_state_options(): void
    {
        $operation = new GetCollection(filters: ['app.reference_filter'], stateOptions: new Options(entityClass: DummyResourceWithFilters::class));

        self::assertSame(['page', 'reference', 'tags', 'tags[]'], $this->queryParameters($operation)->of($this->collection()));
        self::assertSame([DummyResourceWithFilters::class], $this->describedClasses);
    }

    /**
     * @param array<string, mixed> $options
     * @param list<string>         $expected
     */
    #[DataProvider('paginations')]
    public function test_only_the_pagination_parameters_the_operation_applies_are_listed(GetCollection $operation, array $options, array $expected): void
    {
        self::assertSame($expected, $this->queryParameters($operation, $options)->of($this->collection()));
    }

    /**
     * @return iterable<string, array{GetCollection, array<string, mixed>, list<string>}>
     */
    public static function paginations(): iterable
    {
        $everything = ['client_enabled' => true, 'client_items_per_page' => true, 'client_partial' => true];
        $names = ['page_parameter_name' => 'p', 'enabled_parameter_name' => 'paged', 'items_per_page_parameter_name' => 'perPage', 'partial_parameter_name' => 'part'];

        yield 'the defaults' => [new GetCollection(), [], ['page']];
        yield 'pagination disabled' => [new GetCollection(), ['enabled' => false], []];
        yield 'pagination disabled by the operation' => [new GetCollection(paginationEnabled: false), [], []];
        yield 'pagination disabled by the operation and a client that may enable it' => [new GetCollection(paginationEnabled: false, paginationClientEnabled: true), [], ['page', 'pagination']];
        yield 'everything the client may set, with their configured names' => [new GetCollection(), [...$everything, ...$names], ['p', 'paged', 'part', 'perPage']];
        yield 'everything the operation lets the client set' => [new GetCollection(paginationClientEnabled: true, paginationClientItemsPerPage: true, paginationClientPartial: true), [], ['itemsPerPage', 'page', 'pagination', 'partial']];
        yield 'nothing the operation lets the client set' => [new GetCollection(paginationClientEnabled: false, paginationClientItemsPerPage: false, paginationClientPartial: false), $everything, ['page']];
        yield 'enabled by the operation' => [new GetCollection(paginationEnabled: true), ['enabled' => false], ['page']];
    }

    public function test_a_tool_lists_the_query_parameters_of_content(): void
    {
        $this->markToolRead();

        self::assertSame(['page'], $this->queryParameters(new GetCollection())->of($this->collection()));
    }

    public function test_a_tool_gets_no_query_parameters_for_a_listing_of_anything_but_content(): void
    {
        $this->resourceClass = User::class;
        self::assertSame(['page'], $this->queryParameters(new GetCollection())->of($this->collection()));

        $this->markToolRead();

        self::assertSame([], $this->queryParameters(new GetCollection())->of($this->collection()));
    }

    private function markToolRead(): void
    {
        $subRequest = Request::create('/component');
        ToolRequest::mark($this->requestStack->getMainRequest(), $subRequest);
        $this->requestStack->push($subRequest);
    }

    private function collection(): Collection
    {
        return (new Collection())->setResourceIri('/listed');
    }

    /**
     * @param array<string, mixed> $paginationOptions
     */
    private function queryParameters(object $operation, array $paginationOptions = [], ?RouterInterface $router = null): CollectionQueryParameters
    {
        if (null === $router) {
            $router = $this->createStub(RouterInterface::class);
            $router->method('match')->willReturnCallback(fn (string $iri): array => '/listed' === $iri ? ['_api_resource_class' => $this->resourceClass, '_api_operation_name' => 'listed'] : throw new ResourceNotFoundException());
        }

        $factory = $this->createStub(ResourceMetadataCollectionFactoryInterface::class);
        $factory->method('create')->willReturn(new ResourceMetadataCollection($this->resourceClass, [
            (new ApiResource(class: $this->resourceClass))->withOperations(new Operations(['listed' => $operation])),
        ]));

        return new CollectionQueryParameters(
            new ApiResourceRouteFinder($router),
            new GetCollectionOperationFinder($factory),
            new ServiceLocator([
                'app.reference_filter' => fn (): FilterInterface => $this->filter(['reference' => ['property' => 'reference'], 'tags' => ['property' => 'tags'], 'tags[]' => ['property' => 'tags']]),
                'app.title_filter' => fn (): FilterInterface => $this->filter(['title' => ['property' => 'title'], 'title[exact]' => ['property' => 'title'], 'title[]' => ['property' => 'title'], 'other' => ['property' => 'other'], 'unnamed' => []]),
            ]),
            new Pagination($paginationOptions),
            $this->requestStack,
        );
    }

    /**
     * @param array<string, array<string, mixed>> $description
     */
    private function filter(array $description): FilterInterface
    {
        return new class($description, $this->describedClasses) implements FilterInterface {
            /**
             * @param array<string, array<string, mixed>> $description
             * @param list<string>                        $describedClasses
             */
            public function __construct(private readonly array $description, private array &$describedClasses)
            {
            }

            public function getDescription(string $resourceClass): array
            {
                $this->describedClasses[] = $resourceClass;

                return $this->description;
            }
        };
    }
}
