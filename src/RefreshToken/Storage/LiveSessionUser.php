<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\RefreshToken\Storage;

final readonly class LiveSessionUser
{
    public function __construct(
        public bool $enabled,
        public bool $twoFactorEnabled,
        public ?\DateTimeImmutable $twoFactorSetupSkippedAt = null,
    ) {
    }
}
