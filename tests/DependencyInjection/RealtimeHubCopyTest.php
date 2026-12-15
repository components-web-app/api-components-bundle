<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Tests\DependencyInjection;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Silverback\ApiComponentsBundle\DependencyInjection\RealtimeHubCopy;

class RealtimeHubCopyTest extends TestCase
{
    private const array JWT = ['secret' => '%env(MERCURE_JWT_SECRET)%', 'publish' => '*'];

    private const array HUB = ['url' => '%env(MERCURE_URL)%', 'public_url' => '%env(MERCURE_PUBLIC_URL)%', 'protocol_version' => '1.0', 'cookie_name' => '__Secure-mercure_access_token', 'jwt' => self::JWT];

    private const array OTHER = ['url' => 'https://other.example.com/.well-known/mercure', 'jwt' => ['value' => 'other']];

    private static function expected(string $defaultHub, array $hub, string $url): array
    {
        return [
            'mercure' => ['default_hub' => $defaultHub, 'hubs' => ['cwa_realtime' => $hub + ['http_client' => 'cwa_realtime.mercure_client']]],
            'framework' => ['http_client' => ['scoped_clients' => ['cwa_realtime.mercure_client' => ['base_uri' => $url, 'timeout' => 1, 'max_duration' => 1, 'retry_failed' => false]]]],
        ];
    }

    /**
     * @return iterable<string, array{list<array<string, mixed>>, ?string, ?array<string, mixed>}>
     */
    public static function configs(): iterable
    {
        yield 'the first hub declared, kept the default' => [[['hubs' => ['default' => self::HUB, 'other' => self::OTHER]]], null, self::expected('default', self::HUB, '%env(MERCURE_URL)%')];
        yield 'the hub named the default' => [[['hubs' => ['default' => self::HUB, 'other' => self::OTHER], 'default_hub' => 'other']], null, self::expected('other', self::OTHER, 'https://other.example.com/.well-known/mercure')];
        yield 'the default hub named by a later config' => [[['hubs' => ['default' => self::HUB, 'other' => self::OTHER]], ['default_hub' => 'other']], null, self::expected('other', self::OTHER, 'https://other.example.com/.well-known/mercure')];
        yield 'the hub the bundle names, the default kept' => [[['hubs' => ['default' => self::HUB, 'other' => self::OTHER]]], 'other', self::expected('default', self::OTHER, 'https://other.example.com/.well-known/mercure')];
        yield 'a hub merged across configs' => [[['hubs' => ['default' => self::HUB]], ['hubs' => ['default' => ['url' => 'https://later.example.com', 'jwt' => ['publish' => 'x']]]]], null, self::expected('default', array_replace(self::HUB, ['url' => 'https://later.example.com', 'jwt' => ['secret' => '%env(MERCURE_JWT_SECRET)%', 'publish' => 'x']]), 'https://later.example.com')];
        yield 'only what publishing and the cookie need' => [[['hubs' => ['default' => ['url' => 'https://example.com', 'publisher' => ['value' => 'p'], 'subscriber' => ['secret' => 's'], 'jwt_provider' => 'app.provider', 'bus' => 'app.bus', 'http_client' => 'app.client']]]], null, self::expected('default', ['url' => 'https://example.com', 'publisher' => ['value' => 'p'], 'subscriber' => ['secret' => 's'], 'jwt_provider' => 'app.provider'], 'https://example.com')];
        yield 'no hub' => [[['clear_cookie_on_logout' => false]], null, null];
        yield 'a hub with no url publishes in process' => [[['hubs' => ['default' => ['jwt' => self::JWT]]]], null, null];
        yield 'a hub the bundle names that is not declared' => [[['hubs' => ['default' => self::HUB]]], 'missing', null];
        yield 'a cwa_realtime hub the application declares itself' => [[['hubs' => ['default' => self::HUB, 'cwa_realtime' => self::OTHER]]], null, null];
    }

    /**
     * @param list<array<string, mixed>> $configs
     * @param array<string, mixed>|null  $expected
     */
    #[DataProvider('configs')]
    public function test_the_realtime_hub_copies_the_hub_the_bundle_publishes_through_and_keeps_the_default(array $configs, ?string $hubName, ?array $expected): void
    {
        self::assertSame($expected, RealtimeHubCopy::prependedConfigs($configs, $hubName));
    }
}
