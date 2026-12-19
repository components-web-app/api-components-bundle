<?php

/*
 * This file is part of the CWA API Bundle
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Cwa\ApiBundle\Tests\ApiPlatform\Parameter;

use ApiPlatform\Doctrine\Orm\Util\QueryNameGenerator;
use ApiPlatform\Metadata\QueryParameter;
use Cwa\ApiBundle\ApiPlatform\Parameter\RouteStatusFilter;
use Cwa\ApiBundle\Entity\Core\AbstractPage;
use Cwa\ApiBundle\Entity\Core\Page;
use Cwa\ApiBundle\Entity\Core\Route;
use Cwa\ApiBundle\Tests\Doctrine\Extension\ORM\RouteDatabaseTrait;
use Cwa\ApiBundle\Tests\Functional\TestBundle\Entity\PageData;
use Cwa\ApiBundle\Tests\Helper\Publishable\PublishableDatabaseTrait;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class RouteStatusFilterTest extends TestCase
{
    use PublishableDatabaseTrait;
    use RouteDatabaseTrait;

    protected function setUp(): void
    {
        $this->setUpPublishableDatabase(self::connectionParameters());
    }

    /**
     * @param list<string> $expected
     */
    #[DataProvider('statuses')]
    public function test_pages_that_are_not_templates_are_filtered_by_status(string $status, array $expected): void
    {
        $this->persistEveryStatus(fn (string $title): Page => $this->newPage($title, false));
        $this->persistRouteOf($this->newPage('template', true), '/template', '-1 day', null);
        $this->newPage('unrouted template', true);
        $this->newPage('public template', true)->isReachableWithoutRoute = true;

        self::assertSame($expected, $this->filteredTitles(Page::class, $status));
    }

    /**
     * @param list<string> $expected
     */
    #[DataProvider('statuses')]
    public function test_page_data_is_filtered_by_status(string $status, array $expected): void
    {
        $template = $this->newPage('template', true);
        $this->persistEveryStatus(function (string $title) use ($template): PageData {
            $pageData = new PageData();
            $pageData->page = $template;

            return $this->persistTitled($pageData, $title);
        });

        self::assertSame($expected, $this->filteredTitles(PageData::class, $status));
    }

    /**
     * @return iterable<string, array{string, list<string>}>
     */
    public static function statuses(): iterable
    {
        yield 'live' => ['live', ['live']];
        yield 'scheduled' => ['scheduled', ['scheduled']];
        yield 'not live' => ['not_live', ['not live']];
        yield 'ended' => ['ended', ['ended']];
        yield 'no route' => ['no_route', ['unrouted']];
        yield 'public without a route' => ['public_without_route', ['public']];
    }

    public function test_every_routed_page_is_live_when_no_route_is_held_back(): void
    {
        $this->persistRouteOf($this->newPage('live', false), '/live', '-1 day', null);
        $this->newPage('unrouted', false);

        self::assertSame(['live'], $this->filteredTitles(Page::class, 'live'));
        self::assertSame([], $this->filteredTitles(Page::class, 'ended'));
    }

    public function test_only_a_known_status_is_accepted(): void
    {
        self::assertSame(
            ['type' => 'string', 'enum' => ['live', 'scheduled', 'not_live', 'ended', 'no_route', 'public_without_route']],
            (new RouteStatusFilter())->getSchema(new QueryParameter()),
        );
    }

    /**
     * @param callable(string): AbstractPage $new
     */
    private function persistEveryStatus(callable $new): void
    {
        foreach (['live' => ['-1 day', null], 'scheduled' => ['+1 day', null], 'not live' => [null, null], 'ended' => ['-2 days', '-1 day']] as $title => [$liveAt, $liveUntil]) {
            $this->persistRouteOf($new($title), '/' . $title, $liveAt, $liveUntil);
        }
        $new('unrouted');
        $new('public')->isReachableWithoutRoute = true;
    }

    /**
     * @param class-string<AbstractPage> $class
     *
     * @return list<string>
     */
    private function filteredTitles(string $class, string $status): array
    {
        $this->entityManager->flush();
        $parameter = new QueryParameter(key: 'routeStatus');
        $parameter->setValue($status);
        $queryBuilder = $this->entityManager->createQueryBuilder()->select('o')->from($class, 'o')->orderBy('o.title');

        (new RouteStatusFilter())->apply($queryBuilder, new QueryNameGenerator(), $class, null, ['parameter' => $parameter]);

        return array_map(static fn (AbstractPage $page): ?string => $page->getTitle(), $queryBuilder->getQuery()->getResult());
    }

    private function newPage(string $title, bool $isTemplate): Page
    {
        $page = new Page();
        $page->reference = $title;
        $page->isTemplate = $isTemplate;

        return $this->persistTitled($page, $title);
    }

    /**
     * @template T of AbstractPage
     *
     * @param T $page
     *
     * @return T
     */
    private function persistTitled(AbstractPage $page, string $title): AbstractPage
    {
        $page->setTitle($title);
        $page->setCreatedAt(new \DateTimeImmutable())->setModifiedAt(new \DateTime());
        $this->entityManager->persist($page);

        return $page;
    }

    private function persistRouteOf(AbstractPage $page, string $path, ?string $liveAt, ?string $liveUntil): void
    {
        $route = (new Route())->setPath($path)->setName($path)
            ->setLiveAt(null === $liveAt ? null : new \DateTimeImmutable($liveAt))
            ->setLiveUntil(null === $liveUntil ? null : new \DateTimeImmutable($liveUntil));
        $page instanceof Page ? $route->setPage($page) : $route->setPageData($page);
        $route->setCreatedAt(new \DateTimeImmutable())->setModifiedAt(new \DateTime());
        $this->entityManager->persist($route);
    }
}
