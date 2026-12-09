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

use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

final class PublishPermissionRequiredException extends AccessDeniedHttpException implements ExceptionInterface
{
    public function __construct(public readonly string $reason, string $message, ?\Throwable $previous = null)
    {
        parent::__construct($message, $previous);
    }
}
