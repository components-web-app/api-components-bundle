<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Tests\Serializer\Normalizer;

use ApiPlatform\Metadata\ResourceAccessCheckerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Silverback\ApiComponentsBundle\Entity\Core\Route;
use Silverback\ApiComponentsBundle\Entity\Utility\LinkInterface;
use Silverback\ApiComponentsBundle\EventListener\Api\CacheHeadersEventListener;
use Silverback\ApiComponentsBundle\Helper\Route\RouteLiveResolver;
use Silverback\ApiComponentsBundle\Mercure\AnonymousResourceReader;
use Silverback\ApiComponentsBundle\Serializer\Normalizer\LinkNormalizer;
use Silverback\ApiComponentsBundle\Tests\Functional\TestBundle\Entity\DummyComponent;
use Silverback\ApiComponentsBundle\Tests\Functional\TestBundle\Entity\DummyNavigationLink;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Serializer\Normalizer\AbstractObjectNormalizer;
use Symfony\Component\Serializer\Normalizer\NormalizerInterface;

final class LinkNormalizerTest extends TestCase
{
    private RequestStack $requestStack;

    /**
     * @var list<array{string, string, array<string, mixed>}>
     */
    private array $accessChecks = [];

    protected function setUp(): void
    {
        $this->requestStack = new RequestStack();
    }

    public function test_only_a_link_not_already_being_normalized_is_supported(): void
    {
        $normalizer = $this->normalizer([]);
        $link = new DummyNavigationLink();

        self::assertTrue($normalizer->supportsNormalization($link));
        self::assertFalse($normalizer->supportsNormalization(new DummyComponent()));
        self::assertFalse($normalizer->supportsNormalization(['route' => null]));
        self::assertFalse($normalizer->supportsNormalization($link, null, ['LINK_NORMALIZER_ALREADY_CALLED' => [spl_object_id($link)]]));
        self::assertTrue($normalizer->supportsNormalization($link, null, ['LINK_NORMALIZER_ALREADY_CALLED' => [spl_object_id(new DummyNavigationLink())]]));
        self::assertSame([LinkInterface::class => false], $normalizer->getSupportedTypes(null));
    }

    public function test_the_link_is_not_supported_again_within_its_own_normalization(): void
    {
        $normalizer = $this->normalizer([]);
        $link = new DummyNavigationLink();
        $supportedWithin = null;
        $inner = $this->createStub(NormalizerInterface::class);
        $inner->method('normalize')->willReturnCallback(static function (object $object, ?string $format, array $context) use ($normalizer, &$supportedWithin): array {
            $supportedWithin = $normalizer->supportsNormalization($object, $format, $context);

            return ['label' => null];
        });
        $normalizer->setNormalizer($inner);

        $normalizer->normalize($link, 'jsonld', ['groups' => ['a']]);

        self::assertFalse($supportedWithin);
    }

    public function test_the_url_is_the_raw_path_when_one_is_set(): void
    {
        $link = self::link(self::route('/about'), 'https://example.org');

        self::assertSame(['route' => '/_/routes//about', 'rawPath' => 'https://example.org', 'url' => 'https://example.org'], $this->normalize($link, ['/about' => true]));
    }

    public function test_the_url_is_the_path_of_a_route_the_caller_may_read(): void
    {
        $route = self::route('/about');

        self::assertSame(['route' => '/_/routes//about', 'rawPath' => null, 'url' => '/about'], $this->normalize(self::link($route, null), ['/about' => true]));
        self::assertSame([[Route::class, "is_granted('read_route', object)", ['object' => $route]]], $this->accessChecks);
    }

    public function test_an_empty_raw_path_leaves_the_url_to_the_route(): void
    {
        self::assertSame('/about', $this->normalize(self::link(self::route('/about'), ''), ['/about' => true])['url']);
    }

    public function test_a_route_the_caller_may_not_read_is_left_out_with_its_url_when_null_values_are_skipped(): void
    {
        self::assertSame(['rawPath' => null], $this->normalize(self::link(self::route('/draft'), null), [], [AbstractObjectNormalizer::SKIP_NULL_VALUES => true]));
    }

    public function test_a_route_the_caller_may_not_read_is_null_with_its_url_when_null_values_are_written(): void
    {
        self::assertSame(['route' => null, 'rawPath' => null, 'url' => null], $this->normalize(self::link(self::route('/draft'), null), []));
    }

    public function test_a_raw_path_is_the_url_when_the_route_may_not_be_read(): void
    {
        self::assertSame(['rawPath' => '#top', 'url' => '#top'], $this->normalize(self::link(self::route('/draft'), '#top'), [], [AbstractObjectNormalizer::SKIP_NULL_VALUES => true]));
    }

    public function test_a_link_with_no_route_asks_nothing_and_has_no_url(): void
    {
        self::assertSame(['route' => null, 'rawPath' => null, 'url' => null], $this->normalize(self::link(null, null), []));
        self::assertSame([], $this->accessChecks);
    }

