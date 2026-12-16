<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Tests\Doctrine\Extension\ORM;

use ApiPlatform\Doctrine\Orm\Util\QueryNameGenerator;
use ApiPlatform\Metadata\ResourceAccessCheckerInterface;
use PHPUnit\Framework\TestCase;
use Silverback\ApiComponentsBundle\Doctrine\Extension\ORM\RoutableExtension;
use Silverback\ApiComponentsBundle\Entity\Core\AbstractPage;
use Silverback\ApiComponentsBundle\Entity\Core\Page;
use Silverback\ApiComponentsBundle\Entity\Core\Route;
use Silverback\ApiComponentsBundle\Helper\Route\RouteAncestorGateResolver;
use Silverback\ApiComponentsBundle\Repository\Core\PageRepository;
use Silverback\ApiComponentsBundle\Repository\Core\RouteRepository;
use Silverback\ApiComponentsBundle\Tests\Functional\TestBundle\Entity\PageData;
use Silverback\ApiComponentsBundle\Tests\Helper\Publishable\PublishableDatabaseTrait;

class RoutableExtensionTest extends TestCase
{
    use PublishableDatabaseTrait;
    use RouteDatabaseTrait;

    private const string ADMIN = "is_granted('ROLE_CMS_ADMIN')";
    private const string MEMBER = "is_granted('ROLE_USER')";
    private const string VIP = "is_granted('ROLE_VIP')";
    private const array CONFIG = [['route' => '/members*', 'security' => self::MEMBER], ['route' => '/vip*', 'security' => self::VIP]];

    protected function setUp(): void
    {
        $this->setUpPublishableDatabase(self::connectionParameters());
    }

    public function test_only_routed_live_pages_outside_the_rules_a_caller_does_not_satisfy_are_listed(): void
    {
        $this->site();

        self::assertSame(['/open'], $this->listed(Page::class, []));
        self::assertSame(['/members', '/open'], $this->listed(Page::class, [self::MEMBER]));
        self::assertSame(['/members', '/open', '/vip'], $this->listed(Page::class, [self::MEMBER, self::VIP]));
        self::assertSame(['/open-data'], $this->listed(PageData::class, []));
        self::assertSame(['/members-data', '/open-data'], $this->listed(PageData::class, [self::MEMBER]));
    }

    public function test_every_live_page_is_listed_without_route_security(): void
    {
        $this->site();

        self::assertSame(['/members', '/open', '/vip'], $this->listed(Page::class, [], config: null));
    }

    public function test_everything_is_listed_for_the_routable_security_without_one_and_for_another_class(): void
    {
        $this->site();
        $all = [null, '/draft', '/gated', '/members', '/open', '/vip'];

        self::assertSame($all, $this->listed(Page::class, [self::ADMIN]));
        self::assertSame($all, $this->listed(Page::class, [], securityStr: null));
        $queryBuilder = $this->entityManager->createQueryBuilder()->select('o')->from(Route::class, 'o');
        $this->extension([], self::CONFIG, self::ADMIN)->applyToCollection($queryBuilder, new QueryNameGenerator(), Route::class);
        self::assertCount(7, $queryBuilder->getQuery()->getResult());
    }

    public function test_a_restricted_page_is_listed_when_a_readable_route_below_it_reaches_it(): void
    {
        $restricted = $this->page('/members/open-below');
        $this->page('/below', $this->page(null, $restricted));
        $throughData = $this->page('/members/open-below-data');
        $data = $this->pageData('/members/data', $throughData);
        $this->page('/below-data', $data);
        $closed = $this->page('/members/closed-below');
        $this->page('/members/below', $closed);
        $gated = $this->page('/members/gated-below');
        $this->page('/gated-below', $this->page('/draft', $gated, live: false));
        $scheduled = $this->page('/members/scheduled-below');
        $this->page('/scheduled', $scheduled, live: false);
        $this->entityManager->flush();

        self::assertSame(['/below', '/below-data', '/members/open-below', '/members/open-below-data'], $this->listed(Page::class, []));
        self::assertSame([], $this->listed(PageData::class, []));
    }

    public function test_a_restricted_template_is_listed_when_readable_page_data_uses_it(): void
    {
        $this->pageData('/data', template: $this->page('/members/template'));
        $this->pageData('/members/data', template: $this->page('/members/closed-template'));
        $this->entityManager->flush();

        self::assertSame(['/members/template'], $this->listed(Page::class, []));
        self::assertSame(['/data'], $this->listed(PageData::class, []));
    }

    public function test_a_restricted_template_of_routeless_page_data_is_listed_when_its_item_is_readable(): void
    {
        $readable = $this->page('/members/readable');
        $this->pageData(null, template: $readable);
        $this->pageData(null, template: $this->page('/members/unreadable'));
        $ofRoutedPageData = $this->page('/members/of-routed-page-data');
        $this->pageData('/members/data', template: $ofRoutedPageData);
        $this->page('/open');
        $this->entityManager->flush();

        self::assertSame(['/members/readable', '/open'], $this->listed(Page::class, [], readablePages: [$readable, $ofRoutedPageData]));
        self::assertSame(['/open'], $this->listed(Page::class, []));
    }

