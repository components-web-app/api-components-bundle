<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Tests\MessageHandler;

use ApiPlatform\Metadata\Resource\Factory\ResourceMetadataCollectionFactoryInterface;
use ApiPlatform\State\SerializerContextBuilderInterface;
use Doctrine\Persistence\ManagerRegistry;
use PHPUnit\Framework\TestCase;
use Silverback\ApiComponentsBundle\Entity\Core\Layout;
use Silverback\ApiComponentsBundle\Helper\SubRequest\SubRequestKernel;
use Silverback\ApiComponentsBundle\Mercure\AnonymousResourceReader;
use Silverback\ApiComponentsBundle\Mercure\WriterResourceReader;
use Silverback\ApiComponentsBundle\Message\PublishMercureUpdatesMessage;
use Silverback\ApiComponentsBundle\MessageHandler\PublishMercureUpdatesHandler;
use Symfony\Component\Config\FileLocator;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Loader\PhpFileLoader;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\Mercure\Exception\RuntimeException as MercureRuntimeException;
use Symfony\Component\Mercure\HubRegistry;
use Symfony\Component\Mercure\Jwt\StaticTokenProvider;
use Symfony\Component\Mercure\MockHub;
use Symfony\Component\Mercure\Update;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorage;
use Symfony\Component\Serializer\SerializerInterface;

class PublishMercureUpdatesHandlerTest extends TestCase
{
    /** @var list<string> */
    private array $published = [];

    private function hub(string $name, ?string $failingTopic = null): MockHub
    {
        return new MockHub('https://internal.example.com/.well-known/mercure', new StaticTokenProvider('publisher-jwt'), function (Update $update) use ($name, $failingTopic): string {
            if ($update->getTopics()[0] === $failingTopic) {
                throw new MercureRuntimeException('Failed to send an update.');
            }
            $this->published[] = $name . ' ' . ($update->isPrivate() ? 'private ' : 'public ') . $update->getTopics()[0];

            return 'urn:uuid:published';
        });
    }

    private function handler(HubRegistry $hubs): PublishMercureUpdatesHandler
    {
        $formats = ['jsonld' => ['application/ld+json']];
        $tokenStorage = new TokenStorage();

        return new PublishMercureUpdatesHandler(
            $hubs,
            new AnonymousResourceReader(new SubRequestKernel($this->createStub(HttpKernelInterface::class)), $tokenStorage, []),
            new WriterResourceReader($this->createStub(SerializerInterface::class), $this->createStub(SerializerContextBuilderInterface::class), $this->createStub(ResourceMetadataCollectionFactoryInterface::class), $this->createStub(ManagerRegistry::class), $tokenStorage, [], $formats),
            $formats,
        );
    }

    private function deleteMessage(?string $hub = null): PublishMercureUpdatesMessage
    {
        return new PublishMercureUpdatesMessage(
            type: PublishMercureUpdatesMessage::DELETE,
            resourceClass: Layout::class,
            identifier: [],
            iri: '/_/pages/1',
            absoluteIri: 'https://example.com/_/pages/1',
            topics: 'https://example.com/_/pages/1',
            hub: $hub,
            lastWrite: ['clientId' => '0b9f7a3e-2c4d-4e5f-8a6b-7c8d9e0f1a2b', 'userId' => '/users/1', 'at' => '2026-10-21T10:00:00.250+00:00'],
        );
    }

    public function test_the_updates_are_published_in_order(): void
    {
        $default = $this->hub('default');

        ($this->handler(new HubRegistry($default, ['default' => $default])))($this->deleteMessage());

        self::assertSame(['default public https://example.com/_/pages/1', 'default private https://example.com/_/pages/1?draft=1'], $this->published);
    }

    public function test_the_updates_go_to_the_named_hub(): void
    {
        $default = $this->hub('default');

        ($this->handler(new HubRegistry($default, ['default' => $default, 'other' => $this->hub('other')])))($this->deleteMessage('other'));

        self::assertSame(['other public https://example.com/_/pages/1', 'other private https://example.com/_/pages/1?draft=1'], $this->published);
    }

    public function test_a_hub_failure_in_a_worker_is_thrown_so_the_message_can_be_retried(): void
    {
        $default = $this->hub('default', 'https://example.com/_/pages/1');

        $this->expectException(MercureRuntimeException::class);

        ($this->handler(new HubRegistry($default, ['default' => $default])))($this->deleteMessage());
    }

    public function test_a_hub_failure_published_in_process_does_not_stop_the_next_update(): void
    {
        $default = $this->hub('default', 'https://example.com/_/pages/1');

        $this->handler(new HubRegistry($default, ['default' => $default]))->publish($this->deleteMessage());

        self::assertSame(['default private https://example.com/_/pages/1?draft=1'], $this->published);
    }

    public function test_the_handler_is_registered_for_the_message(): void
    {
        $container = new ContainerBuilder();
        (new PhpFileLoader($container, new FileLocator(__DIR__ . '/../../src/Resources/config')))->load('services_doctrine_orm_mercure_publisher.php');

        $definition = $container->getDefinition('silverback.api_components.message_handler.publish_mercure_updates');

        self::assertSame(PublishMercureUpdatesHandler::class, $definition->getClass());
        self::assertSame([['handles' => PublishMercureUpdatesMessage::class]], $definition->getTag('messenger.message_handler'));
        self::assertSame(HubRegistry::class, (string) $definition->getArgument('$hubRegistry'));
        self::assertSame('silverback.api_components.mercure.anonymous_resource_reader', (string) $definition->getArgument('$anonymousResourceReader'));
        self::assertSame('silverback.api_components.mercure.writer_resource_reader', (string) $definition->getArgument('$writerResourceReader'));
    }
}
