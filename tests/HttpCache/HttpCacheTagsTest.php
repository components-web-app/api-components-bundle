<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Tests\HttpCache;

use ApiPlatform\Metadata\Exception\InvalidArgumentException;
use ApiPlatform\Metadata\Exception\OperationNotFoundException;
use ApiPlatform\Metadata\Exception\RuntimeException;
use ApiPlatform\Metadata\IriConverterInterface;
use ApiPlatform\Metadata\Operation;
use ApiPlatform\Metadata\ResourceClassResolverInterface;
use PHPUnit\Framework\TestCase;
use Silverback\ApiComponentsBundle\Entity\Core\Page;
use Silverback\ApiComponentsBundle\Entity\Core\Route;
use Silverback\ApiComponentsBundle\Entity\Core\SiteConfigParameter;
use Silverback\ApiComponentsBundle\HttpCache\HttpCacheTags;
use Silverback\ApiComponentsBundle\HttpCache\ManifestKeyResolver;

class HttpCacheTagsTest extends TestCase
{
    public function test_a_resource_is_tagged_with_its_manifest_keys_then_its_collection_then_itself(): void
    {
        $page = $this->page();

        self::assertSame(['manifest:/_/pages/l', '/_/pages', '/_/pages/l'], $this->tags()->ofResource($page));
    }

    public function test_a_resource_with_no_resource_class_has_no_tags(): void
    {
        self::assertSame([], $this->tags(classError: new InvalidArgumentException('none'))->ofResource($this->page()));
    }

    public function test_a_resource_with_no_collection_keeps_its_manifest_keys_only(): void
    {
        self::assertSame(['manifest:/_/pages/l'], $this->tags(collectionError: new OperationNotFoundException('none'))->ofResource($this->page()));
        self::assertSame(['manifest:/_/pages/l'], $this->tags(collectionError: new InvalidArgumentException('none'))->ofResource($this->page()));
    }

    public function test_a_resource_with_no_item_iri_keeps_its_collection(): void
    {
        self::assertSame(['manifest:/_/pages/l', '/_/pages'], $this->tags(itemError: new InvalidArgumentException('none'))->ofResource($this->page()));
        self::assertSame(['manifest:/_/pages/l', '/_/pages'], $this->tags(itemError: new RuntimeException('none'))->ofResource($this->page()));
    }

    public function test_without_a_manifest_key_resolver_a_resource_has_no_manifest_keys(): void
    {
        self::assertSame(['/_/pages', '/_/pages/l'], $this->tags(withManifestKeys: false)->ofResource($this->page()));
    }

    public function test_the_rendered_html_classes_match_subclasses_only_for_a_resolved_class(): void
    {
        $tags = $this->tags(renderedHtmlClasses: [SiteConfigParameter::class]);

        self::assertTrue($tags->rendersHtml(new HttpCacheTagsSiteConfigParameter()));
        self::assertFalse($tags->rendersHtml($this->page()));
        self::assertFalse($this->tags(classError: new InvalidArgumentException('none'), renderedHtmlClasses: [SiteConfigParameter::class])->rendersHtml(new HttpCacheTagsSiteConfigParameter()));
        self::assertFalse($this->tags()->rendersHtml(new HttpCacheTagsSiteConfigParameter()));
    }

    public function test_a_route_path_is_tagged_as_the_iri_of_a_route_at_that_path(): void
    {
        $iriConverter = $this->createMock(IriConverterInterface::class);
        $iriConverter->expects(self::once())->method('getIriFromResource')->with(self::callback(static fn (Route $route): bool => '/about' === $route->getPath()), 1, null, ['uri_variables' => ['id' => 'id']])->willReturn('/_/routes//about');

        self::assertSame('/_/routes//about', (new HttpCacheTags($iriConverter, $this->createStub(ResourceClassResolverInterface::class)))->ofRoutePath('/about'));
    }

    /**
     * @param array<class-string> $renderedHtmlClasses
     */
    private function tags(?\Throwable $classError = null, ?\Throwable $collectionError = null, ?\Throwable $itemError = null, bool $withManifestKeys = true, array $renderedHtmlClasses = []): HttpCacheTags
    {
        $iriConverter = $this->createStub(IriConverterInterface::class);
        $iriConverter->method('getIriFromResource')->willReturnCallback(static function (object|string $resource, int $referenceType = 1, ?Operation $operation = null) use ($collectionError, $itemError): string {
            if (\is_string($resource)) {
                return null === $collectionError ? '/_/pages' : throw $collectionError;
            }

            return null === $itemError ? '/_/pages/l' : throw $itemError;
        });
        $resourceClassResolver = $this->createStub(ResourceClassResolverInterface::class);
        $resourceClassResolver->method('getResourceClass')->willReturnCallback(static fn (object $resource): string => null === $classError ? $resource::class : throw $classError);
        $manifestKeys = $this->createStub(IriConverterInterface::class);
        $manifestKeys->method('getIriFromResource')->willReturn('/_/pages/l');

        return new HttpCacheTags($iriConverter, $resourceClassResolver, $renderedHtmlClasses, $withManifestKeys ? new ManifestKeyResolver($manifestKeys) : null);
    }

    private function page(): Page
    {
        return new Page();
    }
}

class HttpCacheTagsSiteConfigParameter extends SiteConfigParameter
{
}
