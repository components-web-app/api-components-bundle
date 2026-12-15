<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Helper\Sso\Provider;

final readonly class ProviderIdentity
{
    public function __construct(
        public string $subject,
        public ?string $email,
        public ?string $verifiedEmail,
        public bool $isAutoLinkAllowed,
        public ?int $authenticatedAt = null,
    ) {
    }
}
