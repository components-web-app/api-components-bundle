<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Mcp;

use Silverback\ApiComponentsBundle\Exception\RichTextRefusedException;
use Silverback\ApiComponentsBundle\Helper\RichText\CleanedInput;
use Silverback\ApiComponentsBundle\Helper\RichText\RichTextCleaner;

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
