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

use ApiPlatform\Metadata\IriConverterInterface;
use ApiPlatform\Metadata\ResourceAccessCheckerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Ramsey\Uuid\Uuid;
use Silverback\ApiComponentsBundle\Entity\Core\Page;
use Silverback\ApiComponentsBundle\Entity\Core\Route;
use Silverback\ApiComponentsBundle\Helper\Route\RouteLiveResolver;
use Silverback\ApiComponentsBundle\HttpCache\CwaTagCollector;
use Silverback\ApiComponentsBundle\HttpCache\ResponseExpiry;
use Silverback\ApiComponentsBundle\Security\Voter\RouteVoter;
use Silverback\ApiComponentsBundle\Serializer\Normalizer\RouteNormalizer;
use Silverback\ApiComponentsBundle\Serializer\ResourceMetadata\ResourceMetadataProvider;
use Silverback\ApiComponentsBundle\Tests\Functional\TestBundle\Entity\PageData;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Security\Core\Authentication\Token\NullToken;
use Symfony\Component\Security\Core\Authorization\Voter\VoterInterface;
use Symfony\Component\Serializer\Exception\CircularReferenceException;
use Symfony\Component\Serializer\Normalizer\AbstractNormalizer;
use Symfony\Component\Serializer\Normalizer\NormalizerInterface;

class RouteNormalizerTest extends TestCase
{
    private const string FUTURE = '2999-01-01T00:00:00+00:00';

    private ?Page $seenPage = null;

    private ?PageData $seenPageData = null;

    /**
     * @var list<array{Route, ?Page, ?PageData}>
     */
    private array $pagesSeenOn = [];

    public function test_a_redirecting_route_carries_its_final_path(): void
    {
        $route = $this->route('/old')->setRedirect($this->route('/new'));

        self::assertSame('/new', $this->normalize($route)['redirectPath']);
    }

    public function test_a_redirecting_route_in_a_manifest_carries_no_redirect_path(): void
    {
        $route = $this->route('/old')->setRedirect($this->route('/new'));

        self::assertArrayNotHasKey('redirectPath', $this->normalize($route, context: [CwaTagCollector::MANIFEST_CONTEXT_KEY => true]));
    }

    /**
     * @return iterable<string, array{?\DateTimeImmutable, bool, array<string, mixed>, array<string, string>}>
     */
    public static function provideManifestTagsOfARedirect(): iterable
    {
        $manifest = [CwaTagCollector::MANIFEST_CONTEXT_KEY => true];
        $future = new \DateTimeImmutable(self::FUTURE);
        yield 'a hidden target in a manifest' => [$future, false, $manifest, ['/iri/new' => '/iri/new']];
        yield 'a live target in a manifest' => [new \DateTimeImmutable('-1 day'), false, $manifest, []];
        yield 'a hidden target in an admin\'s manifest' => [$future, true, $manifest, []];
        yield 'a hidden target in the route itself' => [$future, false, [], []];
    }

    /**
     * @param array<string, mixed>  $context
     * @param array<string, string> $tags
     */
    #[DataProvider('provideManifestTagsOfARedirect')]
    public function test_the_response_tags_a_redirect_adds_for(\DateTimeImmutable $liveAt, bool $admin, array $context, array $tags): void
    {
        $resources = new \ArrayObject();

        $this->normalize($this->route('/old')->setRedirect($this->route('/new', $liveAt)), $admin, $context + ['resources' => $resources]);

        self::assertSame($tags, $resources->getArrayCopy());
    }

    public function test_a_hidden_route_that_does_not_redirect_adds_no_response_tag_to_a_manifest(): void
    {
        $resources = new \ArrayObject();

        $this->normalize($this->route('/old', new \DateTimeImmutable(self::FUTURE)), context: [CwaTagCollector::MANIFEST_CONTEXT_KEY => true, 'resources' => $resources]);

        self::assertSame([], $resources->getArrayCopy());
    }

    public function test_a_route_which_does_not_redirect_carries_no_redirect_path(): void
    {
        self::assertArrayNotHasKey('redirectPath', $this->normalize($this->route('/page')));
    }

    public function test_a_route_which_does_not_redirect_is_normalized_with_its_own_page(): void
    {
        $page = new Page();
        $route = $this->route('/page')->setPage($page);

        $this->normalize($route);

        self::assertSame($page, $this->seenPage);
        self::assertNull($this->seenPageData);
    }

    public function test_a_route_redirecting_to_a_live_target_is_normalized_with_the_targets_page_and_page_data_for_an_anonymous_caller(): void
    {
        $page = new Page();
        $pageData = new PageData();
        $target = $this->route('/new')->setPage($page)->setPageData($pageData);
        $route = $this->route('/old')->setRedirect($target);

        $this->normalize($route);

        self::assertSame($page, $this->seenPage);
        self::assertSame($pageData, $this->seenPageData);
    }

