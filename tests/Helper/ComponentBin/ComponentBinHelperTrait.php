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

use ApiPlatform\Metadata\IriConverterInterface;
use Cwa\ApiBundle\Helper\ComponentBin\ComponentBin;
use Cwa\ApiBundle\Helper\ComponentPosition\ComponentPositionIriResolver;
use Cwa\ApiBundle\Helper\ComponentPosition\ComponentPositionOrderer;
use Cwa\ApiBundle\Helper\ComponentPosition\ComponentPositionPlacer;
use Cwa\ApiBundle\Helper\Timestamped\TimestampedDataPersister;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Validator\ConstraintViolation;
use Symfony\Component\Validator\ConstraintViolationList;
use Symfony\Component\Validator\Validator\ValidatorInterface;

trait ComponentBinHelperTrait
{
    private int $flushes = 0;

    private function componentBin(string ...$violations): ComponentBin
    {
        $entityManager = $this->createStub(EntityManagerInterface::class);
        $entityManager->method('flush')->willReturnCallback(function (): void {
            ++$this->flushes;
        });
        $registry = $this->createStub(ManagerRegistry::class);
        $registry->method('getManagerForClass')->willReturn($entityManager);
        $validator = $this->createStub(ValidatorInterface::class);
        $validator->method('validate')->willReturn(new ConstraintViolationList(array_map(static fn (string $message): ConstraintViolation => new ConstraintViolation($message, $message, [], null, 'componentGroup', null), $violations)));

        return new ComponentBin($registry, new ComponentPositionPlacer(new ComponentPositionOrderer(), new ComponentPositionIriResolver($this->createStub(IriConverterInterface::class))), $validator, $this->createStub(TimestampedDataPersister::class), new MockClock('2026-01-01T01:00:00+02:00'));
    }
}
