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
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Mapping\ClassMetadata;
use Doctrine\Persistence\ManagerRegistry;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Silverback\ApiComponentsBundle\AttributeReader\PublishableAttributeReader;
use Silverback\ApiComponentsBundle\DataCollector\CwaCollectorData;
use Silverback\ApiComponentsBundle\DataProvider\PageDataProvider;
use Silverback\ApiComponentsBundle\Entity\Core\AbstractComponent;
use Silverback\ApiComponentsBundle\Entity\Core\ComponentGroup;
use Silverback\ApiComponentsBundle\Entity\Core\ComponentPosition;
use Silverback\ApiComponentsBundle\Helper\ComponentPosition\ComponentPositionAnchors;
use Silverback\ApiComponentsBundle\Helper\Publishable\PublishableStatusChecker;
use Silverback\ApiComponentsBundle\HttpCache\ResponseExpiry;
use Silverback\ApiComponentsBundle\Mercure\AnonymousResourceReader;
use Silverback\ApiComponentsBundle\Serializer\Normalizer\ComponentPositionNormalizer;
use Silverback\ApiComponentsBundle\Serializer\ResourceMetadata\ResourceMetadata;
use Silverback\ApiComponentsBundle\Serializer\ResourceMetadata\ResourceMetadataProvider;
use Silverback\ApiComponentsBundle\Tests\Functional\TestBundle\Entity\DummyComponent;
use Silverback\ApiComponentsBundle\Tests\Functional\TestBundle\Entity\DummyPublishableComponent;
use Silverback\ApiComponentsBundle\Tests\Functional\TestBundle\Entity\PageDataWithComponent;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;
use Symfony\Component\Serializer\Exception\NotNormalizableValueException;
use Symfony\Component\Serializer\Normalizer\DenormalizerInterface;
use Symfony\Component\Serializer\Normalizer\NormalizerInterface;

class ComponentPositionNormalizerTest extends TestCase
{
    /**
     * @return iterable<string, array{mixed, mixed, bool, ?string, ?string}>
     */
    public static function requests(): iterable
    {
        yield 'a sortValue beside an anchor' => [['sortValue' => 3, 'after' => '/a'], ['sortValue' => 3], true, '/a', null];
        yield 'a null sortValue' => [['sortValue' => null], ['sortValue' => null], true, null, null];
        yield 'an anchor after' => [['after' => '/a', 'component' => '/c'], ['component' => '/c'], false, '/a', null];
        yield 'an anchor before' => [['before' => '/b'], [], false, null, '/b'];
        yield 'both anchors' => [['after' => '/a', 'before' => '/b'], [], false, '/a', '/b'];
        yield 'a null anchor' => [['after' => null], [], false, null, null];
        yield 'an IRI' => ['/_/component_positions/1', '/_/component_positions/1', false, null, null];
    }

    #[DataProvider('requests')]
    public function test_the_anchors_and_a_sort_value_in_the_request_are_recorded_for_the_position_and_not_written_to_it(mixed $data, mixed $inner, bool $sent, ?string $after, ?string $before): void
    {
        $position = new ComponentPosition();
        $denormalizer = $this->createMock(DenormalizerInterface::class);
        $denormalizer->expects(self::once())->method('denormalize')->willReturnCallback(static function (mixed $given, string $type, ?string $format, array $context) use ($inner, $position): ComponentPosition {
            self::assertSame($inner, $given);
            self::assertTrue($context['COMPONENT_POSITION_NORMALIZER_ALREADY_CALLED']);

            return $position;
        });
        $anchors = new ComponentPositionAnchors();
        $normalizer = $this->denormalizer($anchors);
        $normalizer->setDenormalizer($denormalizer);

        self::assertTrue($normalizer->supportsDenormalization($data, ComponentPosition::class));
        self::assertSame($position, $normalizer->denormalize($data, ComponentPosition::class, 'jsonld'));
        self::assertSame([$sent, $after, $before], [$anchors->wasSortValueSent($position), $anchors->after($position), $anchors->before($position)]);
    }

