<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\HttpCache;

use Silverback\ApiComponentsBundle\Mercure\AnonymousResourceReader;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Contracts\Service\ResetInterface;

final class ResponseExpiry implements ResetInterface
{
    private ?\DateTimeInterface $expiry = null;

    public function __construct(private readonly RequestStack $requestStack)
    {
    }

    public function record(?\DateTimeInterface $moment): void
    {
        if (null === $moment || $this->requestStack->getCurrentRequest()?->attributes->getBoolean(AnonymousResourceReader::REQUEST_ATTRIBUTE)) {
            return;
        }

        if (null === $this->expiry || $moment < $this->expiry) {
            $this->expiry = $moment;
        }
    }

    public function getExpiry(): ?\DateTimeInterface
    {
        return $this->expiry;
    }

    public function reset(): void
    {
        $this->expiry = null;
    }
}
