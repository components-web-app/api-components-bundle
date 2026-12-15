<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Helper\Sso;

final readonly class PendingAuthorization
{
    public function __construct(
        public string $provider,
        public string $purpose,
        #[\SensitiveParameter]
        public string $codeVerifier,
        public string $nonce,
        public string $redirectPath,
        public ?string $userId,
        public bool $isUsable = true,
    ) {
    }
}