    public function test_an_anchor_given_with_no_value_replaces_the_anchors_recorded_before(): void
    {
        $position = new ComponentPosition();
        $anchors = new ComponentPositionAnchors();
        $anchors->setAnchors($position, '/a', '/b');
        $anchors->markSortValueSent($position);
        $denormalizer = $this->createStub(DenormalizerInterface::class);
        $denormalizer->method('denormalize')->willReturn($position);
        $normalizer = $this->denormalizer($anchors);
        $normalizer->setDenormalizer($denormalizer);

        $normalizer->denormalize(['after' => null], ComponentPosition::class, 'jsonld');

        self::assertSame([true, null, null], [$anchors->wasSortValueSent($position), $anchors->after($position), $anchors->before($position)]);
    }

    public function test_a_request_without_anchors_leaves_the_recorded_anchors_alone(): void
    {
        $position = new ComponentPosition();
        $anchors = new ComponentPositionAnchors();
        $anchors->setAnchors($position, '/a', null);
        $denormalizer = $this->createStub(DenormalizerInterface::class);
        $denormalizer->method('denormalize')->willReturn($position);
        $normalizer = $this->denormalizer($anchors);
        $normalizer->setDenormalizer($denormalizer);

        $normalizer->denormalize(['component' => '/c'], ComponentPosition::class, 'jsonld');

        self::assertSame([false, '/a', null], [$anchors->wasSortValueSent($position), $anchors->after($position), $anchors->before($position)]);
    }

    /**
     * @return iterable<string, array{array<string, string>, string, mixed, string, string}>
     */
    public static function invalidAnchors(): iterable
    {
        yield 'an integer after, at the root' => [[], 'after', 3, 'int', 'after'];
        yield 'an array before, inside a component write' => [['deserialization_path' => 'componentPositions[0]'], 'before', ['/a'], 'array', 'componentPositions[0].before'];
    }

    #[DataProvider('invalidAnchors')]
    public function test_an_anchor_that_is_not_a_string_is_not_normalizable_at_its_path(array $context, string $attribute, mixed $value, string $given, string $path): void
    {
        $denormalizer = $this->createMock(DenormalizerInterface::class);
        $denormalizer->expects(self::never())->method('denormalize');
        $normalizer = $this->denormalizer(new ComponentPositionAnchors());
        $normalizer->setDenormalizer($denormalizer);

        try {
            $normalizer->denormalize([$attribute => $value], ComponentPosition::class, 'jsonld', $context);
            self::fail('No exception');
        } catch (NotNormalizableValueException $exception) {
            self::assertSame(\sprintf('The type of the "%s" attribute for class "%s" must be one of "string", "null" ("%s" given).', $attribute, ComponentPosition::class, $given), $exception->getMessage());
            self::assertSame($path, $exception->getPath());
            self::assertSame(['string', 'null'], $exception->getExpectedTypes());
            self::assertTrue($exception->canUseMessageForUser());
        }
    }

    private function denormalizer(ComponentPositionAnchors $anchors): ComponentPositionNormalizer
    {
        return new ComponentPositionNormalizer(
            $this->createStub(PageDataProvider::class),
            new RequestStack(),
            $this->createStub(PublishableStatusChecker::class),
            $this->createStub(ManagerRegistry::class),
            $this->createStub(IriConverterInterface::class),
            $this->createStub(ResourceMetadataProvider::class),
            new ResponseExpiry(new RequestStack()),
            $anchors,
        );
    }

    public function test_normalizing_for_an_admin_names_the_draft_without_changing_the_position(): void
    {
        $published = new DummyPublishableComponent();
        $draft = new DummyPublishableComponent();
        $position = new ComponentPosition();
        $position->component = $published;

        $registry = $this->createStub(ManagerRegistry::class);
        $statusChecker = $this->createStub(PublishableStatusChecker::class);
        $statusChecker->method('getAttributeReader')->willReturn(new PublishableAttributeReader($registry));
        $statusChecker->method('isGranted')->willReturn(true);
        $classMetadata = $this->createStub(ClassMetadata::class);
        $classMetadata->method('getFieldValue')->willReturnCallback(static fn (object $component): ?object => $component === $published ? $draft : null);
        $entityManager = $this->createStub(EntityManagerInterface::class);
        $entityManager->method('getClassMetadata')->willReturn($classMetadata);
        $registry->method('getManagerForClass')->willReturn($entityManager);

        $iriConverter = $this->createStub(IriConverterInterface::class);
        $iriConverter->method('getIriFromResource')->willReturn('/component/draft');

        $normalizedComponent = null;
        $inner = $this->createStub(NormalizerInterface::class);
        $inner->method('normalize')->willReturnCallback(static function (ComponentPosition $object) use (&$normalizedComponent): array {
            $normalizedComponent = $object->component;

            return [];
        });
        $normalizer = new ComponentPositionNormalizer(
            $this->createStub(PageDataProvider::class),
            new RequestStack(),
            $statusChecker,
            $registry,
            $iriConverter,
            $metadataProvider = new ResourceMetadataProvider(),
            new ResponseExpiry(new RequestStack()),
            new ComponentPositionAnchors(),
        );
        $normalizer->setNormalizer($inner);

        $normalizer->normalize($position, 'jsonld');

        self::assertSame($draft, $normalizedComponent);
        self::assertSame($published, $position->component);
        self::assertFalse($metadataProvider->findResourceMetadata($position)->getIsDynamicPosition());
    }

