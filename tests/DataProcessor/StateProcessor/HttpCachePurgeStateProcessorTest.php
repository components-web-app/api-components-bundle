<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Tests\DataProcessor\StateProcessor;

use ApiPlatform\Metadata\Post;
use ApiPlatform\Validator\Exception\ValidationException;
use PHPUnit\Framework\TestCase;
use Silverback\ApiComponentsBundle\ApiResource\HttpCachePurge;
use Silverback\ApiComponentsBundle\DataProcessor\StateProcessor\HttpCachePurgeStateProcessor;
use Silverback\ApiComponentsBundle\Exception\HttpCachePurgeAllFailedException;
use Silverback\ApiComponentsBundle\HttpCache\HttpCachePurgeAll;
use Silverback\ApiComponentsBundle\HttpCache\HttpCachePurger;
use Symfony\Component\Config\FileLocator;
use Symfony\Component\DependencyInjection\Compiler\ResolveClassPass;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Loader\PhpFileLoader;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\HttpKernel\Exception\HttpException;

class HttpCachePurgeStateProcessorTest extends TestCase
{
    private const string PURGER_ID = 'silverback.api_components.http_cache.purger';

    public function test_the_tags_and_the_route_tag_of_each_path_are_purged_once_through_the_purger(): void
    {
        $container = $this->loadContainer();
        $purger = $this->createMock(HttpCachePurger::class);
        $purger->method('canPurgeTags')->willReturn(true);
        $purger->method('getRouteTag')->willReturnCallback(static fn (string $path): string => '/_/routes/' . $path);
        $purger->expects(self::once())->method('purgeTags')->with(['cwa-html', '/_/routes//about']);
        $container->set(self::PURGER_ID, $purger);

        self::assertNull($container->get(HttpCachePurgeStateProcessor::class)->process(self::purge(['/about', '/about'], ['cwa-html']), new Post()));
    }

    public function test_only_tags_can_be_purged_with_no_paths(): void
    {
        $purger = $this->createMock(HttpCachePurger::class);
        $purger->method('canPurgeTags')->willReturn(true);
        $purger->expects(self::never())->method('getRouteTag');
        $purger->expects(self::once())->method('purgeTags')->with(['cwa-html']);

        (new HttpCachePurgeStateProcessor($this->purgeAllNeverCalled(), $purger))->process(self::purge(null, ['cwa-html']), new Post());
    }

    public function test_only_paths_can_be_purged_with_no_tags(): void
    {
        $purger = $this->createMock(HttpCachePurger::class);
        $purger->method('canPurgeTags')->willReturn(true);
        $purger->method('getRouteTag')->willReturn('/_/routes//about');
        $purger->expects(self::once())->method('purgeTags')->with(['/_/routes//about']);

        (new HttpCachePurgeStateProcessor($this->purgeAllNeverCalled(), $purger))->process(self::purge(['/about'], null), new Post());
    }

    public function test_a_path_whose_route_tag_the_purge_header_would_split_is_a_violation_on_that_path_and_nothing_is_purged(): void
    {
        $purger = $this->createMock(HttpCachePurger::class);
        $purger->method('canPurgeTags')->willReturn(true);
        $purger->method('getRouteTag')->willReturnCallback(static fn (string $path): string => '/_/routes/' . $path);
        $purger->expects(self::never())->method('purgeTags');

        try {
            (new HttpCachePurgeStateProcessor($this->purgeAllNeverCalled(), $purger))->process(self::purge(['/about', '/one two', '/a,b'], ['cwa-html']), new Post());
            self::fail('The processor should refuse a route tag the purge header would split');
        } catch (ValidationException $exception) {
            $violations = $exception->getConstraintViolationList();
            self::assertCount(2, $violations);
            self::assertSame('paths[1]', $violations[0]->getPropertyPath());
            self::assertSame('A cache tag cannot contain a space or a comma.', $violations[0]->getMessage());
            self::assertSame('/one two', $violations[0]->getInvalidValue());
            self::assertSame('paths[2]', $violations[1]->getPropertyPath());
        }
    }

    public function test_a_purge_is_refused_with_501_when_no_purger_can_purge_tags(): void
    {
        $purger = $this->createMock(HttpCachePurger::class);
        $purger->method('canPurgeTags')->willReturn(false);
        $purger->expects(self::never())->method('getRouteTag');
        $purger->expects(self::never())->method('purgeTags');

        $this->expectNotPurged(new HttpCachePurgeStateProcessor($this->purgeAllNeverCalled(), $purger));
    }

