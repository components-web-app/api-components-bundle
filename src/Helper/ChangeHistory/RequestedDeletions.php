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

use Symfony\Contracts\Service\ResetInterface;

final class RequestedDeletions implements ResetInterface
{
    /**
     * @var \WeakMap<object, true>
     */
    private \WeakMap $requested;

    public function __construct()
    {
        $this->requested = new \WeakMap();
    }

    public function mark(object $resource): void
    {
        $this->requested[$resource] = true;
    }

    public function isRequested(object $resource): bool
    {
        return isset($this->requested[$resource]);
    }

    public function reset(): void
    {
        $this->requested = new \WeakMap();
    }
}
