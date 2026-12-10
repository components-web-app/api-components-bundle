<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Helper\RichText;

final readonly class CleanedInput
{
    /**
     * @param array<array-key, mixed> $values
     * @param list<string>            $changed
     */
    public function __construct(
        public array $values,
        public array $changed,
    ) {
    }
}
