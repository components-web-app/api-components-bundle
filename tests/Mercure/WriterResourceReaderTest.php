<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Tests\Mercure;

use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Exception\InvalidArgumentException;
use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\Resource\Factory\ResourceMetadataCollectionFactoryInterface;
use ApiPlatform\Metadata\Resource\ResourceMetadataCollection;
use ApiPlatform\State\SerializerContextBuilderInterface;
use Doctrine\Persistence\ManagerRegistry;
use Doctrine\Persistence\ObjectManager;
use PHPUnit\Framework\TestCase;
use Silverback\ApiComponentsBundle\Entity\Core\Layout;
use Silverback\ApiComponentsBundle\Helper\Realtime\LastWriteResolver;
use Silverback\ApiComponentsBundle\Mercure\CallerScopedStateInterface;
use Silverback\ApiComponentsBundle\Mercure\MercureResourcePublisher;
use Silverback\ApiComponentsBundle\Mercure\WriterResourceReader;
use Silverback\ApiComponentsBundle\Message\PublishMercureUpdatesMessage;
use Silverback\ApiComponentsBundle\Tests\Functional\TestBundle\Entity\User;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorage;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\User\InMemoryUser;
use Symfony\Component\Serializer\SerializerInterface;

class WriterResourceReaderTest extends TestCase
{
    private const array LAST_WRITE = ['clientId' => '0b9f7a3e-2c4d-4e5f-8a6b-7c8d9e0f1a2b', 'userId' => '/users/writer', 'at' => '2026-10-21T10:00:00.250+00:00'];

    private TokenStorage $tokenStorage;
    private UsernamePasswordToken $requestToken;
    private Layout $layout;
    private User $writer;

    /** @var list<array{object, string, array<string, mixed>, ?TokenInterface}> */
    private array $serialized = [];

    /** @var list<Request> */
    private array $contextRequests = [];

    /** @var list<string> */
    private array $found = [];

    protected function setUp(): void
    {
        $this->tokenStorage = new TokenStorage();
        $this->requestToken = new UsernamePasswordToken(new InMemoryUser('other', null, ['ROLE_USER']), 'main', ['ROLE_USER']);
        $this->tokenStorage->setToken($this->requestToken);
        $this->layout = new Layout();
        $this->writer = new User('writer', 'writer@example.com', true, ['ROLE_CMS_ADMIN']);
    }

    /**
     * @param iterable<CallerScopedStateInterface> $states
     */
    private function reader(?\Closure $serialize = null, iterable $states = []): WriterResourceReader
    {
        $manager = $this->createStub(ObjectManager::class);
        $manager->method('find')->willReturnCallback(function (string $class, mixed $id): ?object {
            $this->found[] = $class;

            return match ([$class, $id]) {
                [Layout::class, ['id' => 'layout-id']] => $this->layout,
                [User::class, 'writer-id'] => $this->writer,
                default => null,
            };
        });
        $registry = $this->createStub(ManagerRegistry::class);
        $registry->method('getManagerForClass')->willReturn($manager);

        $serializer = $this->createStub(SerializerInterface::class);
        $serializer->method('serialize')->willReturnCallback(function (object $object, string $format, array $context) use ($serialize): string {
            $this->serialized[] = [$object, $format, $context, $this->tokenStorage->getToken()];

            return ($serialize ?? static fn (): string => '{"admin":true}')();
        });

        $contextBuilder = $this->createStub(SerializerContextBuilderInterface::class);
        $contextBuilder->method('createFromRequest')->willReturnCallback(function (Request $request): array {
            $this->contextRequests[] = $request;

            return ['groups' => ['Layout:read'], 'normalization_context_from_request' => true];
        });

        $metadataFactory = $this->createStub(ResourceMetadataCollectionFactoryInterface::class);
        $metadataFactory->method('create')->willReturn(new ResourceMetadataCollection(Layout::class, [new ApiResource(operations: [new Get()])]));

        return new WriterResourceReader($serializer, $contextBuilder, $metadataFactory, $registry, $this->tokenStorage, $states, ['jsonld' => ['application/ld+json'], 'json' => ['application/json']]);
    }

    /**
     * @param array{class: class-string, id: string}|null $writer
     */
    private function message(?array $writer = ['class' => User::class, 'id' => 'writer-id'], array $identifier = ['id' => 'layout-id'], array $options = []): PublishMercureUpdatesMessage
    {
        return new PublishMercureUpdatesMessage(
            type: PublishMercureUpdatesMessage::UPDATE,
            resourceClass: Layout::class,
            identifier: $identifier,
            iri: '/_/layouts/layout-id',
            absoluteIri: 'https://example.com/_/layouts/layout-id',
            topics: 'https://example.com/_/layouts/layout-id',
            options: $options,
            server: ['HTTP_HOST' => 'admin.example.com', 'HTTPS' => 'on'],
            writer: $writer,
            lastWrite: self::LAST_WRITE,
        );
    }