    public function test_a_component_which_is_not_publishable_is_exposed(): void
    {
        $component = new DummyComponent();
        $result = $this->normalizeStatic($component, granted: false, active: false, publishedAt: null);

        self::assertSame('/component', $result['data']['component']);
        self::assertSame($component, $result['normalized']->component);
        self::assertSame('/component', $result['metadata']->getStaticComponent());
    }

    public function test_an_active_publishable_component_is_exposed_to_a_caller_who_is_not_granted(): void
    {
        $component = new DummyPublishableComponent();
        $result = $this->normalizeStatic($component, granted: false, active: true, publishedAt: new \DateTimeImmutable('-1 day'));

        self::assertSame('/component', $result['data']['component']);
        self::assertSame($component, $result['normalized']->component);
        self::assertSame('/component', $result['metadata']->getStaticComponent());
        self::assertNull($result['expiry']->getExpiry());
    }

    public function test_an_unpublished_component_is_exposed_to_a_granted_caller(): void
    {
        $component = new DummyPublishableComponent();
        $result = $this->normalizeStatic($component, granted: true, active: false, publishedAt: null);

        self::assertSame('/component', $result['data']['component']);
        self::assertSame($component, $result['normalized']->component);
        self::assertSame('/component', $result['metadata']->getStaticComponent());
    }

    public function test_a_granted_caller_is_given_the_draft_of_a_published_component(): void
    {
        $draft = new DummyPublishableComponent();
        $result = $this->normalizeStatic(new DummyPublishableComponent(), granted: true, active: true, publishedAt: new \DateTimeImmutable('-1 day'), draft: $draft);

        self::assertSame('/draft', $result['data']['component']);
        self::assertSame($draft, $result['normalized']->component);
        self::assertSame('/draft', $result['metadata']->getStaticComponent());
    }

    public function test_an_unpublished_component_is_not_exposed_to_a_caller_who_is_not_granted(): void
    {
        $component = new DummyPublishableComponent();
        $result = $this->normalizeStatic($component, granted: false, active: false, publishedAt: null);

        self::assertArrayNotHasKey('component', $result['data']);
        self::assertSame('/_/component_positions/1', $result['data']['@id']);
        self::assertSame($component, $result['position']->component);
        self::assertNull($result['metadata']->getStaticComponent());
        self::assertNull($result['expiry']->getExpiry());
    }

    public function test_a_scheduled_component_hidden_from_the_caller_records_its_publication(): void
    {
        $publishedAt = new \DateTimeImmutable('+1 hour');
        $result = $this->normalizeStatic(new DummyPublishableComponent(), granted: false, active: false, publishedAt: $publishedAt);

        self::assertArrayNotHasKey('component', $result['data']);
        self::assertSame($publishedAt, $result['expiry']->getExpiry());
    }

    public function test_the_earliest_hidden_publication_is_kept(): void
    {
        $earlier = new \DateTimeImmutable('+1 hour');
        $result = $this->normalizeStatic(new DummyPublishableComponent(), granted: false, active: false, publishedAt: new \DateTimeImmutable('+2 hours'), recorded: $earlier);

        self::assertSame($earlier, $result['expiry']->getExpiry());
    }

    public function test_an_earlier_hidden_publication_replaces_a_later_one(): void
    {
        $earlier = new \DateTimeImmutable('+1 hour');
        $result = $this->normalizeStatic(new DummyPublishableComponent(), granted: false, active: false, publishedAt: $earlier, recorded: new \DateTimeImmutable('+2 hours'));

        self::assertSame($earlier, $result['expiry']->getExpiry());
    }

