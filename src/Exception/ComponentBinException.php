<?php

/*
 * This file is part of the CWA API Bundle
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Cwa\ApiBundle\Exception;

use Symfony\Component\HttpKernel\Exception\HttpException;

final class ComponentBinException extends HttpException implements ExceptionInterface
{
    public function __construct(int $statusCode, public readonly string $reason, string $message)
    {
        parent::__construct($statusCode, $message);
    }
}