    public function test_the_resource_is_serialized_in_the_first_format_as_its_stored_writer_with_the_writer_echo(): void
    {
        self::assertSame('{"admin":true}', $this->reader()->read($this->message(options: ['normalization_context' => ['groups' => ['custom']]])));

        [$object, $format, $context, $token] = $this->serialized[0];
        self::assertSame($this->layout, $object);
        self::assertSame('jsonld', $format);
        self::assertSame(['groups' => ['custom'], 'normalization_context_from_request' => true, MercureResourcePublisher::NORMALIZATION_CONTEXT_KEY => true, LastWriteResolver::CONTEXT_KEY => self::LAST_WRITE], $context);
        self::assertInstanceOf(UsernamePasswordToken::class, $token);
        self::assertSame($this->writer, $token->getUser());
        self::assertSame(['ROLE_CMS_ADMIN'], $token->getRoleNames());
        self::assertSame(WriterResourceReader::FIREWALL_NAME, $token->getFirewallName());
    }

    public function test_the_context_is_built_for_a_read_of_the_resource_on_the_deployment_of_the_write(): void
    {
        $this->reader()->read($this->message());

        self::assertSame('GET', $this->contextRequests[0]->getMethod());
        self::assertSame('https://admin.example.com/_/layouts/layout-id', $this->contextRequests[0]->getUri());
    }

    public function test_the_token_of_the_caller_is_restored_after_the_read(): void
    {
        $this->reader()->read($this->message());

        self::assertSame($this->requestToken, $this->tokenStorage->getToken());
    }

    public function test_the_token_of_the_caller_is_restored_after_a_failed_read(): void
    {
        try {
            $this->reader(static fn (): never => throw new \LogicException('broken'))->read($this->message());
            self::fail('The exception was swallowed.');
        } catch (\LogicException) {
        }

        self::assertSame($this->requestToken, $this->tokenStorage->getToken());
    }

    public function test_a_write_with_no_signed_in_writer_is_serialized_with_no_token(): void
    {
        $this->reader()->read($this->message(writer: null));

        self::assertNull($this->serialized[0][3]);
    }

    public function test_a_writer_that_no_longer_exists_is_serialized_with_no_token(): void
    {
        $this->reader()->read($this->message(writer: ['class' => User::class, 'id' => 'deleted-id']));

        self::assertNull($this->serialized[0][3]);
    }

    public function test_a_resource_that_no_longer_exists_has_no_writer_view(): void
    {
        self::assertNull($this->reader()->read($this->message(identifier: ['id' => 'deleted-id'])));
        self::assertSame([], $this->serialized);
    }

    public function test_a_resource_written_with_no_identifier_is_never_looked_up(): void
    {
        self::assertNull($this->reader()->read($this->message(identifier: [])));
        self::assertSame([], $this->found);
        self::assertSame([], $this->serialized);
    }

    public function test_a_resource_whose_identifier_doctrine_cleared_on_removal_is_never_looked_up(): void
    {
        self::assertNull($this->reader()->read($this->message(identifier: ['id' => null])));
        self::assertSame([], $this->found);
        self::assertSame([], $this->serialized);
    }

    public function test_a_resource_that_cannot_be_serialized_has_no_writer_view(): void
    {
        self::assertNull($this->reader(static fn (): never => throw new InvalidArgumentException('No IRI'))->read($this->message()));
    }

    public function test_caller_scoped_state_is_isolated_for_the_read_and_restored_in_reverse_order(): void
    {
        $events = [];
        $states = [];
        foreach (['first', 'second'] as $name) {
            $states[] = new class($events, $name) implements CallerScopedStateInterface {
                public function __construct(private array &$events, private string $name)
                {
                }

                public function isolate(): \Closure
                {
                    $this->events[] = 'isolate ' . $this->name;

                    return function (): void {
                        $this->events[] = 'restore ' . $this->name;
                    };
                }
            };
        }

        $this->reader(static function () use (&$events): string {
            $events[] = 'serialize';

            return '{}';
        }, $states)->read($this->message());

        self::assertSame(['isolate first', 'isolate second', 'serialize', 'restore second', 'restore first'], $events);
    }
}