    public function test_the_redirecting_route_is_never_given_the_targets_page_and_page_data(): void
    {
        $target = $this->route('/new')->setPage(new Page())->setPageData(new PageData());
        $route = $this->route('/old')->setRedirect($target);

        $this->normalize($route);

        self::assertSame([[$route, null, null], [$target, $target->getPage(), $target->getPageData()]], $this->pagesSeenOn);
        self::assertNull($route->getPage());
        self::assertNull($route->getPageData());
    }

    public function test_the_target_route_adds_what_its_page_tags_but_not_its_own_iri_to_the_response_tags(): void
    {
        $resources = new \ArrayObject();
        $target = $this->route('/new')->setPage(new Page());

        $this->normalize($this->route('/old')->setRedirect($target), context: ['resources' => $resources], tagResources: true);

        self::assertSame(['/iri/old' => '/iri/old', '/iri/a-page' => '/iri/a-page'], $resources->getArrayCopy());
    }

    public function test_only_the_page_or_page_data_a_redirecting_route_lacks_is_normalized_from_the_target(): void
    {
        $ownPage = new Page();
        $targetPageData = new PageData();
        $target = $this->route('/new')->setPage(new Page())->setPageData($targetPageData);
        $route = $this->route('/old')->setPage($ownPage)->setRedirect($target);

        $this->normalize($route);

        self::assertSame($ownPage, $this->seenPage);
        self::assertSame($targetPageData, $this->seenPageData);
        self::assertSame($ownPage, $route->getPage());
        self::assertNull($route->getPageData());
    }

    public function test_the_associated_resources_of_a_redirecting_route_name_the_targets_page_and_page_data(): void
    {
        $page = new Page();
        $page->reference = 'target-page';
        $pageData = new PageData();
        $pageData->setTitle('Target title');
        $target = $this->route('/new')->setPage($page)->setPageData($pageData);
        $route = $this->route('/old')->setRedirect($target);

        $normalized = $this->normalize($route, normalized: ['associatedResources' => $route->getAssociatedResources()]);

        self::assertSame(['redirect' => '/new', 'page' => 'target-page', 'pageData' => 'Target title', 'pageDataType' => PageData::class], $normalized['associatedResources']);
        self::assertSame(['redirect' => '/new', 'page' => null, 'pageData' => null, 'pageDataType' => null], $route->getAssociatedResources());
    }

    public function test_a_normalization_that_throws_leaves_the_redirecting_route_and_the_next_normalization_as_they_were(): void
    {
        $target = $this->route('/new')->setPage(new Page())->setPageData(new PageData());
        $route = $this->route('/old')->setRedirect($target);

        try {
            $this->normalize($route, throw: new \RuntimeException('mid-way'));
            self::fail('The inner normalizer should have thrown.');
        } catch (\RuntimeException $exception) {
            self::assertSame('mid-way', $exception->getMessage());
        }

        self::assertNull($route->getPage());
        self::assertNull($route->getPageData());

        $nextPage = new Page();
        $target->setPage($nextPage);
        $this->normalize($route);
        self::assertSame($nextPage, $this->seenPage);
        self::assertNull($route->getPage());
    }

    public function test_a_route_redirecting_to_a_gated_target_is_normalized_without_the_targets_page_and_page_data_for_an_anonymous_caller(): void
    {
        $target = $this->route('/new', new \DateTimeImmutable(self::FUTURE))->setPage(new Page())->setPageData(new PageData());
        $route = $this->route('/old')->setRedirect($target);

        $this->normalize($route);

        self::assertNull($this->seenPage);
        self::assertNull($this->seenPageData);
    }

    public function test_a_route_redirecting_behind_route_security_is_normalized_with_the_targets_page_only_for_an_admin(): void
    {
        $page = new Page();
        $route = $this->route('/old')->setRedirect($this->route('/members/new')->setPage($page));

        $this->normalize($route);
        self::assertNull($this->seenPage);

        $this->normalize($route, admin: true);
        self::assertSame($page, $this->seenPage);
    }

    public function test_a_route_behind_route_security_is_pruned_from_the_redirect_tree_for_an_anonymous_caller(): void
    {
        $target = $this->route('/target');
        $this->route('/members/old')->setRedirect($target);

        self::assertSame(['redirectedFrom' => []], $this->normalize($target, normalized: ['redirectedFrom' => [['path' => '/members/old']]]));
    }