    public function test_a_normalization_that_writes_neither_link_field_is_left_as_it_is(): void
    {
        $normalizer = $this->normalizer(['/about' => true]);
        $inner = $this->createStub(NormalizerInterface::class);
        $inner->method('normalize')->willReturnOnConsecutiveCalls(['label' => 'About'], '/component/links/1');
        $normalizer->setNormalizer($inner);
        $link = self::link(self::route('/about'), null);

        self::assertSame(['label' => 'About'], $normalizer->normalize($link));
        self::assertSame('/component/links/1', $normalizer->normalize($link));
        self::assertSame([], $this->accessChecks);
    }

    public function test_either_link_field_alone_gives_the_url(): void
    {
        $link = self::link(self::route('/about'), null);

        self::assertSame(['route' => '/_/routes//about', 'url' => '/about'], $this->normalize($link, ['/about' => true], [], ['route' => '/_/routes//about']));
        self::assertSame(['rawPath' => null, 'url' => '/about'], $this->normalize($link, ['/about' => true], [], ['rawPath' => null]));
    }

    public function test_a_visitors_response_expires_when_the_hidden_route_goes_live(): void
    {
        $this->requestStack->push($main = new Request());
        $soon = new \DateTimeImmutable('+1 hour');

        $this->normalize(self::link(self::route('/later', new \DateTimeImmutable('+2 hours')), null), []);
        $this->normalize(self::link(self::route('/soon', $soon), null), []);
        $this->normalize(self::link(self::route('/latest', new \DateTimeImmutable('+3 hours')), null), []);

        self::assertEquals($soon, $main->attributes->get(CacheHeadersEventListener::NEXT_PUBLICATION_ATTRIBUTE));
    }

    #[DataProvider('provideRoutesThatRecordNoGoLive')]
    public function test_nothing_is_recorded_for_a_route_that_will_not_go_live_by_itself(?\DateTimeImmutable $liveAt, array $readable): void
    {
        $this->requestStack->push($main = new Request());

        $this->normalize(self::link(self::route('/route', $liveAt), null), $readable);

        self::assertFalse($main->attributes->has(CacheHeadersEventListener::NEXT_PUBLICATION_ATTRIBUTE));
    }

    public static function provideRoutesThatRecordNoGoLive(): iterable
    {
        yield 'a draft route' => [null, []];
        yield 'a live route behind route security' => [new \DateTimeImmutable('-1 hour'), []];
        yield 'a scheduled route the caller may read' => [new \DateTimeImmutable('+1 hour'), ['/route' => true]];
    }

    public function test_the_anonymous_read_for_a_mercure_update_records_nothing_on_the_writers_request(): void
    {
        $this->requestStack->push($main = new Request());
        $this->requestStack->push(new Request(attributes: [AnonymousResourceReader::REQUEST_ATTRIBUTE => true]));

        $this->normalize(self::link(self::route('/soon', new \DateTimeImmutable('+1 hour')), null), []);

        self::assertFalse($main->attributes->has(CacheHeadersEventListener::NEXT_PUBLICATION_ATTRIBUTE));
    }

    public function test_a_hidden_route_outside_a_request_is_still_left_out(): void
    {
        self::assertSame(['route' => null, 'rawPath' => null, 'url' => null], $this->normalize(self::link(self::route('/soon', new \DateTimeImmutable('+1 hour')), null), []));
    }

    /**
     * @param array<string, true>  $readable
     * @param array<string, mixed> $context
     * @param array<string, mixed> $inner
     *
     * @return array<string, mixed>
     */
    private function normalize(DummyNavigationLink $link, array $readable, array $context = [], ?array $inner = null): array
    {
        $normalizer = $this->normalizer($readable);
        $stub = $this->createStub(NormalizerInterface::class);
        $stub->method('normalize')->willReturn($inner ?? ['route' => null === $link->route ? null : '/_/routes/' . $link->route->getPath(), 'rawPath' => $link->rawPath]);
        $normalizer->setNormalizer($stub);

        $normalized = $normalizer->normalize($link, 'jsonld', $context);
        self::assertIsArray($normalized);

        return $normalized;
    }

    /**
     * @param array<string, true> $readable
     */
    private function normalizer(array $readable): LinkNormalizer
    {
        $accessChecker = $this->createStub(ResourceAccessCheckerInterface::class);
        $accessChecker->method('isGranted')->willReturnCallback(function (string $class, string $expression, array $extra) use ($readable): bool {
            $this->accessChecks[] = [$class, $expression, $extra];

            return isset($readable[$extra['object']->getPath()]);
        });

        return new LinkNormalizer($accessChecker, new RouteLiveResolver(), $this->requestStack);
    }

    private static function route(string $path, ?\DateTimeImmutable $liveAt = null): Route
    {
        return (new Route())->setPath($path)->setName($path)->setLiveAt($liveAt);
    }

    private static function link(?Route $route, ?string $rawPath): DummyNavigationLink
    {
        $link = new DummyNavigationLink();
        $link->route = $route;
        $link->rawPath = $rawPath;

        return $link;
    }
}
