<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Exception;

class RichTextRefusedException extends \RuntimeException implements ExceptionInterface
{
    public function __construct(public readonly string $path, public readonly string $reason)
    {
        parent::__construct(\sprintf('%s: %s', $path, $reason));
    }
}