    public function test_a_route_redirecting_to_a_gated_target_is_normalized_with_the_targets_page_and_page_data_for_an_admin(): void
    {
        $page = new Page();
        $pageData = new PageData();
        $target = $this->route('/new', new \DateTimeImmutable(self::FUTURE))->setPage($page)->setPageData($pageData);
        $route = $this->route('/old')->setRedirect($target);

        $this->normalize($route, admin: true);

        self::assertSame($page, $this->seenPage);
        self::assertSame($pageData, $this->seenPageData);
        self::assertNull($route->getPage());
        self::assertNull($route->getPageData());
    }

    public function test_a_redirecting_route_keeps_its_own_page_and_page_data_over_the_targets(): void
    {
        $ownPage = new Page();
        $ownPageData = new PageData();
        $target = $this->route('/new')->setPage(new Page())->setPageData(new PageData());
        $route = $this->route('/old')->setPage($ownPage)->setPageData($ownPageData)->setRedirect($target);

        $this->normalize($route);

        self::assertSame($ownPage, $this->seenPage);
        self::assertSame($ownPageData, $this->seenPageData);
        self::assertSame($ownPage, $route->getPage());
        self::assertSame($ownPageData, $route->getPageData());
    }

    public function test_an_admin_is_given_the_effective_go_live_date(): void
    {
        $metadataProvider = new ResourceMetadataProvider();
        $route = $this->route('/page', new \DateTimeImmutable(self::FUTURE));

        $this->normalize($route, admin: true, metadataProvider: $metadataProvider);

        self::assertSame(self::FUTURE, $metadataProvider->findResourceMetadata($route)->getEffectiveLiveAt());
    }

    public function test_an_admin_is_given_the_effective_end_date(): void
    {
        $metadataProvider = new ResourceMetadataProvider();
        $route = $this->route('/page')->setLiveUntil(new \DateTimeImmutable(self::FUTURE));

        $this->normalize($route, admin: true, metadataProvider: $metadataProvider);

        self::assertSame(self::FUTURE, $metadataProvider->findResourceMetadata($route)->getEffectiveLiveUntil());
    }

    public function test_an_admin_is_given_no_effective_end_date_for_a_route_without_one(): void
    {
        $metadataProvider = new ResourceMetadataProvider();
        $route = $this->route('/page');

        $this->normalize($route, admin: true, metadataProvider: $metadataProvider);

        self::assertNull($metadataProvider->findResourceMetadata($route)->getEffectiveLiveUntil());
    }

    public function test_an_anonymous_caller_is_not_given_the_effective_go_live_date(): void
    {
        $metadataProvider = new ResourceMetadataProvider();
        $route = $this->route('/page', new \DateTimeImmutable(self::FUTURE));

        $this->normalize($route, metadataProvider: $metadataProvider);

        self::assertFalse($metadataProvider->resourceMetadataExists($route));
    }

    public function test_a_circular_redirect_names_the_routes_in_the_order_they_redirect(): void
    {
        $first = $this->route('/first');
        $second = $this->route('/second');
        $first->setRedirect($second);
        $second->setRedirect($first);

        $this->expectException(CircularReferenceException::class);
        $this->expectExceptionMessage(\sprintf('The redirect routes result in a circular reference: %s -> %s', $first->getId(), $second->getId()));

        $this->normalize($first);
    }

    public function test_gated_routes_are_pruned_from_the_redirect_tree_at_any_depth_for_an_anonymous_caller(): void
    {
        $target = $this->route('/target');
        $this->route('/middle', new \DateTimeImmutable(self::FUTURE))->setRedirect($target);
        $live = $this->route('/live')->setRedirect($target);
        $this->route('/under-live', new \DateTimeImmutable(self::FUTURE))->setRedirect($live);

        $normalized = $this->normalize($target, normalized: [
            'path' => '/target',
            'redirectedFrom' => [
                '/_/routes/an-iri',
                ['path' => '/middle', 'redirectedFrom' => []],
                ['path' => '/live', 'redirectedFrom' => [['path' => '/under-live']]],
            ],
        ]);

        self::assertSame([
            'path' => '/target',
            'redirectedFrom' => [
                '/_/routes/an-iri',
                ['path' => '/live', 'redirectedFrom' => []],
            ],
        ], $normalized);
    }

    public function test_an_unsaved_gated_route_is_pruned_from_the_redirect_tree_for_an_anonymous_caller(): void
    {
        $target = $this->route('/target');
        (new Route())->setPath('/unsaved')->setName('/unsaved')->setLiveAt(null)->setRedirect($target);

        self::assertSame(['redirectedFrom' => []], $this->normalize($target, normalized: ['redirectedFrom' => [['path' => '/unsaved']]]));
    }

