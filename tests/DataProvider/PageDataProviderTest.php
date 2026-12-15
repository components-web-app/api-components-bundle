<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Tests\DataProvider;

use ApiPlatform\Metadata\Exception\ItemNotFoundException;
use ApiPlatform\Metadata\IriConverterInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Silverback\ApiComponentsBundle\DataProvider\PageDataProvider;
use Silverback\ApiComponentsBundle\Entity\Core\Page;
use Silverback\ApiComponentsBundle\Entity\Core\Route;
use Silverback\ApiComponentsBundle\Metadata\Provider\PageDataMetadataProvider;
use Silverback\ApiComponentsBundle\Repository\Core\AbstractPageDataRepository;
use Silverback\ApiComponentsBundle\Repository\Core\RouteRepository;
use Silverback\ApiComponentsBundle\Tests\Functional\TestBundle\Entity\PageData;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;

class PageDataProviderTest extends TestCase
{
    private Request $request;

    protected function setUp(): void
    {
        $this->request = new Request();
        $this->request->headers->set('path', 'https://example.com/path?query=1');
        $this->request->attributes->set('_resources', ['/existing' => '/existing']);
    }

    public function test_a_readable_route_resolves_its_page_data_and_tags_the_response(): void
    {
        $pageData = new PageData();
        $route = (new Route())->setPath('/path')->setPageData($pageData);

        self::assertSame($pageData, $this->provider($route, null, ['read_route'])->getPageData());
        $this->assertResolvedWithTags(['/existing' => '/existing', '/_/routes//path' => '/_/routes//path']);
    }

    public function test_a_percent_encoded_path_resolves_the_route_it_decodes_to(): void
    {
        $this->request->headers->set('path', '/p%61th');
        $pageData = new PageData();

        self::assertSame($pageData, $this->provider((new Route())->setPath('/path')->setPageData($pageData), null, ['read_route'])->getPageData());
    }

    public function test_a_readable_route_with_no_page_data_is_resolved(): void
    {
        $route = (new Route())->setPath('/path')->setPage(new Page());

        self::assertNull($this->provider($route, null, ['read_route'])->getPageData());
        $this->assertResolvedWithTags(['/existing' => '/existing', '/_/routes//path' => '/_/routes//path']);
    }

    public function test_readable_page_data_found_by_iri_is_resolved_and_tagged_with_its_route(): void
    {
        $pageData = new PageData();
        $pageData->setRoute((new Route())->setPath('/routed'));

        self::assertSame($pageData, $this->provider(null, $pageData, ['read_routable'])->getPageData());
        $this->assertResolvedWithTags(['/existing' => '/existing', '/_/routes//routed' => '/_/routes//routed']);
    }

    public function test_readable_page_data_with_no_route_tags_the_response_with_itself(): void
    {
        $pageData = new PageData();

        self::assertSame($pageData, $this->provider(null, $pageData, ['read_routable'])->getPageData());
        $this->assertResolvedWithTags(['/existing' => '/existing', '/page_data' => '/page_data']);
    }

    /**
     * @return iterable<string, array{?Route, ?object, list<string>}>
     */
    public static function unreadablePaths(): iterable
    {
        yield 'a path nothing has' => [null, null, ['read_route', 'read_routable']];
        yield 'a route the caller may not read' => [(new Route())->setPath('/path')->setPageData(new PageData()), null, ['read_routable']];
        yield 'page data the caller may not read' => [null, new PageData(), ['read_route']];
        yield 'the iri of a resource which is not page data' => [null, new Page(), ['read_route', 'read_routable']];
    }

    /**
     * @param list<string> $granted
     */
    #[DataProvider('unreadablePaths')]
    public function test_a_path_the_caller_may_not_read_is_unresolved_exactly_as_one_nothing_has(?Route $route, ?object $resource, array $granted): void
    {
        self::assertNull($this->provider($route, $resource, $granted)->getPageData());
        self::assertTrue($this->request->attributes->get(PageDataProvider::UNRESOLVED_PATH_ATTRIBUTE));
        self::assertSame(['/existing' => '/existing'], $this->request->attributes->get('_resources'));
    }

    /**
     * @param array<string, string> $tags
     */
    private function assertResolvedWithTags(array $tags): void
    {
        self::assertFalse($this->request->attributes->has(PageDataProvider::UNRESOLVED_PATH_ATTRIBUTE));
        self::assertSame($tags, $this->request->attributes->get('_resources'));
    }

    /**
     * @param list<string> $granted
     */
    private function provider(?Route $route, ?object $resource, array $granted): PageDataProvider
    {
        $requestStack = new RequestStack();
        $requestStack->push($this->request);
        $routeRepository = $this->createStub(RouteRepository::class);
        $routeRepository->method('findOneByIdOrPath')->willReturnCallback(static fn (string $path): ?Route => '/path' === $path ? $route : null);
        $iriConverter = $this->createStub(IriConverterInterface::class);
        $iriConverter->method('getResourceFromIri')->willReturnCallback(static fn (): object => $resource ?? throw new ItemNotFoundException());
        $iriConverter->method('getIriFromResource')->willReturnCallback(static fn (Route|PageData $resource): string => $resource instanceof Route ? '/_/routes/' . $resource->getPath() : '/page_data');
        $security = $this->createStub(Security::class);
        $security->method('isGranted')->willReturnCallback(static fn (string $attribute): bool => \in_array($attribute, $granted, true));

        return new PageDataProvider($requestStack, $routeRepository, $iriConverter, $this->createStub(PageDataMetadataProvider::class), $this->createStub(AbstractPageDataRepository::class), $security);
    }
}