    public function test_a_hidden_component_found_in_a_sub_request_is_recorded(): void
    {
        $publishedAt = new \DateTimeImmutable('+1 hour');
        $result = $this->normalizeStatic(new DummyPublishableComponent(), granted: false, active: false, publishedAt: $publishedAt, subRequest: true);

        self::assertSame($publishedAt, $result['expiry']->getExpiry());
    }

    public function test_a_hidden_component_in_an_anonymous_read_for_mercure_is_not_recorded(): void
    {
        $result = $this->normalizeStatic(new DummyPublishableComponent(), granted: false, active: false, publishedAt: new \DateTimeImmutable('+1 hour'), subRequest: true, anonymousRead: true);

        self::assertArrayNotHasKey('component', $result['data']);
        self::assertNull($result['expiry']->getExpiry());
    }

    public function test_a_hidden_component_with_no_request_is_still_hidden(): void
    {
        $result = $this->normalizeStatic(new DummyPublishableComponent(), granted: false, active: false, publishedAt: new \DateTimeImmutable('+1 hour'), withRequest: false);

        self::assertArrayNotHasKey('component', $result['data']);
    }

    public function test_a_page_data_position_with_no_path_header_records_no_path(): void
    {
        $result = $this->normalizeDynamic('component', pageDataError: true);

        self::assertSame([['property' => 'component', 'resolvedClass' => null, 'skipReason' => 'no_path']], $result['resolutions']);
        self::assertNull($result['normalized']->component);
    }

    public function test_a_page_data_position_with_no_matching_page_data_records_no_pagedata(): void
    {
        $result = $this->normalizeDynamic('component');

        self::assertSame([['property' => 'component', 'resolvedClass' => null, 'skipReason' => 'no_pagedata']], $result['resolutions']);
        self::assertNull($result['normalized']->component);
    }

    public function test_a_page_data_position_normalized_outside_a_request_records_no_request(): void
    {
        $result = $this->normalizeDynamic('component', pageData: new PageDataWithComponent(), withRequest: false);

        self::assertSame([['property' => 'component', 'resolvedClass' => null, 'skipReason' => 'no_request']], $result['resolutions']);
        self::assertNull($result['normalized']->component);
    }

    public function test_a_page_data_position_naming_a_property_the_page_data_does_not_have_records_property_missing(): void
    {
        $result = $this->normalizeDynamic('notAProperty', pageData: new PageDataWithComponent());

        self::assertSame([['property' => 'notAProperty', 'resolvedClass' => null, 'skipReason' => 'property_missing']], $result['resolutions']);
        self::assertNull($result['normalized']->component);
    }

    public function test_a_page_data_position_whose_property_is_empty_records_no_component(): void
    {
        $result = $this->normalizeDynamic('component', pageData: new PageDataWithComponent());

        self::assertSame([['property' => 'component', 'resolvedClass' => null, 'skipReason' => 'no_component']], $result['resolutions']);
        self::assertNull($result['normalized']->component);
    }

    public function test_a_page_data_position_whose_property_is_not_a_component_is_refused(): void
    {
        $pageData = new PageDataWithComponent();
        $pageData->setTitle('A title');

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('The page data property title is not a component');

        $this->normalizeDynamic('title', pageData: $pageData);
    }

    public function test_a_page_data_position_whose_component_is_not_published_records_not_published_for_a_caller_who_is_not_granted(): void
    {
        $pageData = new PageDataWithComponent();
        $pageData->publishableComponent = new DummyPublishableComponent();

        $result = $this->normalizeDynamic('publishableComponent', pageData: $pageData);

        self::assertSame([['property' => 'publishableComponent', 'resolvedClass' => DummyPublishableComponent::class, 'skipReason' => 'not_published']], $result['resolutions']);
        self::assertNull($result['normalized']->component);
    }

    public function test_a_page_data_position_whose_component_is_not_published_resolves_for_a_granted_caller(): void
    {
        $pageData = new PageDataWithComponent();
        $pageData->publishableComponent = $component = new DummyPublishableComponent();

        $result = $this->normalizeDynamic('publishableComponent', pageData: $pageData, granted: true);

        self::assertSame([['property' => 'publishableComponent', 'resolvedClass' => DummyPublishableComponent::class, 'skipReason' => null]], $result['resolutions']);
        self::assertSame($component, $result['normalized']->component);
    }

