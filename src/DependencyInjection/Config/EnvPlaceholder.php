<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\DependencyInjection\Config;

final class EnvPlaceholder
{
    private const string PATTERN = '/env_[0-9a-f]{16}_\w*_[0-9a-f]{32}/';

    public static function isIn(mixed $value): bool
    {
        return \is_string($value) && 1 === preg_match(self::PATTERN, $value);
    }
}