    public function test_ended_routes_and_the_routes_below_them_are_left_out_and_reach_no_restricted_page(): void
    {
        $ended = $this->page('/ended');
        $this->page('/below-ended', $this->page(null, $ended));
        $restricted = $this->page('/members/reached-only-by-an-ended-route');
        $endedBelow = $this->page('/ended-below', $restricted);
        $endedData = $this->pageData('/ended-data');
        $endingLater = $this->page('/ending-later');
        $this->page('/open');
        foreach ([$ended, $endedBelow, $endedData] as $page) {
            $page->getRoute()?->setLiveUntil(new \DateTimeImmutable('-1 hour'));
        }
        $endingLater->getRoute()?->setLiveUntil(new \DateTimeImmutable('+1 hour'));
        $this->entityManager->flush();

        self::assertSame(['/ending-later', '/open'], $this->listed(Page::class, []));
        self::assertSame([], $this->listed(PageData::class, []));
        self::assertSame([null, null, '/below-ended', '/ended', '/ended-below', '/ending-later', '/members/reached-only-by-an-ended-route', '/open'], $this->listed(Page::class, [self::ADMIN]));
    }

    public function test_pages_that_are_each_others_parent_do_not_stop_the_list(): void
    {
        $one = $this->page('/one');
        $two = $this->page('/members/two', $one);
        $this->entityManager->flush();
        $one->setParentPage($two);
        $this->entityManager->flush();

        self::assertSame(['/members/two', '/one'], $this->listed(Page::class, []));
    }

    private function site(): void
    {
        $this->page('/open');
        $this->page('/members');
        $this->page('/vip');
        $this->page('/gated', $this->page('/draft', live: false));
        $template = $this->page(null);
        $this->pageData('/open-data', template: $template);
        $this->pageData('/members-data', template: $template);
        $this->entityManager->flush();
    }

    private function page(?string $path, ?AbstractPage $parent = null, bool $live = true): Page
    {
        $page = new Page();
        $page->reference = 'page-' . bin2hex(random_bytes(8));
        $page->isTemplate = false;

        return $this->persistPage($page, $path, $parent, $live);
    }

    private function pageData(?string $path, ?AbstractPage $parent = null, ?Page $template = null): PageData
    {
        $pageData = new PageData();
        $pageData->page = $template ?? $this->page(null);

        return $this->persistPage($pageData, $path, $parent, true);
    }

    /**
     * @template T of AbstractPage
     *
     * @param T $page
     *
     * @return T
     */
    private function persistPage(AbstractPage $page, ?string $path, ?AbstractPage $parent, bool $live): AbstractPage
    {
        $page->setCreatedAt(new \DateTimeImmutable())->setModifiedAt(new \DateTime());
        $parent instanceof Page ? $page->setParentPage($parent) : $page->setParentPageData($parent);
        if (null !== $path) {
            $route = (new Route())->setPath($path)->setName($path)->setLiveAt($live ? new \DateTimeImmutable('-1 day') : null);
            $route->setCreatedAt(new \DateTimeImmutable())->setModifiedAt(new \DateTime());
            $this->entityManager->persist($route);
            $page->setRoute($route);
        }
        $this->entityManager->persist($page);

        return $page;
    }

    /**
     * @param class-string<AbstractPage> $class
     * @param list<string>               $grantedExpressions
     * @param list<Page>                 $readablePages
     *
     * @return list<?string>
     */
    private function listed(string $class, array $grantedExpressions, ?array $config = self::CONFIG, ?string $securityStr = self::ADMIN, array $readablePages = []): array
    {
        $queryBuilder = $this->entityManager->createQueryBuilder()->select('o')->from($class, 'o');
        $this->extension($grantedExpressions, $config, $securityStr, $readablePages)->applyToCollection($queryBuilder, new QueryNameGenerator(), $class);
        $paths = array_map(static fn (AbstractPage $page): ?string => $page->getRoute()?->getPath(), $queryBuilder->getQuery()->getResult());
        sort($paths);

        return $paths;
    }

    /**
     * @param list<string> $grantedExpressions
     * @param list<Page>   $readablePages
     */
    private function extension(array $grantedExpressions, ?array $config, ?string $securityStr, array $readablePages = []): RoutableExtension
    {
        $accessChecker = $this->createStub(ResourceAccessCheckerInterface::class);
        $accessChecker->method('isGranted')->willReturnCallback(static fn (string $class, string $expression, array $variables = []): bool => "is_granted('read_routable', object)" === $expression ? \in_array($variables['object'], $readablePages, true) : \in_array($expression, $grantedExpressions, true));

        return new RoutableExtension($securityStr, $accessChecker, new RouteAncestorGateResolver(new RouteRepository($this->registry)), new RouteRepository($this->registry), new PageRepository($this->registry), $config);
    }
}
