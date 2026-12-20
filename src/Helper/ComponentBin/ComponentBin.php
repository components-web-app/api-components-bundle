<?php

/*
 * This file is part of the CWA API Bundle
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Cwa\ApiBundle\Helper\ComponentBin;

use ApiPlatform\Validator\Exception\ValidationException;
use Cwa\ApiBundle\Entity\Core\ComponentPosition;
use Cwa\ApiBundle\Exception\ComponentBinException;
use Cwa\ApiBundle\Helper\ComponentPosition\ComponentPositionPlacer;
use Cwa\ApiBundle\Helper\Timestamped\TimestampedDataPersister;
use Doctrine\Persistence\ManagerRegistry;
use Psr\Clock\ClockInterface;
use Symfony\Component\Validator\Validator\ValidatorInterface;

final readonly class ComponentBin
{
    public function __construct(
        private ManagerRegistry $registry,
        private ComponentPositionPlacer $placer,
        private ValidatorInterface $validator,
        private TimestampedDataPersister $timestampedDataPersister,
        private ClockInterface $clock,
    ) {
    }

    public function bin(ComponentPosition $position): void
    {
        if ($position->isBinned()) {
            throw new ComponentBinException(409, BinRefusal::ALREADY_BINNED, 'This is already in the bin.');
        }
        if (null !== $position->pageDataProperty) {
            throw new ComponentBinException(422, BinRefusal::DYNAMIC_POSITION, 'A position filled from page data cannot be put in the bin.');
        }
        if (null === $position->component) {
            throw new ComponentBinException(422, BinRefusal::EMPTY_POSITION, 'A position with no component cannot be put in the bin.');
        }

        $position->bin($this->clock->now());
        $this->save($position);
    }

    public function restore(ComponentPosition $position): void
    {
        if (!$position->isBinned()) {
            throw new ComponentBinException(409, BinRefusal::NOT_BINNED, 'This is not in the bin.');
        }
        if (null === $position->component) {
            throw new ComponentBinException(409, BinRefusal::COMPONENT_GONE, 'The component no longer exists.');
        }
        $group = $position->getDeletedFrom() ?? throw new ComponentBinException(409, BinRefusal::GROUP_GONE, 'The place this was removed from no longer exists. Move it to another place instead.');

        $position->takeOutOfBin($group);
        $violations = $this->validator->validate($position);
        if (\count($violations)) {
            throw BinRefusal::of($violations) ?? new ValidationException($violations);
        }
        $this->placer->putBack($position);
        $this->save($position);
    }

    private function save(ComponentPosition $position): void
    {
        $this->timestampedDataPersister->persistTimestampedFields($position, false);
        $this->registry->getManagerForClass(ComponentPosition::class)?->flush();
    }
}
