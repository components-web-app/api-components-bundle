<?php

/*
 * This file is part of the CWA API Bundle
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Cwa\ApiBundle\Tests\Mercure;

use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Exception\InvalidArgumentException;
use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\IriConverterInterface;
use ApiPlatform\Metadata\Resource\Factory\ResourceMetadataCollectionFactoryInterface;
use ApiPlatform\Metadata\Resource\ResourceMetadataCollection;
use ApiPlatform\Metadata\ResourceClassResolverInterface;
use ApiPlatform\Metadata\UrlGeneratorInterface;
use ApiPlatform\State\SerializerContextBuilderInterface;
use Cwa\ApiBundle\AttributeReader\PublishableAttributeReader;
use Cwa\ApiBundle\Entity\Core\ComponentGroup;
use Cwa\ApiBundle\Entity\Core\ComponentPosition;
use Cwa\ApiBundle\Entity\Core\Layout;
use Cwa\ApiBundle\Entity\Core\Page;
use Cwa\ApiBundle\Entity\Core\Route;
use Cwa\ApiBundle\Helper\Publishable\PublishableStatusChecker;
use Cwa\ApiBundle\Helper\Realtime\LastWriteResolver;
use Cwa\ApiBundle\Helper\Realtime\RealtimeUserResolver;
use Cwa\ApiBundle\Helper\SubRequest\SubRequestKernel;
use Cwa\ApiBundle\Mercure\AnonymousResourceReader;
use Cwa\ApiBundle\Mercure\MercureResourcePublisher;
use Cwa\ApiBundle\Mercure\WriterResourceReader;
use Cwa\ApiBundle\Message\PublishMercureUpdatesMessage;
use Cwa\ApiBundle\MessageHandler\PublishMercureUpdatesHandler;
use Cwa\ApiBundle\Metadata\ComponentUsageMetadata;
use Cwa\ApiBundle\Metadata\Factory\ComponentUsageMetadataFactory;
use Cwa\ApiBundle\Tests\Functional\TestBundle\Entity\DummyPublishableComponent;
use Cwa\ApiBundle\Tests\Functional\TestBundle\Entity\PageData;
use Cwa\ApiBundle\Tests\Functional\TestBundle\Entity\User;
use Cwa\ApiBundle\Utility\PublicationDate;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Mapping\ClassMetadata;
use Doctrine\ORM\UnitOfWork;
use Doctrine\Persistence\ManagerRegistry;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Psr\Log\LogLevel;
use Ramsey\Uuid\Uuid;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Config\FileLocator;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\DependencyInjection\Loader\PhpFileLoader;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\HttpClient\Exception\TransportException;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\Mercure\Exception\RuntimeException as MercureRuntimeException;
use Symfony\Component\Mercure\HubRegistry;
use Symfony\Component\Mercure\Jwt\StaticTokenProvider;
use Symfony\Component\Mercure\MockHub;
use Symfony\Component\Mercure\Update;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Transport\Sender\SenderInterface;
use Symfony\Component\Messenger\Transport\Sender\SendersLocatorInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorage;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Symfony\Component\Security\Core\User\InMemoryUser;
use Symfony\Component\Serializer\SerializerInterface;

class MercureResourcePublisherTest extends TestCase
{
    private const string CLIENT_ID = '0b9f7a3e-2c4d-4e5f-8a6b-7c8d9e0f1a2b';

    /** @var string[] */
    private array $published = [];

    /** @var list<Update> */
    private array $updates = [];

    /** @var list<Request> */
    private array $anonymousRequests = [];

    /** @var array<string, object> */
    private array $managed = [];

    private RecordingLogger $logger;

    protected function setUp(): void
    {
        $this->logger = new RecordingLogger();
    }

    /** @var list<object> */
    private array $writerSerialized = [];

    private PublishMercureUpdatesHandler $handler;

    private function buildPublisher(
        callable $publish,
        ?MessageBusInterface $messageBus = null,
        bool $withLogger = true,
        ?ResourceMetadataCollection $resourceMetadata = null,
        ?\Closure $anonymousResponse = null,
        ?\Closure $writerData = null,
        string $resourceClass = Layout::class,
        array $changeSet = [],
        ?LastWriteResolver $lastWriteResolver = null,
        ?RequestStack $requestStack = null,
        bool $routed = false,
        ?TokenStorage $tokenStorage = null,
        array $scheduledUpdates = [],
        int $uses = 1,
    ): MercureResourcePublisher {
        $hub = new MockHub('https://internal.example.com/.well-known/mercure', new StaticTokenProvider('publisher-jwt'), $publish);

        $iriConverter = $this->createStub(IriConverterInterface::class);
        $iriConverter->method('getIriFromResource')->willReturnCallback(
            static fn (object $object, int $referenceType = UrlGeneratorInterface::ABS_PATH): string => (UrlGeneratorInterface::ABS_URL === $referenceType ? 'https://example.com' : '') . '/_/layouts/' . ($object->reference ?? 'first') . ($object instanceof DummyPublishableComponent && !PublicationDate::isActive($object->getPublishedAt()) ? '?draft=1' : '')
        );

        $resourceClassResolver = $this->createStub(ResourceClassResolverInterface::class);
        $resourceClassResolver->method('isResourceClass')->willReturn(true);
        $resourceClassResolver->method('getResourceClass')->willReturn($resourceClass);

        $metadataFactory = $this->createStub(ResourceMetadataCollectionFactoryInterface::class);
        $metadataFactory->method('create')->willReturn($resourceMetadata ?? new ResourceMetadataCollection($resourceClass, [
            new ApiResource(operations: [new Get(mercure: true)]),
        ]));

        $httpKernel = $this->createStub(HttpKernelInterface::class);
        $httpKernel->method('handle')->willReturnCallback(function (Request $request) use ($anonymousResponse): Response {
            $this->anonymousRequests[] = $request;

            return ($anonymousResponse ?? static fn (Request $request): Response => new Response('{"@id":"' . $request->getPathInfo() . '","public":true}'))($request);
        });

        $classMetadata = $this->createStub(ClassMetadata::class);
        $classMetadata->method('getFieldValue')->willReturnCallback(static fn (object $object, string $field): ?object => 'publishedResource' === $field ? $object->getPublishedResource() : $object->getPublishedAt());
        $classMetadata->method('getIdentifierValues')->willReturnCallback(function (object $object): array {
            $this->managed[$object->reference ?? 'first'] = $object;

            return ['id' => $object->reference ?? 'first'];
        });
        $unitOfWork = $this->createStub(UnitOfWork::class);
        if ([] === $scheduledUpdates) {
            $unitOfWork->method('getEntityChangeSet')->willReturnOnConsecutiveCalls($changeSet, [], [], []);
        } else {
            $unitOfWork->method('getEntityChangeSet')->willReturnCallback(static fn (object $entity): array => $entity instanceof ComponentPosition ? $changeSet : []);
        }
        $unitOfWork->method('getScheduledEntityUpdates')->willReturn($scheduledUpdates);
        $entityManager = $this->createStub(EntityManagerInterface::class);
        $entityManager->method('getClassMetadata')->willReturn($classMetadata);
        $entityManager->method('getUnitOfWork')->willReturn($unitOfWork);
        $entityManager->method('find')->willReturnCallback(fn (string $class, array|string $id): ?object => $this->managed[\is_array($id) ? $id['id'] : $id] ?? null);
        $registry = $this->createStub(ManagerRegistry::class);
        $registry->method('getManagerForClass')->willReturn($entityManager);

        $serializer = $this->createStub(SerializerInterface::class);
        $serializer->method('serialize')->willReturnCallback(function (object $object, string $format, array $context) use ($writerData): string {
            $this->writerSerialized[] = $object;

            return ($writerData ?? static fn (object $object): string => '{"@id":"/_/layouts/' . ($object->reference ?? 'first') . '","admin":true}')($object, $format, $context);
        });

        $formats = ['jsonld' => ['application/ld+json']];
        $tokenStorage ??= new TokenStorage();
        $handler = $this->handler = new PublishMercureUpdatesHandler(
            new HubRegistry($hub, ['default' => $hub]),
            new AnonymousResourceReader(new SubRequestKernel($httpKernel), $tokenStorage, []),
            new WriterResourceReader($serializer, $this->createStub(SerializerContextBuilderInterface::class), $metadataFactory, $registry, $tokenStorage, [], $formats),
            $formats,
            $withLogger ? $this->logger : null,
        );

        $sendersLocator = $this->createStub(SendersLocatorInterface::class);
        $sendersLocator->method('getSenders')->willReturnCallback(fn (): iterable => $routed ? ['async' => $this->createStub(SenderInterface::class)] : []);

        $usageFactory = $this->createStub(ComponentUsageMetadataFactory::class);
        $usageFactory->method('create')->willReturn(new ComponentUsageMetadata($uses, 0, 0));

        return new MercureResourcePublisher(
            $iriConverter,
            $requestStack ?? new RequestStack(),
            new PublishableStatusChecker($registry, new PublishableAttributeReader($registry), $this->createStub(AuthorizationCheckerInterface::class), "is_granted('ROLE_ADMIN')"),
            $registry,
            $handler,
            $metadataFactory,
            $resourceClassResolver,
            $messageBus,
            $sendersLocator,
            $tokenStorage,
            null,
            null,
            $withLogger ? $this->logger : null,
            $lastWriteResolver,
            $usageFactory,
        );
    }

    private function recordingHub(): callable
    {
        return function (Update $update): string {
            $this->updates[] = $update;

            return 'urn:uuid:published';
        };
    }

    /**
     * @return list<array{string, string, bool}>
     */
    private function publishedShape(): array
    {
        return array_map(static fn (Update $update): array => [implode(', ', $update->getTopics()), (string) $update->getData(), $update->isPrivate()], $this->updates);
    }

    private function publishable(string $reference, ?string $publishedAt): DummyPublishableComponent
    {
        $component = new DummyPublishableComponent();
        $component->reference = $reference;
        $component->setPublishedAt(null === $publishedAt ? null : new \DateTime($publishedAt));

        return $component;
    }

    /**
     * @param list<object> $dispatched
     */
    private function recordingBus(array &$dispatched): MessageBusInterface
    {
        $messageBus = $this->createStub(MessageBusInterface::class);
        $messageBus->method('dispatch')->willReturnCallback(static function (object $message) use (&$dispatched): Envelope {
            $dispatched[] = $message;

            return new Envelope($message);
        });

        return $messageBus;
    }

    private function layout(string $reference): Layout
    {
        $layout = new Layout();
        $layout->reference = $reference;

        return $layout;
    }

    private function failingFor(string $failingTopic, \Throwable $exception): callable
    {
        return function (Update $update) use ($failingTopic, $exception): string {
            $topic = $update->getTopics()[0];
            if ($topic === $failingTopic) {
                throw $exception;
            }
            $this->published[] = $topic;

            return 'urn:uuid:published';
        };
    }

    private function hubFailure(): MercureRuntimeException
    {
        return new MercureRuntimeException('Failed to send an update.', 0, new TransportException('Could not resolve host: hub'));
    }

    public function test_the_service_definition_wires_the_optional_collaborators_by_name(): void
    {
        $container = new ContainerBuilder();
        (new PhpFileLoader($container, new FileLocator(__DIR__ . '/../../src/Resources/config')))->load('services_doctrine_orm_mercure_publisher.php');

        $definition = $container->getDefinition('cwa_api.mercure.resource_publisher');

        foreach (['$logger' => 'logger', '$messageBus' => 'messenger.default_bus', '$sendersLocator' => 'messenger.senders_locator', '$tokenStorage' => 'security.token_storage'] as $argument => $id) {
            $reference = $definition->getArgument($argument);
            self::assertInstanceOf(Reference::class, $reference);
            self::assertSame($id, (string) $reference);
            self::assertSame(ContainerInterface::NULL_ON_INVALID_REFERENCE, $reference->getInvalidBehavior());
        }
        $lastWriteResolver = $definition->getArgument('$lastWriteResolver');
        self::assertSame('cwa_api.helper.realtime.last_write_resolver', (string) $lastWriteResolver);
        self::assertSame(ContainerInterface::EXCEPTION_ON_INVALID_REFERENCE, $lastWriteResolver->getInvalidBehavior());
        self::assertSame('cwa_api.metadata_factory.component_usage', (string) $definition->getArgument('$componentUsageFactory'));
        self::assertSame('cwa_api.message_handler.publish_mercure_updates', (string) $definition->getArgument('$publishUpdatesHandler'));
        self::assertSame([['event' => 'kernel.terminate', 'method' => 'onKernelTerminate']], $definition->getTag('kernel.event_listener'));
        self::assertSame([['method' => 'reset']], $definition->getTag('kernel.reset'));
    }

    public function test_a_resource_with_no_operation_is_not_published(): void
    {
        $publisher = $this->buildPublisher($this->failingFor('', $this->hubFailure()), resourceMetadata: new ResourceMetadataCollection(Layout::class, []));
        $publisher->add($this->layout('first'), 'updated');

        $publisher->propagate();

        self::assertSame([], $this->published);
    }

    public function test_a_hub_failure_does_not_throw_out_of_propagate(): void
    {
        $publisher = $this->buildPublisher($this->failingFor('https://example.com/_/layouts/first', $this->hubFailure()));
        $publisher->add($this->layout('first'), 'deleted');

        $publisher->propagate();

        self::assertSame([], $this->published);
    }

    public function test_a_hub_failure_is_logged_at_error_level_with_the_topic_and_the_exception(): void
    {
        $exception = $this->hubFailure();
        $publisher = $this->buildPublisher($this->failingFor('https://example.com/_/layouts/first', $exception));
        $publisher->add($this->layout('first'), 'deleted');

        $publisher->propagate();

        self::assertCount(1, $this->logger->records);
        [$level, $message, $context] = $this->logger->records[0];
        self::assertSame(LogLevel::ERROR, $level);
        self::assertStringContainsString('https://example.com/_/layouts/first', $message);
        self::assertStringContainsString('Failed to send an update.', $message);
        self::assertSame(['https://example.com/_/layouts/first'], $context['topics']);
        self::assertSame('https://example.com/_/layouts/first', $context['resource']);
        self::assertSame($exception, $context['exception']);
    }

    public function test_the_remaining_updates_are_still_published_after_one_fails(): void
    {
        $publisher = $this->buildPublisher($this->failingFor('https://example.com/_/layouts/second', $this->hubFailure()));
        $publisher->add($this->layout('first'), 'deleted');
        $publisher->add($this->layout('second'), 'deleted');
        $publisher->add($this->layout('third'), 'deleted');

        $publisher->propagate();

        self::assertSame(['https://example.com/_/layouts/first', 'https://example.com/_/layouts/third'], $this->published);
        self::assertCount(1, $this->logger->records);
    }

    public function test_an_http_client_exception_raised_by_a_hub_is_treated_as_a_hub_failure(): void
    {
        $publisher = $this->buildPublisher($this->failingFor('https://example.com/_/layouts/first', new TransportException('Connection refused')));
        $publisher->add($this->layout('first'), 'deleted');
        $publisher->add($this->layout('second'), 'deleted');

        $publisher->propagate();

        self::assertSame(['https://example.com/_/layouts/second'], $this->published);
        self::assertCount(1, $this->logger->records);
    }

    public function test_a_hub_failure_without_a_logger_does_not_throw(): void
    {
        $publisher = $this->buildPublisher($this->failingFor('https://example.com/_/layouts/first', $this->hubFailure()), withLogger: false);
        $publisher->add($this->layout('first'), 'deleted');
        $publisher->add($this->layout('second'), 'deleted');

        $publisher->propagate();

        self::assertSame(['https://example.com/_/layouts/second'], $this->published);
    }

    public function test_a_hub_failure_from_a_messenger_dispatch_handled_synchronously_by_a_routed_transport_is_logged(): void
    {
        $exception = $this->hubFailure();
        $messageBus = $this->createStub(MessageBusInterface::class);
        $messageBus->method('dispatch')->willReturnCallback(static function (object $message) use ($exception): Envelope {
            throw new HandlerFailedException(new Envelope($message), [$exception]);
        });
        $publisher = $this->buildPublisher(static fn (): string => 'urn:uuid:published', $messageBus, routed: true);
        $publisher->add($this->layout('first'), 'deleted');
        $publisher->add($this->layout('second'), 'deleted');

        $publisher->propagate();

        self::assertCount(2, $this->logger->records);
        self::assertSame($exception, $this->logger->records[0][2]['exception']);
    }

    public function test_an_exception_that_is_not_a_hub_failure_is_not_swallowed(): void
    {
        $publisher = $this->buildPublisher($this->failingFor('https://example.com/_/layouts/first', new \LogicException('A programming error')));
        $publisher->add($this->layout('first'), 'deleted');

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('A programming error');

        $publisher->propagate();
    }

    public function test_the_reentrancy_guard_is_lowered_after_a_hub_failure(): void
    {
        $publisher = $this->buildPublisher($this->failingFor('https://example.com/_/layouts/first', $this->hubFailure()));
        $publisher->add($this->layout('first'), 'deleted');
        $publisher->propagate();

        $publisher->add($this->layout('second'), 'deleted');
        $publisher->propagate();

        self::assertSame(['https://example.com/_/layouts/second'], $this->published);
    }

    public function test_the_reentrancy_guard_is_lowered_after_an_exception_that_is_not_swallowed(): void
    {
        $publisher = $this->buildPublisher($this->failingFor('https://example.com/_/layouts/first', new \LogicException('A programming error')));
        $publisher->add($this->layout('first'), 'deleted');
        try {
            $publisher->propagate();
            self::fail('The exception was swallowed.');
        } catch (\LogicException) {
        }

        $publisher->add($this->layout('second'), 'deleted');
        $publisher->propagate();

        self::assertSame(['https://example.com/_/layouts/second'], $this->published);
    }

    public function test_the_public_update_is_the_anonymous_read_and_the_writer_view_follows_privately_on_the_admin_topic(): void
    {
        $publisher = $this->buildPublisher($this->recordingHub());
        $publisher->add($this->layout('first'), 'updated');

        $publisher->propagate();

        self::assertSame([
            ['https://example.com/_/layouts/first', '{"@id":"/_/layouts/first","public":true}', false],
            ['https://example.com/_/layouts/first?draft=1', '{"@id":"/_/layouts/first","admin":true}', true],
        ], $this->publishedShape());
    }

    public function test_the_anonymous_read_asks_for_the_resource_path_in_the_first_format(): void
    {
        $publisher = $this->buildPublisher($this->recordingHub());
        $publisher->add($this->layout('first'), 'created');

        $publisher->propagate();

        self::assertCount(1, $this->anonymousRequests);
        self::assertSame('/_/layouts/first', $this->anonymousRequests[0]->getPathInfo());
        self::assertSame('application/ld+json', $this->anonymousRequests[0]->headers->get('Accept'));
    }

    public function test_a_resource_an_anonymous_caller_cannot_read_and_the_write_did_not_hide_publishes_only_the_writer_view(): void
    {
        $publisher = $this->buildPublisher($this->recordingHub(), anonymousResponse: $this->denied());
        $publisher->add($this->layout('first'), 'updated');

        $publisher->propagate();

        self::assertSame([['https://example.com/_/layouts/first?draft=1', '{"@id":"/_/layouts/first","admin":true}', true]], $this->publishedShape());
    }

    /**
     * @return iterable<string, array{class-string, \Closure(): object, array<string, array{mixed, mixed}>}>
     */
    public static function writesThatHide(): iterable
    {
        yield 'a route going live in the future' => [Route::class, static fn (): Route => new Route(), ['liveAt' => [new \DateTimeImmutable('-1 day'), new \DateTimeImmutable('+1 day')]]];
        yield 'a route made a draft' => [Route::class, static fn (): Route => new Route(), ['liveAt' => [new \DateTimeImmutable('-1 day'), null]]];
        yield 'a route given an end in the past' => [Route::class, static fn (): Route => new Route(), ['liveUntil' => [null, new \DateTimeImmutable('-1 hour')]]];
        yield 'a route end moved into the past' => [Route::class, static fn (): Route => new Route(), ['liveUntil' => [new \DateTimeImmutable('+1 day'), new \DateTimeImmutable('-1 hour')]]];
        yield 'a page losing its route' => [Page::class, static fn (): Page => new Page(), ['route' => [new Route(), null]]];
        yield 'a page moved under another page' => [Page::class, static fn (): Page => new Page(), ['parentPage' => [null, new Page()]]];
        yield 'page data moved under other page data' => [PageData::class, static fn (): PageData => new PageData(), ['parentPageData' => [new PageData(), null]]];
    }

    /**
     * @param class-string                       $class
     * @param array<string, array{mixed, mixed}> $changeSet
     */
    #[DataProvider('writesThatHide')]
    public function test_a_write_that_hid_a_resource_publishes_a_public_delete_before_the_writer_view(string $class, \Closure $resource, array $changeSet): void
    {
        $publisher = $this->buildPublisher($this->recordingHub(), anonymousResponse: $this->denied(), resourceClass: $class, changeSet: $changeSet);
        $publisher->add($resource(), 'updated');

        $publisher->propagate();

        self::assertSame([
            ['https://example.com/_/layouts/first', '{"@id":"\\/_\\/layouts\\/first"}', false],
            ['https://example.com/_/layouts/first?draft=1', '{"@id":"/_/layouts/first","admin":true}', true],
        ], $this->publishedShape());
    }

    public function test_a_position_put_in_the_bin_is_published_as_deleted_and_one_already_there_not_at_all(): void
    {
        $binned = self::binned();
        $publisher = $this->buildPublisher($this->recordingHub(), resourceClass: ComponentPosition::class, changeSet: ['deletedAt' => [null, $binned->getDeletedAt()]]);
        $publisher->add($binned, 'updated');
        $publisher->add($binned, 'updated');
        $publisher->propagate();

        self::assertSame([['https://example.com/_/layouts/first', '{"@id":"\\/_\\/layouts\\/first"}', false]], $this->publishedShape());

        $this->updates = [];
        $publisher = $this->buildPublisher($this->recordingHub(), resourceClass: ComponentPosition::class, changeSet: ['sortValue' => [0, 1]]);
        $publisher->add(self::binned(), 'updated');
        $publisher->propagate();

        self::assertSame([], $this->publishedShape());
    }

    /**
     * @return iterable<string, array{array<string, array{mixed, mixed}>, bool, ?string, bool, 4?: int}>
     */
    public static function provideBinnedComponents(): iterable
    {
        $now = new \DateTimeImmutable();
        yield 'its position is binned by the write' => [['deletedAt' => [null, $now]], true, '-1 day', true];
        yield 'something else uses it' => [['deletedAt' => [null, $now]], true, '-1 day', false, 2];
        yield 'its position comes out of the bin' => [['deletedAt' => [$now, null]], true, '-1 day', false];
        yield 'another component is binned' => [['deletedAt' => [null, $now]], false, '-1 day', false];
        yield 'a draft is never named' => [['deletedAt' => [null, $now]], true, null, false];
    }

    /**
     * @param array<string, array{mixed, mixed}> $changeSet
     */
    #[DataProvider('provideBinnedComponents')]
    public function test_a_component_hidden_with_its_position_is_publicly_deleted(array $changeSet, bool $holdsIt, ?string $publishedAt, bool $isDeleted, int $uses = 1): void
    {
        $component = $this->publishable('first', $publishedAt);
        $position = self::binned();
        $position->component = $holdsIt ? $component : $this->publishable('other', '-1 day');
        $publisher = $this->buildPublisher($this->recordingHub(), anonymousResponse: $this->denied(), resourceClass: DummyPublishableComponent::class, changeSet: $changeSet, scheduledUpdates: [new Layout(), $position], uses: $uses);
        $publisher->add($component, 'updated');
        $publisher->propagate();

        $public = array_filter($this->publishedShape(), static fn (array $update): bool => false === $update[2]);
        self::assertSame($isDeleted ? [['https://example.com/_/layouts/first', '{"@id":"\\/_\\/layouts\\/first"}', false]] : [], array_values($public));
    }

    private static function binned(): ComponentPosition
    {
        $position = new ComponentPosition();
        $position->componentGroup = new ComponentGroup();
        $position->bin(new \DateTimeImmutable());

        return $position;
    }

    /**
     * @return iterable<string, array{class-string, \Closure(): object, array<string, array{mixed, mixed}>}>
     */
    public static function writesThatDidNotHide(): iterable
    {
        yield 'a scheduled route rescheduled' => [Route::class, static fn (): Route => new Route(), ['liveAt' => [new \DateTimeImmutable('+1 day'), new \DateTimeImmutable('+2 days')]]];
        yield 'a draft route scheduled' => [Route::class, static fn (): Route => new Route(), ['liveAt' => [null, new \DateTimeImmutable('+1 day')]]];
        yield 'a live route moved to an earlier date' => [Route::class, static fn (): Route => new Route(), ['liveAt' => [new \DateTimeImmutable('-1 day'), new \DateTimeImmutable('-2 days')]]];
        yield 'a route given an end in the future' => [Route::class, static fn (): Route => new Route(), ['liveUntil' => [null, new \DateTimeImmutable('+1 day')]]];
        yield 'an ended route given an earlier end' => [Route::class, static fn (): Route => new Route(), ['liveUntil' => [new \DateTimeImmutable('-1 hour'), new \DateTimeImmutable('-2 hours')]]];
        yield 'an ended route whose end is cleared' => [Route::class, static fn (): Route => new Route(), ['liveUntil' => [new \DateTimeImmutable('-1 hour'), null]]];
        yield 'a route renamed' => [Route::class, static fn (): Route => new Route(), ['path' => ['/a', '/b']]];
        yield 'a page given a route' => [Page::class, static fn (): Page => new Page(), ['route' => [null, new Route()]]];
        yield 'a page given another route' => [Page::class, static fn (): Page => new Page(), ['route' => [new Route(), new Route()]]];
        yield 'a page retitled' => [Page::class, static fn (): Page => new Page(), ['title' => ['a', 'b']]];
        yield 'a layout moved under a page field it does not have' => [Layout::class, static fn (): Layout => new Layout(), ['parentPage' => [null, new Page()]]];
    }

    /**
     * @param class-string                       $class
     * @param array<string, array{mixed, mixed}> $changeSet
     */
    #[DataProvider('writesThatDidNotHide')]
    public function test_a_write_that_did_not_hide_a_resource_publishes_nothing_publicly_when_it_cannot_be_read(string $class, \Closure $resource, array $changeSet): void
    {
        $publisher = $this->buildPublisher($this->recordingHub(), anonymousResponse: $this->denied(), resourceClass: $class, changeSet: $changeSet);
        $publisher->add($resource(), 'updated');

        $publisher->propagate();

        self::assertSame([['https://example.com/_/layouts/first?draft=1', '{"@id":"/_/layouts/first","admin":true}', true]], $this->publishedShape());
    }

    public function test_a_resource_still_readable_after_a_write_that_could_hide_it_publishes_its_public_payload(): void
    {
        $publisher = $this->buildPublisher($this->recordingHub(), resourceClass: Page::class, changeSet: ['parentPage' => [null, new Page()]]);
        $publisher->add(new Page(), 'updated');

        $publisher->propagate();

        self::assertSame([
            ['https://example.com/_/layouts/first', '{"@id":"/_/layouts/first","public":true}', false],
            ['https://example.com/_/layouts/first?draft=1', '{"@id":"/_/layouts/first","admin":true}', true],
        ], $this->publishedShape());
    }

    public function test_a_resource_hidden_by_a_write_that_cannot_be_serialized_for_the_writer_publishes_only_the_delete(): void
    {
        $publisher = $this->buildPublisher($this->recordingHub(), anonymousResponse: $this->denied(), writerData: static fn (): never => throw new InvalidArgumentException('No IRI'), resourceClass: Route::class, changeSet: ['liveAt' => [new \DateTimeImmutable('-1 day'), null]]);
        $publisher->add(new Route(), 'updated');

        $publisher->propagate();

        self::assertSame([['https://example.com/_/layouts/first', '{"@id":"\\/_\\/layouts\\/first"}', false]], $this->publishedShape());
    }

    private function denied(): \Closure
    {
        return static fn (): never => throw new NotFoundHttpException();
    }

    public function test_the_writer_view_is_serialized_with_the_mercure_update_marker(): void
    {
        $contexts = [];
        $publisher = $this->buildPublisher($this->recordingHub(), writerData: static function (object $object, string $format, array $context) use (&$contexts): string {
            $contexts[] = $context;

            return '{"@id":"/_/layouts/first","admin":true}';
        });
        $publisher->add($this->layout('first'), 'updated');

        $publisher->propagate();

        self::assertCount(1, $contexts);
        self::assertTrue($contexts[0][MercureResourcePublisher::NORMALIZATION_CONTEXT_KEY]);
    }

    public function test_the_writer_view_is_not_published_when_it_is_the_public_payload(): void
    {
        $publisher = $this->buildPublisher($this->recordingHub(), writerData: static fn (object $object): string => '{"@id":"/_/layouts/' . $object->reference . '","public":true}');
        $publisher->add($this->layout('first'), 'updated');

        $publisher->propagate();

        self::assertSame([['https://example.com/_/layouts/first', '{"@id":"/_/layouts/first","public":true}', false]], $this->publishedShape());
    }

    public function test_the_writer_view_is_not_published_when_only_the_identifiers_made_per_serialization_differ(): void
    {
        $publisher = $this->buildPublisher(
            $this->recordingHub(),
            anonymousResponse: static fn (): Response => new Response('{"@id":"/_/layouts/first","_metadata":{"@id":"\/.well-known\/genid\/aaa","persisted":true},"x":{"@id":"/.well-known/genid/ccc"},"m":[{"@id":"\/_api\/_\/media_objects\/0a1b","y":1},{"@id":"/_/media_objects/2c3d"}]}'),
            writerData: static fn (): string => '{"@id":"/_/layouts/first","_metadata":{"@id":"\/.well-known\/genid\/bbb","persisted":true},"x":{"@id":"/.well-known/genid/ddd"},"m":[{"@id":"\/_api\/_\/media_objects\/4e5f","y":1},{"@id":"/_/media_objects/6a7b"}]}',
        );
        $publisher->add($this->layout('first'), 'updated');

        $publisher->propagate();

        self::assertCount(1, $this->updates);
        self::assertFalse($this->updates[0]->isPrivate());
    }

    public function test_a_writer_view_with_different_content_is_published_even_with_the_same_blank_node_ids(): void
    {
        $publisher = $this->buildPublisher(
            $this->recordingHub(),
            anonymousResponse: static fn (): Response => new Response('{"@id":"/_/layouts/first","_metadata":{"@id":"\/.well-known\/genid\/aaa"}}'),
            writerData: static fn (): string => '{"@id":"/_/layouts/first","_metadata":{"@id":"\/.well-known\/genid\/aaa","admin":true}}',
        );
        $publisher->add($this->layout('first'), 'updated');

        $publisher->propagate();

        self::assertCount(2, $this->updates);
    }

    public function test_a_writer_view_that_cannot_be_serialized_leaves_only_the_public_update(): void
    {
        $publisher = $this->buildPublisher($this->recordingHub(), writerData: static fn (): never => throw new InvalidArgumentException('No IRI'));
        $publisher->add($this->layout('first'), 'updated');

        $publisher->propagate();

        self::assertSame([['https://example.com/_/layouts/first', '{"@id":"/_/layouts/first","public":true}', false]], $this->publishedShape());
    }

    public function test_a_removed_resource_is_one_public_delete_without_an_anonymous_read(): void
    {
        $publisher = $this->buildPublisher($this->recordingHub());
        $publisher->add($this->layout('first'), 'deleted');

        $publisher->propagate();

        self::assertSame([['https://example.com/_/layouts/first', '{"@id":"\\/_\\/layouts\\/first"}', false]], $this->publishedShape());
        self::assertSame([], $this->anonymousRequests);
    }

    public function test_a_removed_resource_deleted_by_a_known_writer_is_a_public_delete_then_a_private_delete_with_the_writer_echo(): void
    {
        $publisher = $this->buildPublisher($this->recordingHub(), lastWriteResolver: $this->lastWriteResolver('DELETE', self::CLIENT_ID));
        $publisher->add($this->layout('first'), 'deleted');

        $publisher->propagate();

        self::assertSame([
            ['https://example.com/_/layouts/first', '{"@id":"\\/_\\/layouts\\/first"}', false],
            ['https://example.com/_/layouts/first?draft=1', '{"@id":"\\/_\\/layouts\\/first","_metadata":{"deleted":true,"lastWrite":{"clientId":"' . self::CLIENT_ID . '","userId":"writer","at":"2026-10-21T10:00:00.250+00:00"}}}', true],
        ], $this->publishedShape());
        self::assertSame([], $this->anonymousRequests);
    }

    public function test_a_removed_resource_deleted_by_a_known_writer_on_custom_topics_echoes_on_their_draft_topics(): void
    {
        $publisher = $this->buildPublisher($this->recordingHub(), resourceMetadata: new ResourceMetadataCollection(Layout::class, [
            new ApiResource(operations: [new Get(mercure: ['topics' => ['https://example.com/a', 'https://example.com/b']])]),
        ]), lastWriteResolver: $this->lastWriteResolver('DELETE', self::CLIENT_ID));
        $publisher->add($this->layout('first'), 'deleted');

        $publisher->propagate();

        self::assertSame([
            ['https://example.com/a, https://example.com/b', false],
            ['https://example.com/a?draft=1, https://example.com/b?draft=1', true],
        ], array_map(static fn (array $shape): array => [$shape[0], $shape[2]], $this->publishedShape()));
    }

    public function test_a_removed_resource_without_a_writer_echo_is_only_the_public_delete(): void
    {
        $publisher = $this->buildPublisher($this->recordingHub(), lastWriteResolver: $this->lastWriteResolver('DELETE', null));
        $publisher->add($this->layout('first'), 'deleted');

        $publisher->propagate();

        self::assertSame([['https://example.com/_/layouts/first', '{"@id":"\\/_\\/layouts\\/first"}', false]], $this->publishedShape());
    }

    public function test_an_asynchronous_delete_by_a_known_writer_dispatches_the_public_and_private_deletes_in_order_as_one_message(): void
    {
        $dispatched = [];
        $publisher = $this->buildPublisher($this->recordingHub(), $this->recordingBus($dispatched), lastWriteResolver: $this->lastWriteResolver('DELETE', self::CLIENT_ID), routed: true);
        $publisher->add($this->layout('first'), 'deleted');

        $publisher->propagate();

        self::assertCount(1, $dispatched);
        self::assertInstanceOf(PublishMercureUpdatesMessage::class, $dispatched[0]);
        self::assertSame([], $this->updates);
        ($this->handler)($dispatched[0]);
        self::assertSame([false, true], array_map(static fn (Update $update): bool => $update->isPrivate(), $this->updates));
    }

    private function lastWriteResolver(string $method, ?string $clientId): LastWriteResolver
    {
        $request = Request::create('/_/layouts/first', $method);
        if (null !== $clientId) {
            $request->headers->set(LastWriteResolver::HEADER, $clientId);
        }
        $requestStack = new RequestStack();
        $requestStack->push($request);
        $tokenStorage = new TokenStorage();
        $tokenStorage->setToken(new UsernamePasswordToken(new InMemoryUser('writer', null), 'main'));

        return new LastWriteResolver($requestStack, new RealtimeUserResolver($tokenStorage, $this->createStub(IriConverterInterface::class)), new MockClock('2026-10-21T10:00:00.250+00:00'));
    }

    public function test_static_data_is_published_once_as_configured(): void
    {
        $publisher = $this->buildPublisher($this->recordingHub(), resourceMetadata: new ResourceMetadataCollection(Layout::class, [
            new ApiResource(operations: [new Get(mercure: ['data' => '{"static":true}', 'private' => true])]),
        ]));
        $publisher->add($this->layout('first'), 'updated');

        $publisher->propagate();

        self::assertSame([['https://example.com/_/layouts/first', '{"static":true}', true]], $this->publishedShape());
        self::assertSame([], $this->anonymousRequests);
    }

    public function test_configured_topics_get_the_admin_query_for_the_writer_view(): void
    {
        $publisher = $this->buildPublisher($this->recordingHub(), resourceMetadata: new ResourceMetadataCollection(Layout::class, [
            new ApiResource(operations: [new Get(mercure: ['topics' => ['https://example.com/a', 'https://example.com/b?draft=1']])]),
        ]));
        $publisher->add($this->layout('first'), 'updated');

        $publisher->propagate();

        self::assertSame([
            ['https://example.com/a, https://example.com/b?draft=1', '{"@id":"/_/layouts/first","public":true}', false],
            ['https://example.com/a?draft=1, https://example.com/b?draft=1', '{"@id":"/_/layouts/first","admin":true}', true],
        ], $this->publishedShape());
    }

    public function test_a_resource_configured_as_private_publishes_its_live_update_and_its_delete_privately_on_the_live_topic(): void
    {
        $publisher = $this->buildPublisher($this->recordingHub(), resourceMetadata: new ResourceMetadataCollection(Layout::class, [
            new ApiResource(operations: [new Get(mercure: ['private' => true])]),
        ]));
        $publisher->add($this->layout('first'), 'updated');
        $publisher->add($this->layout('second'), 'deleted');

        $publisher->propagate();

        self::assertSame([
            ['https://example.com/_/layouts/first', '{"@id":"/_/layouts/first","public":true}', true],
            ['https://example.com/_/layouts/first?draft=1', '{"@id":"/_/layouts/first","admin":true}', true],
            ['https://example.com/_/layouts/second', '{"@id":"\\/_\\/layouts\\/second"}', true],
        ], $this->publishedShape());
    }

    public function test_a_removed_draft_is_deleted_under_its_plain_iri_on_both_deletes(): void
    {
        $publisher = $this->buildPublisher($this->recordingHub(), resourceClass: DummyPublishableComponent::class, lastWriteResolver: $this->lastWriteResolver('DELETE', self::CLIENT_ID));
        $publisher->add($this->publishable('first', null), 'deleted');

        $publisher->propagate();

        self::assertSame([
            ['https://example.com/_/layouts/first?draft=1', '{"@id":"\\/_\\/layouts\\/first"}', false],
            ['https://example.com/_/layouts/first?draft=1', '{"@id":"\\/_\\/layouts\\/first","_metadata":{"deleted":true,"lastWrite":{"clientId":"' . self::CLIENT_ID . '","userId":"writer","at":"2026-10-21T10:00:00.250+00:00"}}}', true],
        ], $this->publishedShape());
    }

    public function test_a_created_resource_that_cannot_be_read_publishes_no_public_delete_whatever_its_change_set(): void
    {
        $publisher = $this->buildPublisher($this->recordingHub(), anonymousResponse: $this->denied(), resourceClass: Page::class, changeSet: ['parentPage' => [null, null], 'route' => [null, null]]);
        $publisher->add(new Page(), 'created');

        $publisher->propagate();

        self::assertSame([['https://example.com/_/layouts/first?draft=1', '{"@id":"/_/layouts/first","admin":true}', true]], $this->publishedShape());
    }

    /**
     * @return iterable<string, array{list<string>}>
     */
    public static function createdAndUpdated(): iterable
    {
        yield 'updated first' => [['updated', 'created']];
        yield 'created first' => [['created', 'updated']];
    }

    /**
     * @param list<string> $types
     */
    #[DataProvider('createdAndUpdated')]
    public function test_a_resource_created_and_updated_in_one_flush_is_published_once_as_created(array $types): void
    {
        $publisher = $this->buildPublisher($this->recordingHub(), anonymousResponse: $this->denied(), resourceClass: Page::class, changeSet: ['parentPage' => [null, new Page()]]);
        $page = new Page();
        foreach ($types as $type) {
            $publisher->add($page, $type);
        }

        $publisher->propagate();

        self::assertSame([['https://example.com/_/layouts/first?draft=1', '{"@id":"/_/layouts/first","admin":true}', true]], $this->publishedShape());
    }

    public function test_a_draft_is_published_only_privately_on_its_draft_topic(): void
    {
        $publisher = $this->buildPublisher($this->recordingHub(), resourceClass: DummyPublishableComponent::class);
        $publisher->add($this->publishable('first', null), 'updated');

        $publisher->propagate();

        self::assertSame([['https://example.com/_/layouts/first?draft=1', '{"@id":"/_/layouts/first","admin":true}', true]], $this->publishedShape());
        self::assertSame([], $this->anonymousRequests);
    }

    public function test_a_draft_that_was_never_published_publishes_no_delete_when_its_date_changes(): void
    {
        $publisher = $this->buildPublisher($this->recordingHub(), resourceClass: DummyPublishableComponent::class, changeSet: ['publishedAt' => [null, new \DateTime('2999-01-01')]]);
        $publisher->add($this->publishable('first', '2999-01-01'), 'updated');

        $publisher->propagate();

        self::assertSame([['https://example.com/_/layouts/first?draft=1', '{"@id":"/_/layouts/first","admin":true}', true]], $this->publishedShape());
    }

    public function test_a_draft_whose_writer_view_cannot_be_serialized_publishes_nothing(): void
    {
        $publisher = $this->buildPublisher($this->recordingHub(), writerData: static fn (): never => throw new InvalidArgumentException('No IRI'), resourceClass: DummyPublishableComponent::class);
        $publisher->add($this->publishable('first', null), 'updated');

        $publisher->propagate();

        self::assertSame([], $this->updates);
    }

    public function test_a_published_resource_moved_to_a_future_date_is_deleted_from_its_public_topic_before_the_private_update(): void
    {
        $publisher = $this->buildPublisher($this->recordingHub(), resourceClass: DummyPublishableComponent::class, changeSet: ['publishedAt' => [new \DateTime('-1 day'), new \DateTime('2999-01-01')]]);
        $component = $this->publishable('first', '2999-01-01');
        $publisher->add($component, 'updated');

        $publisher->propagate();

        self::assertSame([
            ['https://example.com/_/layouts/first', '{"@id":"\\/_\\/layouts\\/first"}', false],
            ['https://example.com/_/layouts/first?draft=1', '{"@id":"/_/layouts/first","admin":true}', true],
        ], $this->publishedShape());
    }

    public function test_a_resource_added_again_after_its_change_set_is_cleared_is_still_deleted_from_its_public_topic(): void
    {
        $publisher = $this->buildPublisher($this->recordingHub(), resourceClass: DummyPublishableComponent::class, changeSet: ['publishedAt' => [new \DateTime('-1 day'), new \DateTime('2999-01-01')]]);
        $component = $this->publishable('first', '2999-01-01');
        $publisher->add($component, 'updated');
        $publisher->add($component, 'updated');

        $publisher->propagate();

        self::assertSame(['https://example.com/_/layouts/first', 'https://example.com/_/layouts/first?draft=1'], array_map(static fn (Update $update): string => $update->getTopics()[0], $this->updates));
    }

    public function test_a_published_resource_is_read_anonymously(): void
    {
        $publisher = $this->buildPublisher($this->recordingHub(), resourceClass: DummyPublishableComponent::class);
        $publisher->add($this->publishable('first', '-1 day'), 'updated');

        $publisher->propagate();

        self::assertCount(1, $this->anonymousRequests);
        self::assertSame(['https://example.com/_/layouts/first', 'https://example.com/_/layouts/first?draft=1'], array_map(static fn (Update $update): string => $update->getTopics()[0], $this->updates));
    }

    public function test_a_draft_whose_publication_date_has_passed_is_still_a_draft_until_it_is_merged(): void
    {
        $publisher = $this->buildPublisher($this->recordingHub(), resourceClass: DummyPublishableComponent::class);
        $draft = $this->publishable('first', '-1 day');
        $draft->setPublishedResource($this->publishable('published', '-2 days'));
        $publisher->add($draft, 'updated');

        $publisher->propagate();

        self::assertSame([['https://example.com/_/layouts/first?draft=1', '{"@id":"/_/layouts/first","admin":true}', true]], $this->publishedShape());
        self::assertSame([], $this->anonymousRequests);
    }

    public function test_an_asynchronous_publish_dispatches_one_message_and_reads_nothing_until_it_is_handled(): void
    {
        $dispatched = [];
        $publisher = $this->buildPublisher($this->recordingHub(), $this->recordingBus($dispatched), routed: true);
        $publisher->add($this->layout('first'), 'updated');

        $publisher->propagate();

        self::assertCount(1, $dispatched);
        self::assertInstanceOf(PublishMercureUpdatesMessage::class, $dispatched[0]);
        self::assertNull($dispatched[0]->hub);
        self::assertSame([], $this->anonymousRequests);
        self::assertSame([], $this->writerSerialized);
        self::assertSame([], $this->updates);

        ($this->handler)(unserialize(serialize($dispatched[0])));

        self::assertSame([[false, '{"@id":"/_/layouts/first","public":true}'], [true, '{"@id":"/_/layouts/first","admin":true}']], array_map(static fn (Update $update): array => [$update->isPrivate(), $update->getData()], $this->updates));
    }

    public function test_an_asynchronous_publish_names_the_configured_hub(): void
    {
        $dispatched = [];
        $publisher = $this->buildPublisher($this->recordingHub(), $this->recordingBus($dispatched), resourceMetadata: new ResourceMetadataCollection(Layout::class, [
            new ApiResource(operations: [new Get(mercure: ['hub' => 'default'])]),
        ]), routed: true);
        $publisher->add($this->layout('first'), 'updated');

        $publisher->propagate();

        self::assertSame('default', $dispatched[0]->hub);
    }

    public function test_a_message_no_transport_is_routed_for_is_handled_in_process_and_not_dispatched(): void
    {
        $dispatched = [];
        $publisher = $this->buildPublisher($this->recordingHub(), $this->recordingBus($dispatched));
        $publisher->add($this->layout('first'), 'deleted');

        $publisher->propagate();

        self::assertSame([], $dispatched);
        self::assertCount(1, $this->updates);
    }

    public function test_a_publish_with_async_updates_disabled_goes_straight_to_the_hub(): void
    {
        $dispatched = [];
        $publisher = $this->buildPublisher($this->recordingHub(), $this->recordingBus($dispatched), resourceMetadata: new ResourceMetadataCollection(Layout::class, [
            new ApiResource(operations: [new Get(mercure: ['enable_async_update' => false])]),
        ]), routed: true);
        $publisher->add($this->layout('first'), 'updated');

        $publisher->propagate();

        self::assertSame([], $dispatched);
        self::assertCount(2, $this->updates);
    }

    public function test_a_failed_asynchronous_dispatch_is_logged_with_the_resource_topics(): void
    {
        $exception = $this->hubFailure();
        $messageBus = $this->createStub(MessageBusInterface::class);
        $messageBus->method('dispatch')->willReturnCallback(static function (object $message) use ($exception): Envelope {
            throw new HandlerFailedException(new Envelope($message), [$exception]);
        });
        $publisher = $this->buildPublisher($this->recordingHub(), $messageBus, routed: true);
        $publisher->add($this->layout('first'), 'updated');

        $publisher->propagate();

        self::assertCount(1, $this->logger->records);
        self::assertSame(['https://example.com/_/layouts/first'], $this->logger->records[0][2]['topics']);
        self::assertSame('https://example.com/_/layouts/first', $this->logger->records[0][2]['resource']);
    }

    public function test_an_http_client_failure_of_an_asynchronous_dispatch_is_logged(): void
    {
        $messageBus = $this->createStub(MessageBusInterface::class);
        $messageBus->method('dispatch')->willThrowException(new TransportException('Connection refused'));
        $publisher = $this->buildPublisher($this->recordingHub(), $messageBus, routed: true);
        $publisher->add($this->layout('first'), 'updated');

        $publisher->propagate();

        self::assertCount(1, $this->logger->records);
    }

    public function test_a_failed_public_update_does_not_stop_the_private_one_when_published_directly(): void
    {
        $publisher = $this->buildPublisher($this->failingFor('https://example.com/_/layouts/first', $this->hubFailure()));
        $publisher->add($this->layout('first'), 'updated');

        $publisher->propagate();

        self::assertSame(['https://example.com/_/layouts/first?draft=1'], $this->published);
        self::assertSame(['https://example.com/_/layouts/first'], $this->logger->records[0][2]['topics']);
    }

    private function inARequest(): RequestStack
    {
        $requestStack = new RequestStack();
        $requestStack->push(Request::create('https://admin.example.com/_/layouts/first', 'PATCH', server: ['HTTP_AUTHORIZATION' => 'Bearer jwt', 'HTTP_X_CWA_CLIENT_ID' => self::CLIENT_ID]));

        return $requestStack;
    }

    public function test_a_write_during_a_request_reads_and_publishes_nothing_until_the_kernel_terminates(): void
    {
        $publisher = $this->buildPublisher($this->recordingHub(), requestStack: $this->inARequest());
        $publisher->add($this->layout('first'), 'updated');
        $publisher->add($this->layout('second'), 'deleted');

        $publisher->propagate();

        self::assertSame([], $this->updates);
        self::assertSame([], $this->anonymousRequests);
        self::assertSame([], $this->writerSerialized);

        $publisher->onKernelTerminate();

        self::assertSame([
            ['https://example.com/_/layouts/first', '{"@id":"/_/layouts/first","public":true}', false],
            ['https://example.com/_/layouts/first?draft=1', '{"@id":"/_/layouts/first","admin":true}', true],
            ['https://example.com/_/layouts/second', '{"@id":"\\/_\\/layouts\\/second"}', false],
        ], $this->publishedShape());
    }

    public function test_the_anonymous_read_at_termination_uses_the_deployment_values_of_the_write_and_nothing_else(): void
    {
        $publisher = $this->buildPublisher($this->recordingHub(), requestStack: $this->inARequest());
        $publisher->add($this->layout('first'), 'updated');
        $publisher->propagate();

        $publisher->onKernelTerminate();

        self::assertSame('https://admin.example.com/_/layouts/first', $this->anonymousRequests[0]->getUri());
        self::assertFalse($this->anonymousRequests[0]->headers->has('Authorization'));
        self::assertFalse($this->anonymousRequests[0]->headers->has(LastWriteResolver::HEADER));
    }

    public function test_writes_queued_during_a_request_are_published_once(): void
    {
        $publisher = $this->buildPublisher($this->recordingHub(), requestStack: $this->inARequest());
        $publisher->add($this->layout('first'), 'deleted');
        $publisher->propagate();

        $publisher->onKernelTerminate();
        $publisher->onKernelTerminate();

        self::assertCount(1, $this->updates);
    }

    public function test_a_reset_drops_what_a_request_queued(): void
    {
        $publisher = $this->buildPublisher($this->recordingHub(), requestStack: $this->inARequest());
        $publisher->add($this->layout('first'), 'deleted');
        $publisher->propagate();

        $publisher->reset();
        $publisher->onKernelTerminate();

        self::assertSame([], $this->updates);
    }

    public function test_the_queue_is_cleared_when_publishing_at_termination_throws(): void
    {
        $publisher = $this->buildPublisher($this->failingFor('https://example.com/_/layouts/first', new \LogicException('A programming error')), requestStack: $this->inARequest());
        $publisher->add($this->layout('first'), 'deleted');
        $publisher->add($this->layout('second'), 'deleted');
        $publisher->propagate();

        try {
            $publisher->onKernelTerminate();
            self::fail('The exception was swallowed.');
        } catch (\LogicException) {
        }
        $publisher->onKernelTerminate();

        self::assertSame([], $this->published);
    }

    public function test_the_message_names_the_signed_in_writer_and_the_writer_echo_but_carries_no_token(): void
    {
        $dispatched = [];
        $tokenStorage = new TokenStorage();
        $user = new User('writer');
        (new \ReflectionProperty($user, 'id'))->setValue($user, Uuid::fromString('6f1c2d3e-4b5a-4c6d-8e7f-9a0b1c2d3e4f'));
        $tokenStorage->setToken(new UsernamePasswordToken($user, 'main', ['ROLE_ADMIN']));
        $publisher = $this->buildPublisher($this->recordingHub(), $this->recordingBus($dispatched), lastWriteResolver: $this->lastWriteResolver('PATCH', self::CLIENT_ID), requestStack: $this->inARequest(), routed: true, tokenStorage: $tokenStorage);
        $publisher->add($this->layout('first'), 'updated');

        $publisher->propagate();

        $message = $dispatched[0];
        self::assertSame(['class' => User::class, 'id' => '6f1c2d3e-4b5a-4c6d-8e7f-9a0b1c2d3e4f'], $message->writer);
        self::assertSame(['clientId' => self::CLIENT_ID, 'userId' => 'writer', 'at' => '2026-10-21T10:00:00.250+00:00'], $message->lastWrite);
        self::assertSame(['id' => 'first'], $message->identifier);
        self::assertSame('admin.example.com', $message->server['HTTP_HOST']);
        self::assertSame([], array_diff_key($message->server, array_flip(AnonymousResourceReader::DEPLOYMENT_SERVER_KEYS)));
        self::assertStringNotContainsString('Bearer', serialize($message));
    }
}

class RecordingLogger extends AbstractLogger
{
    /** @var array<int, array{0: mixed, 1: string, 2: array}> */
    public array $records = [];

    public function log($level, \Stringable|string $message, array $context = []): void
    {
        $this->records[] = [$level, (string) $message, $context];
    }
}
