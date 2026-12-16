<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Entity\Security;

use Doctrine\ORM\Mapping as ORM;
use Silverback\ApiComponentsBundle\Repository\Security\AttemptCountRepository;

/**
 * @internal
 */
#[ORM\Entity(repositoryClass: AttemptCountRepository::class)]
#[ORM\Table(name: 'attempt_counter')]
#[ORM\Index(name: 'attempt_counter_window_start', columns: ['window_start'])]
class AttemptCount
{
    public function __construct(
        #[ORM\Id]
        #[ORM\Column(name: 'attempt_key', length: 64)]
        public private(set) string $key,
        #[ORM\Column(name: 'attempt_count', type: 'integer')]
        public private(set) int $count,
        #[ORM\Column(name: 'window_start', type: 'datetime_immutable')]
        public private(set) \DateTimeImmutable $windowStart,
    ) {
    }
}
