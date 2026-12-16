<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Tests\Fixture;

use ApiPlatform\Metadata\IriConverterInterface;
use Doctrine\Persistence\ObjectManager;
use PHPUnit\Framework\TestCase;
use Silverback\ApiComponentsBundle\EventListener\Console\FixtureLoadListener;
use Silverback\ApiComponentsBundle\Fixture\AbstractCwaScaffold;
use Silverback\ApiComponentsBundle\Fixture\CwaFixtureBuilder;
use Silverback\ApiComponentsBundle\Helper\Route\RouteGeneratorInterface;
use Silverback\ApiComponentsBundle\Helper\Timestamped\TimestampedDataPersister;

class AbstractCwaScaffoldTest extends TestCase
{
    public function test_fixtures_are_loading_while_the_scaffold_builds_and_flushes_and_not_after(): void
    {
        $fixtureLoad = new FixtureLoadListener();
        $seen = new \ArrayObject();
        $scaffold = new class($this->builder($fixtureLoad), $fixtureLoad, $seen) extends AbstractCwaScaffold {
            /** @param \ArrayObject<int, bool> $seen */
            public function __construct(CwaFixtureBuilder $cwa, private readonly FixtureLoadListener $fixtureLoad, private readonly \ArrayObject $seen)
            {
                parent::__construct($cwa);
            }

            public function build(CwaFixtureBuilder $cwa): void
            {
                $cwa->afterRoutes(function (): void {
                    $this->seen[] = $this->fixtureLoad->isLoadingFixtures();
                });
                $this->seen[] = $this->fixtureLoad->isLoadingFixtures();
            }
        };

        $scaffold->load($this->createStub(ObjectManager::class));

        self::assertSame([true, true], $seen->getArrayCopy());
        self::assertFalse($fixtureLoad->isLoadingFixtures());
    }

    public function test_a_scaffold_that_fails_still_ends_the_load(): void
    {
        $fixtureLoad = new FixtureLoadListener();
        $scaffold = new class($this->builder($fixtureLoad)) extends AbstractCwaScaffold {
            public function build(CwaFixtureBuilder $cwa): void
            {
                throw new \RuntimeException('The scaffold failed.');
            }
        };

        try {
            $scaffold->load($this->createStub(ObjectManager::class));
            self::fail('The scaffold did not fail.');
        } catch (\RuntimeException $exception) {
            self::assertSame('The scaffold failed.', $exception->getMessage());
        }

        self::assertFalse($fixtureLoad->isLoadingFixtures());
    }

    private function builder(FixtureLoadListener $fixtureLoad): CwaFixtureBuilder
    {
        return new CwaFixtureBuilder(
            $this->createStub(TimestampedDataPersister::class),
            $this->createStub(RouteGeneratorInterface::class),
            $this->createStub(IriConverterInterface::class),
            fixtureLoad: $fixtureLoad,
        );
    }
}
