<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Event;

use Symfony\Contracts\EventDispatcher\Event;

final class ChangeHistoryRestoreEvent extends Event
{
    /**
     * @param array<string, mixed> $write
     */
    public function __construct(
        public readonly object $resource,
        public readonly object $target,
        public readonly array $write,
        public readonly bool $isDate,
    ) {
    }
}
