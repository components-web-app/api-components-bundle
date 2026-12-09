<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Mcp\SignIn;

final class AssistantHost
{
    public const string PORT = '[1-9][0-9]{0,4}';
    private const array LOOPBACK = ['localhost', '127.0.0.1', '[::1]'];

    public static function normalise(string $typed): ?string
    {
        if (1 !== preg_match('/\A([^:\s]+)(?::(' . self::PORT . '))?\z/u', trim($typed), $matches)) {
            return null;
        }
        $name = idn_to_ascii($matches[1], \IDNA_NONTRANSITIONAL_TO_ASCII | \IDNA_CHECK_BIDI | \IDNA_CHECK_CONTEXTJ, \INTL_IDNA_VARIANT_UTS46);
        if (false === $name || !self::isName($name)) {
            return null;
        }

        return self::withPort($name, isset($matches[2]) ? (int) $matches[2] : null, 'https');
    }

    public static function withPort(string $name, ?int $port, string $scheme): ?string
    {
        if (null === $port || ('https' === $scheme ? 443 : 80) === $port) {
            return $name;
        }

        return $port > 65535 ? null : $name . ':' . $port;
    }

    public static function isName(string $name): bool
    {
        return \strlen($name) <= 253 && 1 === preg_match('/\A(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+(?!localhost\z)[a-z](?:[a-z0-9-]{0,61}[a-z0-9])?\z/', $name);
    }

    public static function isLoopbackName(string $name): bool
    {
        return \in_array($name, self::LOOPBACK, true);
    }

    public static function isLoopback(string $host): bool
    {
        return self::isLoopbackName((string) preg_replace('/:[0-9]+\z/', '', $host));
    }
}
