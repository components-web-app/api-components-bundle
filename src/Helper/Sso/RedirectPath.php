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

final class RedirectPath
{
    public const int MAX_LENGTH = 2048;

    public static function normalise(mixed $path, string $default, string $apiPrefix = ''): string
    {
        return self::isPlainInternalPath($path, $apiPrefix) ? $path : $default;
    }

    /**
     * @phpstan-assert-if-true string $path
     */
    public static function isPlainInternalPath(mixed $path, string $apiPrefix = ''): bool
    {
        if (!\is_string($path) || '' === $path || \strlen($path) > self::MAX_LENGTH || '/' !== $path[0]) {
            return false;
        }
        if (1 === preg_match('~\A/[/\\\\]|[\\\\#\s\x00-\x1f\x7f]~u', $path) || 1 !== preg_match('//u', $path)) {
            return false;
        }
        if ('' !== $apiPrefix && ($path === $apiPrefix || str_starts_with($path, $apiPrefix . '/') || str_starts_with($path, $apiPrefix . '?'))) {
            return false;
        }
        $parts = parse_url($path);

        return \is_array($parts) && !isset($parts['scheme']) && !isset($parts['host']) && !isset($parts['user']);
    }
}