    public function test_a_page_data_position_whose_component_is_published_resolves_for_a_caller_who_is_not_granted(): void
    {
        $pageData = new PageDataWithComponent();
        $pageData->publishableComponent = $component = new DummyPublishableComponent();

        $result = $this->normalizeDynamic('publishableComponent', pageData: $pageData, active: true);

        self::assertSame([['property' => 'publishableComponent', 'resolvedClass' => DummyPublishableComponent::class, 'skipReason' => null]], $result['resolutions']);
        self::assertSame($component, $result['normalized']->component);
    }

    public function test_a_page_data_position_whose_component_the_group_does_not_allow_records_not_in_allowed(): void
    {
        $pageData = new PageDataWithComponent();
        $pageData->component = new DummyComponent();

        $result = $this->normalizeDynamic('component', pageData: $pageData, allowedComponents: ['/component/other_components']);

        self::assertSame([['property' => 'component', 'resolvedClass' => DummyComponent::class, 'skipReason' => 'not_in_allowed']], $result['resolutions']);
        self::assertNull($result['normalized']->component);
    }

    public function test_a_page_data_position_whose_component_the_group_allows_resolves(): void
    {
        $pageData = new PageDataWithComponent();
        $pageData->component = $component = new DummyComponent();

        $result = $this->normalizeDynamic('component', pageData: $pageData, allowedComponents: ['/component/dummy_components']);

        self::assertSame([['property' => 'component', 'resolvedClass' => DummyComponent::class, 'skipReason' => null]], $result['resolutions']);
        self::assertSame($component, $result['normalized']->component);
        self::assertTrue($result['metadata']->getIsDynamicPosition());
    }

    public function test_a_page_data_position_resolves_from_the_page_data_in_the_manifest_context_without_a_request(): void
    {
        $pageData = new PageDataWithComponent();
        $pageData->component = $component = new DummyComponent();

        $result = $this->normalizeDynamic('component', withRequest: false, contextPageData: $pageData);

        self::assertSame([['property' => 'component', 'resolvedClass' => DummyComponent::class, 'skipReason' => null]], $result['resolutions']);
        self::assertSame($component, $result['normalized']->component);
    }

    /**
     * @param list<string>|null $allowedComponents
     *
     * @return array{normalized: ComponentPosition, resolutions: list<array{property: string, resolvedClass: string|null, skipReason: string|null}>, metadata: ResourceMetadata}
     */
    private function normalizeDynamic(string $property, ?PageDataWithComponent $pageData = null, bool $pageDataError = false, bool $withRequest = true, bool $granted = false, bool $active = false, ?array $allowedComponents = null, ?PageDataWithComponent $contextPageData = null): array
    {
        $position = new ComponentPosition();
        $position->setPageDataProperty($property);
        if (null !== $allowedComponents) {
            $group = new ComponentGroup();
            $group->allowedComponents = $allowedComponents;
            $position->setComponentGroup($group);
        }

        $pageDataProvider = $this->createStub(PageDataProvider::class);
        if ($pageDataError) {
            $pageDataProvider->method('getPageData')->willThrowException(new UnprocessableEntityHttpException('no path'));
        } else {
            $pageDataProvider->method('getPageData')->willReturn($pageData);
        }

        $statusChecker = $this->createStub(PublishableStatusChecker::class);
        $statusChecker->method('getAttributeReader')->willReturn(new PublishableAttributeReader($this->createStub(ManagerRegistry::class)));
        $statusChecker->method('isGranted')->willReturn($granted);
        $statusChecker->method('isActivePublishedAt')->willReturn($active);

        $classMetadata = $this->createStub(ClassMetadata::class);
        $entityManager = $this->createStub(EntityManagerInterface::class);
        $entityManager->method('getClassMetadata')->willReturn($classMetadata);
        $registry = $this->createStub(ManagerRegistry::class);
        $registry->method('getManagerForClass')->willReturn($entityManager);

        $iriConverter = $this->createStub(IriConverterInterface::class);
        $iriConverter->method('getIriFromResource')->willReturnCallback(static fn (object|string $resource): string => \is_string($resource) && is_a($resource, DummyComponent::class, true) ? '/component/dummy_components' : '/component');

        $requestStack = new RequestStack();
        if ($withRequest) {
            $requestStack->push(new Request());
        }

        $collectorData = new CwaCollectorData();
        $metadataProvider = new ResourceMetadataProvider();
        $normalizer = new ComponentPositionNormalizer(
            $pageDataProvider,
            $requestStack,
            $statusChecker,
            $registry,
            $iriConverter,
            $metadataProvider,
            new ResponseExpiry($requestStack),
            new ComponentPositionAnchors(),
            $collectorData,
        );

        $normalized = null;
        $inner = $this->createStub(NormalizerInterface::class);
        $inner->method('normalize')->willReturnCallback(static function (ComponentPosition $object) use (&$normalized): array {
            $normalized = clone $object;

            return [];
        });
        $normalizer->setNormalizer($inner);

        $normalizer->normalize($position, 'jsonld', null === $contextPageData ? [] : ['cwa_current_page_data' => $contextPageData]);
        self::assertInstanceOf(ComponentPosition::class, $normalized);

        return [
            'normalized' => $normalized,
            'resolutions' => $collectorData->getPageDataResolutions(),
            'metadata' => $metadataProvider->findResourceMetadata($position),
        ];
    }

