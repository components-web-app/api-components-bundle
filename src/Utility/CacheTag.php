<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Utility;

final class CacheTag
{
    public const string EMPTY_MESSAGE = 'A cache tag cannot be empty.';
    public const string SPLIT_MESSAGE = 'A cache tag cannot contain a space or a comma.';
    public const string SEPARATOR_PATTERN = '/[\s,]/';

    public static function violation(string $tag): ?string
    {
        if ('' === $tag) {
            return self::EMPTY_MESSAGE;
        }

        return preg_match(self::SEPARATOR_PATTERN, $tag) ? self::SPLIT_MESSAGE : null;
    }
}
