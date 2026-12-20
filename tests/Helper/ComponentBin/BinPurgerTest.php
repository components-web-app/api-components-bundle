<?php

/*
 * This file is part of the CWA API Bundle
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Cwa\ApiBundle\Tests\Helper\ComponentBin;

use Cwa\ApiBundle\Command\PurgeBinCommand;
use Cwa\ApiBundle\DataProvider\PageDataProvider;
use Cwa\ApiBundle\Entity\Core\AbstractComponent;
use Cwa\ApiBundle\Entity\Core\ComponentPosition;
use Cwa\ApiBundle\Helper\ComponentBin\BinPurger;
use Cwa\ApiBundle\Helper\ComponentBin\BinRetention;
use Cwa\ApiBundle\Helper\OrphanedResourceHelper;
use Cwa\ApiBundle\Metadata\ComponentUsageMetadata;
use Cwa\ApiBundle\Metadata\Factory\ComponentUsageMetadataFactory;
use Cwa\ApiBundle\Metadata\Factory\PageDataMetadataFactoryInterface;
use Cwa\ApiBundle\Repository\Core\ComponentPositionRepository;
use Cwa\ApiBundle\Tests\Functional\TestBundle\Entity\DummyComponent;
use Cwa\ApiBundle\Tests\Helper\HealthCheck\Content\ContentHealthDatabaseTestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Console\Tester\CommandTester;

final class BinPurgerTest extends ContentHealthDatabaseTestCase
{
    public function test_what_was_binned_before_the_limit_goes_with_what_only_it_uses(): void
    {
        $group = $this->pageGroup();
        [$container, $inside, $shared] = [new DummyComponent(), new DummyComponent(), new DummyComponent()];
        $this->binned($this->position($group, $container), '2026-12-01 11:59:59');
        $container->addComponentGroup($inner = $this->group('inner'));
        $this->position($inner, $inside);
        $this->binned($this->position($group, $shared), '2026-01-01 00:00:00');
        $kept = [$this->position($group, $shared), $this->binned($this->position($group, new DummyComponent()), '2026-12-01 12:00:00')];
        $this->entityManager->flush();
        $this->entityManager->clear();
        $tester = new CommandTester($command = new PurgeBinCommand($this->purger(10)));

        self::assertSame(0, $tester->execute([]));

        self::assertSame("Deleted 2 items from the bin.\n", $tester->getDisplay(true));
        self::assertSame('cwa:api:purge-bin', $command->getName());
        $left = array_map(static fn (ComponentPosition $position): string => (string) $position->getId(), $this->entityManager->getRepository(ComponentPosition::class)->findAll());
        self::assertEqualsCanonicalizing(array_map(static fn (ComponentPosition $position): string => (string) $position->getId(), $kept), $left);
        self::assertNull($this->entityManager->find(DummyComponent::class, $container->getId()));
        self::assertNull($this->entityManager->find(DummyComponent::class, $inside->getId()));
        self::assertNotNull($this->entityManager->find(DummyComponent::class, $shared->getId()));
    }

    public function test_an_age_out_of_bounds_from_the_environment_fails_before_anything_is_deleted(): void
    {
        $this->binned($this->position($this->pageGroup(), new DummyComponent()), '2020-01-01 00:00:00');
        $this->entityManager->flush();

        try {
            $this->purger('0')->purge();
            self::fail('The purge ran with no days.');
        } catch (\InvalidArgumentException) {
            self::assertCount(1, $this->entityManager->getRepository(ComponentPosition::class)->findAll());
        }
    }

    private function binned(ComponentPosition $position, string $at): ComponentPosition
    {
        $this->entityManager->flush();
        $position->bin(new \DateTimeImmutable($at, new \DateTimeZone('UTC')));

        return $position;
    }

    private function purger(int|string $days): BinPurger
    {
        $repository = $this->entityManager->getRepository(ComponentPosition::class);
        self::assertInstanceOf(ComponentPositionRepository::class, $repository);
        $usages = $this->createStub(ComponentUsageMetadataFactory::class);
        $usages->method('create')->willReturnCallback(static fn (AbstractComponent $component): ComponentUsageMetadata => new ComponentUsageMetadata(\count($repository->findBy(['component' => $component])), 0, 0));
        $pageDataProvider = $this->createStub(PageDataProvider::class);
        $pageDataProvider->method('findPageDataComponentMetadata')->willReturn([]);
        $helper = new OrphanedResourceHelper($this->createStub(PageDataMetadataFactoryInterface::class), $usages, $this->registry, $this->publishableAttributeReader, $pageDataProvider);

        return new BinPurger($this->registry, $repository, $helper, new BinRetention($days), new MockClock('2026-12-11 12:00:00'));
    }
}
