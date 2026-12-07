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

final class SubscribeUrlPatterns
{
    private const string MERGEABLE_PATH = '#^((?:/(?!\.{1,2}/)[A-Za-z0-9_.-]+)+)/:[A-Za-z][A-Za-z0-9_]*$#D';

    /**
     * @param list<string> $paths
     *
     * @return list<string>
     */
    public static function create(string $origin, array $paths, string $query): array
    {
        $mergeable = [];
        $separate = [];
        foreach ($paths as $path) {
            if (preg_match(self::MERGEABLE_PATH, $path, $matches)) {
                $mergeable[] = explode('/', $matches[1]);
            } else {
                $separate[] = $path;
            }
        }

        $patterns = \count($mergeable) > 1 ? [self::merge($mergeable), ...$separate] : $paths;

        return array_map(static fn (string $pattern): string => $origin . $pattern . $query, $patterns);
    }

    /**
     * @param non-empty-list<non-empty-list<string>> $paths
     */
    private static function merge(array $paths): string
    {
        $base = \array_slice($paths[0], 0, -1);
        foreach ($paths as $segments) {
            while ($base !== \array_slice(\array_slice($segments, 0, -1), 0, \count($base))) {
                array_pop($base);
            }
        }

        $names = [];
        foreach ($paths as $segments) {
            $names[implode('/', \array_slice($segments, \count($base), -1))][] = $segments[\count($segments) - 1];
        }

        $alternatives = [];
        foreach ($names as $prefix => $prefixNames) {
            $alternative = implode('|', $prefixNames);
            $alternatives[] = '' === $prefix ? $alternative : \sprintf('%s/(?:%s)', $prefix, $alternative);
        }

        return \sprintf('%s/(%s)/:id', implode('/', $base), str_replace('.', '\\.', implode('|', $alternatives)));
    }
}