    public function test_a_purge_is_refused_with_501_when_there_is_no_purger_service(): void
    {
        $this->expectNotPurged(new HttpCachePurgeStateProcessor($this->purgeAllNeverCalled()));
    }

    public function test_all_purges_the_whole_cache_and_no_tags(): void
    {
        $purgeAll = $this->createMock(HttpCachePurgeAll::class);
        $purgeAll->method('canPurgeAll')->willReturn(true);
        $purgeAll->expects(self::once())->method('purgeAll');
        $purger = $this->createMock(HttpCachePurger::class);
        $purger->expects(self::never())->method('purgeTags');

        self::assertNull((new HttpCachePurgeStateProcessor($purgeAll, $purger))->process(self::all(), new Post()));
    }

    public function test_all_is_refused_with_501_when_the_purger_cannot_purge_the_whole_cache(): void
    {
        $purgeAll = $this->createMock(HttpCachePurgeAll::class);
        $purgeAll->method('canPurgeAll')->willReturn(false);
        $purgeAll->expects(self::never())->method('purgeAll');

        try {
            (new HttpCachePurgeStateProcessor($purgeAll))->process(self::all(), new Post());
            self::fail('The processor should refuse to purge all when the purger cannot');
        } catch (HttpException $exception) {
            self::assertSame(501, $exception->getStatusCode());
            self::assertSame('The configured HTTP cache purger cannot purge the whole cache.', $exception->getMessage());
        }
    }

    public function test_a_failure_to_purge_all_reaches_the_caller(): void
    {
        $purgeAll = $this->createStub(HttpCachePurgeAll::class);
        $purgeAll->method('canPurgeAll')->willReturn(true);
        $purgeAll->method('purgeAll')->willThrowException(new HttpCachePurgeAllFailedException('Connection refused'));

        $this->expectException(HttpCachePurgeAllFailedException::class);

        (new HttpCachePurgeStateProcessor($purgeAll))->process(self::all(), new Post());
    }

    public function test_the_processor_is_given_the_purge_all_service_and_the_purger_explicitly(): void
    {
        $arguments = $this->loadContainer()->getDefinition(HttpCachePurgeStateProcessor::class)->getArguments();

        self::assertSame(['$httpCachePurgeAll', '$httpCachePurger'], array_keys($arguments));
        self::assertInstanceOf(Reference::class, $arguments['$httpCachePurgeAll']);
        self::assertSame('silverback.api_components.http_cache.purge_all', (string) $arguments['$httpCachePurgeAll']);
        self::assertSame(self::PURGER_ID, (string) $arguments['$httpCachePurger']);
    }

    public function test_the_processor_keeps_its_class_name_as_its_service_id_and_is_tagged_as_a_state_processor(): void
    {
        $container = $this->loadContainer();

        self::assertTrue($container->getDefinition(HttpCachePurgeStateProcessor::class)->hasTag('api_platform.state_processor'));
        self::assertSame(
            HttpCachePurgeStateProcessor::class,
            (string) $container->getAlias('silverback.api_components.api_platform.state_processor.http_cache_purge')
        );
    }

    private function purgeAllNeverCalled(): HttpCachePurgeAll
    {
        $purgeAll = $this->createMock(HttpCachePurgeAll::class);
        $purgeAll->expects(self::never())->method('purgeAll');

        return $purgeAll;
    }

    private static function all(): HttpCachePurge
    {
        $purge = new HttpCachePurge();
        $purge->all = true;

        return $purge;
    }

    private function expectNotPurged(HttpCachePurgeStateProcessor $processor): void
    {
        try {
            $processor->process(self::purge(['/about'], ['cwa-html']), new Post());
            self::fail('The processor should refuse when nothing can purge tags');
        } catch (HttpException $exception) {
            self::assertSame(501, $exception->getStatusCode());
            self::assertSame('No HTTP cache purger is configured, so nothing can be purged.', $exception->getMessage());
        }
    }

    /**
     * @param list<string>|null $paths
     * @param list<string>|null $tags
     */
    private static function purge(?array $paths, ?array $tags): HttpCachePurge
    {
        $purge = new HttpCachePurge();
        $purge->paths = $paths;
        $purge->tags = $tags;

        return $purge;
    }

    private function loadContainer(): ContainerBuilder
    {
        $container = new ContainerBuilder();
        $loader = new PhpFileLoader($container, new FileLocator(__DIR__ . '/../../../src/Resources/config'));
        $loader->load('services_doctrine_orm_http_cache_purger.php');
        (new ResolveClassPass())->process($container);
        $container->set(self::PURGER_ID, $this->createStub(HttpCachePurger::class));

        return $container;
    }
}
