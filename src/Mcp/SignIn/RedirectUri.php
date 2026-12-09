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

final readonly class RedirectUri
{
    public const int MAX_LENGTH = 1000;

    private function __construct(
        public string $uri,
        public string $host,
        public string $scheme,
        public string $name,
        public string $target,
    ) {
    }

    public static function fromString(string $uri): ?self
    {
        if (
            \strlen($uri) > self::MAX_LENGTH
            || 1 !== preg_match('~\A(https?)://(\[::1\]|[a-z0-9.-]+)(?::(' . AssistantHost::PORT . '))?((?:[/?][!$-;=?-Z\[\]_a-z\~]*)?)\z~i', $uri, $matches)
        ) {
            return null;
        }
        $scheme = strtolower($matches[1]);
        $name = strtolower($matches[2]);
        $host = AssistantHost::withPort($name, '' === $matches[3] ? null : (int) $matches[3], $scheme);
        if (null === $host || !(AssistantHost::isLoopbackName($name) || ('https' === $scheme && AssistantHost::isName($name)))) {
            return null;
        }

        return new self($uri, $host, $scheme, $name, $matches[4]);
    }

    public function matches(string $registered): bool
    {
        if ($registered === $this->uri) {
            return true;
        }
        $other = self::fromString($registered);

        return null !== $other
            && 'http' === $this->scheme
            && [$other->scheme, $other->name, $other->target] === [$this->scheme, $this->name, $this->target];
    }
}
