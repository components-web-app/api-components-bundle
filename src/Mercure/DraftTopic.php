<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Mercure;

final class DraftTopic
{
    private const string QUERY = '?draft=1';

    /**
     * @param string|string[] $topics
     *
     * @return ($topics is string ? string : string[])
     */
    public static function with(string|array $topics): string|array
    {
        if (\is_array($topics)) {
            return array_map(self::with(...), $topics);
        }

        return str_ends_with($topics, self::QUERY) ? $topics : $topics . self::QUERY;
    }

    /**
     * @param string|string[] $topics
     *
     * @return ($topics is string ? string : string[])
     */
    public static function without(string|array $topics): string|array
    {
        if (\is_array($topics)) {
            return array_map(self::without(...), $topics);
        }

        return str_ends_with($topics, self::QUERY) ? substr($topics, 0, -\strlen(self::QUERY)) : $topics;
    }
}
