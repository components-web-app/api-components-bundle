<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Tests\Repository;

use PHPUnit\Framework\TestCase;
use Silverback\ApiComponentsBundle\Entity\Core\Route;
use Silverback\ApiComponentsBundle\Repository\Core\RouteRepository;
use Silverback\ApiComponentsBundle\Tests\Doctrine\Extension\ORM\RouteDatabaseTrait;
use Silverback\ApiComponentsBundle\Tests\Helper\Publishable\PublishableDatabaseTrait;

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

    private function repository(): RouteRepository
    {
        $this->entityManager->flush();

        return new RouteRepository($this->registry);
    }

    private function persistRoute(string $path, ?string $liveAt, ?string $liveUntil): void
    {
        $route = (new Route())->setPath($path)->setName($path)
            ->setLiveAt(null === $liveAt ? null : new \DateTimeImmutable($liveAt))
            ->setLiveUntil(null === $liveUntil ? null : new \DateTimeImmutable($liveUntil));
        $route->setCreatedAt(new \DateTimeImmutable())->setModifiedAt(new \DateTime());
        $this->entityManager->persist($route);
    }
}
