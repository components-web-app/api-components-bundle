<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Tests\Functional;

use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Contracts\HttpClient\ResponseInterface;

/**
 * This has been created to give responses to varnish PURGE requests.
 *
 * @author Daniel West <daniel@silverback.is>
 */
class MockClientCallback
{
    private static bool $cacheUnreachable = false;

    /**
     * @var list<string>
     */
    private static array $purgeRequests = [];

    public const string BREACH_RANGE_URL = 'https://api.pwnedpasswords.com/range/';

    /**
     * @var list<string>
     */
    private static array $breachedPasswords = [];

    /**
     * @var list<string>
     */
    private static array $breachRequests = [];

    private static bool $breachServiceDown = false;

    public static function breachPassword(string $password): void
    {
        self::$breachedPasswords[] = $password;
    }

    public static function setBreachServiceDown(bool $down): void
    {
        self::$breachServiceDown = $down;
    }

    /**
     * @return list<string>
     */
    public static function breachRequests(): array
    {
        return self::$breachRequests;
    }

    public static function resetBreaches(): void
    {
        self::$breachedPasswords = [];
        self::$breachRequests = [];
        self::$breachServiceDown = false;
    }

    public static function setCacheUnreachable(bool $cacheUnreachable): void
    {
        self::$cacheUnreachable = $cacheUnreachable;
    }

    /**
     * @return list<string>
     */
    public static function purgeRequests(): array
    {
        return self::$purgeRequests;
    }

    public static function clearPurgeRequests(): void
    {
        self::$purgeRequests = [];
    }

    public function __invoke(string $method, string $url, array $options = []): ResponseInterface
    {
        if (str_starts_with($url, self::BREACH_RANGE_URL)) {
            return self::breachRange($url);
        }
        if ('PURGE' === $method) {
            self::$purgeRequests[] = $url;
        }
        if (self::$cacheUnreachable && 'PURGE' === $method) {
            return new MockResponse('', ['error' => \sprintf('Could not resolve host: %s', parse_url($url, \PHP_URL_HOST))]);
        }

        return new MockResponse('OK');
    }

    private static function breachRange(string $url): ResponseInterface
    {
        self::$breachRequests[] = $url;
        if (self::$breachServiceDown) {
            return new MockResponse('', ['http_code' => 503]);
        }
        $prefix = substr($url, \strlen(self::BREACH_RANGE_URL), 5);
        $lines = ['0018A45C4D1DEF81644B54AB7F969B88D65:1'];
        foreach (self::$breachedPasswords as $password) {
            $hash = strtoupper(sha1($password));
            if (str_starts_with($hash, $prefix)) {
                $lines[] = substr($hash, 5) . ':42';
            }
        }

        return new MockResponse(implode("\r\n", $lines));
    }
}
