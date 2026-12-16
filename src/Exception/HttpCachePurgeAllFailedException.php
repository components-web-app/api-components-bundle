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

use ApiPlatform\Metadata\Exception\HttpExceptionInterface;

class HttpCachePurgeAllFailedException extends \RuntimeException implements ExceptionInterface, HttpExceptionInterface
{
    public function getStatusCode(): int
    {
        return 502;
    }

    public function getHeaders(): array
    {
        return [];
    }
}
