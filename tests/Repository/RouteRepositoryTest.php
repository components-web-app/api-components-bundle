<?php

/*
 * This file is part of the CWA API Bundle
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Cwa\ApiBundle\Tests\Repository;

use Cwa\ApiBundle\Entity\Core\Page;
use Cwa\ApiBundle\Entity\Core\Route;
use Cwa\ApiBundle\Helper\Route\RouteStatus;
use Cwa\ApiBundle\Repository\Core\RouteRepository;
use Cwa\ApiBundle\Tests\Doctrine\Extension\ORM\RouteDatabaseTrait;
use Cwa\ApiBundle\Tests\Helper\Publishable\PublishableDatabaseTrait;
use PHPUnit\Framework\TestCase;

final class RouteRepositoryTest extends TestCase
{
    use PublishableDatabaseTrait;
    use RouteDatabaseTrait;

    private const string NOW = '2026-06-01T12:00:00+00:00';

    protected function setUp(): void
    {
        $this->setUpPublishableDatabase(self::connectionParameters());
    }

    public function test_nothing_is_scheduled_when_no_route_has_a_date_after_the_moment(): void
    {
        $this->persistRoute('/live', '2026-01-01T00:00:00+00:00', null);
        $this->persistRoute('/ended', '2026-01-01T00:00:00+00:00', '2026-02-01T00:00:00+00:00');
        $this->persistRoute('/draft', null, null);

        self::assertNull($this->repository()->findNextScheduledChange(new \DateTimeImmutable(self::NOW)));
    }

    public function test_the_next_go_live_is_found(): void
    {
        $this->persistRoute('/sooner', '2026-07-01T00:00:00+00:00', null);
        $this->persistRoute('/later', '2026-08-01T00:00:00+00:00', null);

        self::assertEquals(new \DateTimeImmutable('2026-07-01T00:00:00+00:00'), $this->repository()->findNextScheduledChange(new \DateTimeImmutable(self::NOW)));
    }

    public function test_the_next_end_is_found_when_it_comes_before_every_go_live(): void
    {
        $this->persistRoute('/scheduled', '2026-08-01T00:00:00+00:00', '2026-09-01T00:00:00+00:00');
        $this->persistRoute('/ending', '2026-01-01T00:00:00+00:00', '2026-07-01T00:00:00+00:00');
        $this->persistRoute('/ending-later', null, '2026-07-15T00:00:00+00:00');

        self::assertEquals(new \DateTimeImmutable('2026-07-01T00:00:00+00:00'), $this->repository()->findNextScheduledChange(new \DateTimeImmutable(self::NOW)));
    }

    public function test_a_route_going_live_and_ending_later_counts_both_dates(): void
    {
        $this->persistRoute('/both', '2026-09-01T00:00:00+00:00', '2026-10-01T00:00:00+00:00');
        $this->persistRoute('/go-live', '2026-09-15T00:00:00+00:00', null);
        $this->persistRoute('/end', '2026-01-01T00:00:00+00:00', '2026-09-10T00:00:00+00:00');

        self::assertEquals(new \DateTimeImmutable('2026-09-01T00:00:00+00:00'), $this->repository()->findNextScheduledChange(new \DateTimeImmutable(self::NOW)));
    }

    public function test_a_date_at_the_moment_itself_is_not_next(): void
    {
        $this->persistRoute('/now', self::NOW, self::NOW);
        $this->persistRoute('/next', '2026-01-01T00:00:00+00:00', '2026-06-02T00:00:00+00:00');

        self::assertEquals(new \DateTimeImmutable('2026-06-02T00:00:00+00:00'), $this->repository()->findNextScheduledChange(new \DateTimeImmutable(self::NOW)));
    }

    public function test_a_route_with_no_ancestor_has_the_status_of_its_own_dates_unless_it_is_live(): void
    {
        $this->persistRoute('/live', self::NOW, null);
        $this->persistRoute('/live-until-later', '2026-01-01T00:00:00+00:00', '2026-06-01T12:00:01+00:00');
        $routes = [
            'not_live' => $this->persistRoute('/draft', null, null),
            'scheduled' => $this->persistRoute('/scheduled', '2026-06-01T12:00:01+00:00', '2026-07-01T00:00:00+00:00'),
            'ended' => $this->persistRoute('/ended', '2026-01-01T00:00:00+00:00', self::NOW),
        ];

        self::assertEquals(self::statusesById($routes), $this->repository()->findStatusesOfRoutesNotLive(new \DateTimeImmutable(self::NOW)));
    }

    public function test_the_worst_status_of_a_route_and_its_routed_ancestors_is_the_one_it_has(): void
    {
        $ended = $this->persistPage('/ended', '2026-01-01T00:00:00+00:00', '2026-02-01T00:00:00+00:00');
        $unrouted = $this->persistPage(null, null, null, $ended);
        $scheduledBelowEnded = $this->persistPage('/a', '2026-08-01T00:00:00+00:00', null, $unrouted);
        $draft = $this->persistPage('/draft', null, null);
        $endedBelowDraft = $this->persistPage('/b', '2026-01-01T00:00:00+00:00', '2026-02-01T00:00:00+00:00', $draft);
        $live = $this->persistPage('/live', '2026-01-01T00:00:00+00:00', null);
        $this->persistPage('/c', '2026-01-01T00:00:00+00:00', null, $live);
        $scheduled = $this->persistPage('/scheduled', '2026-08-01T00:00:00+00:00', null, $live);
        $liveBelowScheduled = $this->persistPage('/d', '2026-01-01T00:00:00+00:00', null, $scheduled);

        $statuses = $this->repository()->findStatusesOfRoutesNotLive(new \DateTimeImmutable(self::NOW));

        $expected = [];
        foreach ([[$ended, RouteStatus::Ended], [$scheduledBelowEnded, RouteStatus::Ended], [$draft, RouteStatus::NotLive], [$endedBelowDraft, RouteStatus::NotLive], [$scheduled, RouteStatus::Scheduled], [$liveBelowScheduled, RouteStatus::Scheduled]] as [$page, $status]) {
            $expected[(string) $page->getRoute()->getId()] = $status;
        }
        self::assertEquals($expected, $statuses);
    }

    /**
     * @param array<string, Route> $routes
     *
     * @return array<string, RouteStatus>
     */
    private static function statusesById(array $routes): array
    {
        $statuses = [];
        foreach ($routes as $status => $route) {
            $statuses[(string) $route->getId()] = RouteStatus::from($status);
        }

        return $statuses;
    }

    private function persistPage(?string $path, ?string $liveAt, ?string $liveUntil, ?Page $parent = null): Page
    {
        $page = new Page();
        $page->isTemplate = false;
        $page->setParentPage($parent);
        $page->setCreatedAt(new \DateTimeImmutable())->setModifiedAt(new \DateTime());
        $this->entityManager->persist($page);
        if (null !== $path) {
            $this->persistRoute($path, $liveAt, $liveUntil)->setPage($page);
        }

        return $page;
    }

    private function repository(): RouteRepository
    {
        $this->entityManager->flush();

        return new RouteRepository($this->registry);
    }

    private function persistRoute(string $path, ?string $liveAt, ?string $liveUntil): Route
    {
        $route = (new Route())->setPath($path)->setName($path)
            ->setLiveAt(null === $liveAt ? null : new \DateTimeImmutable($liveAt))
            ->setLiveUntil(null === $liveUntil ? null : new \DateTimeImmutable($liveUntil));
        $route->setCreatedAt(new \DateTimeImmutable())->setModifiedAt(new \DateTime());
        $this->entityManager->persist($route);

        return $route;
    }
}
