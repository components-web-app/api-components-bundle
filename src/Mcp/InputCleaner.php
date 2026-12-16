<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Cwa\ApiBundle\Mcp;

use Cwa\ApiBundle\Exception\RichTextRefusedException;
use Cwa\ApiBundle\Helper\RichText\CleanedInput;
use Cwa\ApiBundle\Helper\RichText\RichTextCleaner;

final readonly class InputCleaner
{
    public function __construct(private RichTextCleaner $richTextCleaner)
    {
    }

    /**
     * @param array<array-key, mixed> $values
     */
    public function clean(array $values): CleanedInput
    {
        try {
            return $this->richTextCleaner->clean($values);
        } catch (RichTextRefusedException $exception) {
            throw new ToolRefusedException($exception->getMessage());
        }
    }
}