    public function test_an_admin_is_given_no_effective_go_live_date_for_a_draft_route(): void
    {
        $metadataProvider = new ResourceMetadataProvider();
        $route = $this->route('/page', null);

        $this->normalize($route, admin: true, metadataProvider: $metadataProvider);

        self::assertNull($metadataProvider->findResourceMetadata($route)->getEffectiveLiveAt());
    }

    public function test_gated_routes_are_kept_in_the_redirect_tree_for_an_admin(): void
    {
        $target = $this->route('/target');
        $this->route('/middle', new \DateTimeImmutable(self::FUTURE))->setRedirect($target);
        $tree = ['path' => '/target', 'redirectedFrom' => [['path' => '/middle']]];

        self::assertSame($tree, $this->normalize($target, admin: true, normalized: $tree));
    }

    public function test_a_normalized_route_without_a_redirect_tree_is_returned_as_it_is(): void
    {
        $target = $this->route('/target');
        $this->route('/middle', new \DateTimeImmutable(self::FUTURE))->setRedirect($target);

        self::assertSame(['path' => '/target'], $this->normalize($target, normalized: ['path' => '/target']));
    }

    public function test_a_route_is_supported_once_per_context(): void
    {
        $normalizer = new RouteNormalizer(new RouteLiveResolver(), $this->createStub(ResourceAccessCheckerInterface::class), "is_granted('ROLE_ADMIN')");

        self::assertTrue($normalizer->supportsNormalization(new Route()));
        self::assertFalse($normalizer->supportsNormalization(new \stdClass()));
        self::assertFalse($normalizer->supportsNormalization(new Route(), null, ['ROUTE_NORMALIZER_ALREADY_CALLED' => true]));
        self::assertSame([Route::class => false], $normalizer->getSupportedTypes(null));
    }

    private function normalize(Route $route, bool $admin = false, array $context = [], ?ResourceMetadataProvider $metadataProvider = null, array $normalized = ['@id' => '/_/routes/x'], ?\Throwable $throw = null, bool $tagResources = false): array
    {
        $accessChecker = $this->createStub(ResourceAccessCheckerInterface::class);
        $voter = new RouteVoter([['route' => '/members*', 'security' => 'member']], $accessChecker, new RouteLiveResolver(), new ResponseExpiry(new RequestStack()), publicationPermission: "is_granted('ROLE_ADMIN')");
        $accessChecker->method('isGranted')->willReturnCallback(static fn (string $class, string $expression, array $variables = []): bool => match ($expression) {
            "is_granted('read_route', object)" => VoterInterface::ACCESS_GRANTED === $voter->vote(new NullToken(), $variables['object'], [RouteVoter::READ_ROUTE]),
            "is_granted('ROLE_ADMIN')" => $admin,
            default => false,
        });
        $inner = $this->createStub(NormalizerInterface::class);
        $inner->method('normalize')->willReturnCallback(function (Route $object, ?string $format, array $context) use ($normalized, $throw, $tagResources): array {
            $this->pagesSeenOn[] = [$object, $object->getPage(), $object->getPageData()];
            if (null !== $throw) {
                throw $throw;
            }
            if ($tagResources && isset($context['resources'])) {
                $context['resources']['/iri' . $object->getPath()] = '/iri' . $object->getPath();
            }
            $attributes = $context[AbstractNormalizer::ATTRIBUTES] ?? ['page', 'pageData'];
            if (\in_array('page', $attributes, true) && null !== $object->getPage()) {
                $normalized['page'] = $object->getPage();
                if ($tagResources && isset($context['resources'])) {
                    $context['resources']['/iri/a-page'] = '/iri/a-page';
                }
            }
            if (\in_array('pageData', $attributes, true) && null !== $object->getPageData()) {
                $normalized['pageData'] = $object->getPageData();
            }

            return $normalized;
        });

        $iriConverter = $this->createStub(IriConverterInterface::class);
        $iriConverter->method('getIriFromResource')->willReturnCallback(static fn (Route $route): string => '/iri' . $route->getPath());
        $normalizer = new RouteNormalizer(new RouteLiveResolver(), $accessChecker, "is_granted('ROLE_ADMIN')", $metadataProvider ?? new ResourceMetadataProvider(), $iriConverter);
        $normalizer->setNormalizer($inner);

        $result = $normalizer->normalize($route, 'jsonld', $context);
        $this->seenPage = $result['page'] ?? null;
        $this->seenPageData = $result['pageData'] ?? null;

        return $result;
    }

    private function route(string $path, ?\DateTimeImmutable $liveAt = new \DateTimeImmutable('2000-01-01T00:00:00+00:00')): Route
    {
        $route = (new Route())->setPath($path)->setName($path)->setLiveAt($liveAt);
        (new \ReflectionProperty(Route::class, 'id'))->setValue($route, Uuid::uuid4());

        return $route;
    }
}
