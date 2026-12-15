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
use Symfony\Component\Security\Core\Exception\DisabledException;

/**
 * @author Daniel West <daniel@silverback.is>
 */
class UserDisabledException extends DisabledException implements HttpExceptionInterface
{
    public function getStatusCode(): int
    {
        return 401;
    }

    public function getHeaders(): array
    {
        return [];
    }

    public function getMessageKey(): string
    {
        return $this->getMessage();
    }
}
