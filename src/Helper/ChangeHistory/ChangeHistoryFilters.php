<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Helper\ChangeHistory;

final readonly class ChangeHistoryFilters
{
    /**
     * @param list<string> $deniedClasses
     */
    public function __construct(
        public array $deniedClasses = [],
        public ?string $resourceIri = null,
        public ?string $resourceId = null,
        public ?string $kind = null,
        public ?string $userId = null,
        public ?string $q = null,
        public ?\DateTimeImmutable $after = null,
        public ?\DateTimeImmutable $before = null,
    ) {
    }
}
