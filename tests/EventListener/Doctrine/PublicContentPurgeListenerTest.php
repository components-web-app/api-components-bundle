<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Tests\EventListener\Doctrine;

use ApiPlatform\Metadata\IriConverterInterface;
use ApiPlatform\Metadata\ResourceAccessCheckerInterface;
use ApiPlatform\Metadata\ResourceClassResolverInterface;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Event\OnFlushEventArgs;
use Doctrine\ORM\Event\PostFlushEventArgs;
use Doctrine\ORM\Events;
use Doctrine\ORM\UnitOfWork;
use Doctrine\Persistence\ManagerRegistry;
use PHPUnit\Framework\TestCase;
use Silverback\ApiComponentsBundle\AttributeReader\PublishableAttributeReader;
use Silverback\ApiComponentsBundle\EventListener\Console\FixtureLoadListener;
use Silverback\ApiComponentsBundle\EventListener\Doctrine\PublicContentPurgeListener;
use Silverback\ApiComponentsBundle\Helper\ComponentUsage\ComponentRelations;
use Silverback\ApiComponentsBundle\HttpCache\HttpCachePurger;
use Silverback\ApiComponentsBundle\HttpCache\PublicContentPurger;
use Silverback\ApiComponentsBundle\HttpCache\PublicContentReader;
use Symfony\Component\Config\FileLocator;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Event\ConsoleCommandEvent;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\NullOutput;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Loader\PhpFileLoader;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorage;

class PublicContentPurgeListenerTest extends TestCase
{
    public function test_each_flush_is_collected_before_it_and_purged_after_it(): void
    {
        $httpCachePurger = $this->createMock(HttpCachePurger::class);
        $httpCachePurger->expects(self::exactly(2))->method('canPurgeTags')->willReturn(true);
        $httpCachePurger->expects(self::exactly(2))->method('addTags')->with([]);
        $listener = new PublicContentPurgeListener($this->publicContentPurger($httpCachePurger), new FixtureLoadListener());

        $listener->onFlush(new OnFlushEventArgs($this->entityManager()));
        $listener->postFlush(new PostFlushEventArgs($this->entityManager()));
        $listener->onFlush(new OnFlushEventArgs($this->entityManager()));
        $listener->postFlush(new PostFlushEventArgs($this->entityManager()));
    }

    public function test_a_fixture_load_reads_and_purges_nothing(): void
    {
        $httpCachePurger = $this->createMock(HttpCachePurger::class);
        $httpCachePurger->expects(self::never())->method('canPurgeTags');
        $httpCachePurger->expects(self::never())->method('addTags');
        $fixtureLoad = new FixtureLoadListener();
        $fixtureLoad->onConsoleCommand(new ConsoleCommandEvent(new Command(FixtureLoadListener::COMMAND_NAME), new ArrayInput([]), new NullOutput()));
        $listener = new PublicContentPurgeListener($this->publicContentPurger($httpCachePurger), $fixtureLoad);

        $listener->onFlush(new OnFlushEventArgs($this->entityManager()));
        $listener->postFlush(new PostFlushEventArgs($this->entityManager()));
    }

    public function test_it_adds_its_tags_after_the_flush_before_the_propagators_send_them(): void
    {
        $container = new ContainerBuilder();
        (new PhpFileLoader($container, new FileLocator(__DIR__ . '/../../../src/Resources/config')))->load('services_doctrine_orm_http_cache_purger.php');

        $definition = $container->getDefinition('silverback.api_components.event_listener.doctrine.public_content_purge');
        self::assertSame(PublicContentPurgeListener::class, $definition->getClass());
        self::assertSame(['silverback.api_components.http_cache.public_content_purger', 'silverback.api_components.event_listener.console.fixture_load'], array_map('strval', $definition->getArguments()));
        self::assertSame([['event' => Events::onFlush], ['event' => Events::postFlush, 'priority' => 10]], $definition->getTag('doctrine.event_listener'));
        self::assertSame(10, PublicContentPurgeListener::POST_FLUSH_PRIORITY);
    }

    private function publicContentPurger(HttpCachePurger $httpCachePurger): PublicContentPurger
    {
        $registry = $this->createStub(ManagerRegistry::class);

        return new PublicContentPurger(
            $httpCachePurger,
            new PublicContentReader($this->createStub(ResourceAccessCheckerInterface::class), new TokenStorage()),
            $this->createStub(IriConverterInterface::class),
            $this->createStub(ResourceClassResolverInterface::class),
            new ComponentRelations($registry, new PublishableAttributeReader($registry)),
        );
    }

    private function entityManager(): EntityManagerInterface
    {
        $unitOfWork = $this->createStub(UnitOfWork::class);
        $unitOfWork->method('getScheduledEntityInsertions')->willReturn([]);
        $unitOfWork->method('getScheduledEntityUpdates')->willReturn([]);
        $unitOfWork->method('getScheduledEntityDeletions')->willReturn([]);
        $unitOfWork->method('getScheduledCollectionUpdates')->willReturn([]);
        $unitOfWork->method('getScheduledCollectionDeletions')->willReturn([]);
        $entityManager = $this->createStub(EntityManagerInterface::class);
        $entityManager->method('getUnitOfWork')->willReturn($unitOfWork);

        return $entityManager;
    }
}
