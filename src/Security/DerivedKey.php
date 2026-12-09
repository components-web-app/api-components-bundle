<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Security;

final class DerivedKey
{
    public static function from(#[\SensitiveParameter] string $secret, string $purpose, int $length = 32): string
    {
        return hash_hkdf('sha256', $secret, $length, $purpose);
    }
}