    /**
     * @return array{data: array<string, mixed>, normalized: ComponentPosition, position: ComponentPosition, metadata: ResourceMetadata, expiry: ResponseExpiry}
     */
    private function normalizeStatic(AbstractComponent $component, bool $granted, bool $active, ?\DateTimeInterface $publishedAt, ?AbstractComponent $draft = null, ?\DateTimeInterface $recorded = null, bool $withRequest = true, bool $subRequest = false, bool $anonymousRead = false): array
    {
        $position = new ComponentPosition();
        $position->component = $component;

        $statusChecker = $this->createStub(PublishableStatusChecker::class);
        $statusChecker->method('getAttributeReader')->willReturn(new PublishableAttributeReader($this->createStub(ManagerRegistry::class)));
        $statusChecker->method('isGranted')->willReturn($granted);
        $statusChecker->method('isActivePublishedAt')->willReturn($active);
        $statusChecker->method('getPublicationDate')->willReturn($publishedAt);

        $classMetadata = $this->createStub(ClassMetadata::class);
        $classMetadata->method('getFieldValue')->willReturn($draft);
        $entityManager = $this->createStub(EntityManagerInterface::class);
        $entityManager->method('getClassMetadata')->willReturn($classMetadata);
        $registry = $this->createStub(ManagerRegistry::class);
        $registry->method('getManagerForClass')->willReturn($entityManager);

        $iriConverter = $this->createStub(IriConverterInterface::class);
        $iriConverter->method('getIriFromResource')->willReturnCallback(static fn (object $resource): string => $resource === $draft ? '/draft' : '/component');

        $requestStack = new RequestStack();
        if ($withRequest) {
            $requestStack->push(new Request());
        }
        $expiry = new ResponseExpiry($requestStack);
        $expiry->record($recorded);
        if ($subRequest) {
            $requestStack->push(new Request(attributes: $anonymousRead ? [AnonymousResourceReader::REQUEST_ATTRIBUTE => true] : []));
        }

        $metadataProvider = new ResourceMetadataProvider();
        $normalizer = new ComponentPositionNormalizer(
            $this->createStub(PageDataProvider::class),
            $requestStack,
            $statusChecker,
            $registry,
            $iriConverter,
            $metadataProvider,
            $expiry,
            new ComponentPositionAnchors(),
        );

        $normalized = null;
        $inner = $this->createStub(NormalizerInterface::class);
        $inner->method('normalize')->willReturnCallback(static function (ComponentPosition $object) use (&$normalized, $iriConverter): array {
            $normalized = clone $object;

            return ['@id' => '/_/component_positions/1', 'component' => $object->component ? $iriConverter->getIriFromResource($object->component) : null];
        });
        $normalizer->setNormalizer($inner);

        $data = $normalizer->normalize($position, 'jsonld');
        self::assertIsArray($data);
        self::assertInstanceOf(ComponentPosition::class, $normalized);

        return [
            'data' => $data,
            'normalized' => $normalized,
            'position' => $position,
            'metadata' => $metadataProvider->findResourceMetadata($position),
            'expiry' => $expiry,
        ];
    }
}
