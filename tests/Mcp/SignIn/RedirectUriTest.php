<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Tests\Mcp\SignIn;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Silverback\ApiComponentsBundle\Mcp\SignIn\AssistantHost;
use Silverback\ApiComponentsBundle\Mcp\SignIn\RedirectUri;

#[CoversClass(RedirectUri::class)]
#[CoversClass(AssistantHost::class)]
final class RedirectUriTest extends TestCase
{
    public static function accepted(): iterable
    {
        yield 'https' => ['https://claude.ai/api/mcp/auth_callback', 'claude.ai', false];
        yield 'no path' => ['https://claude.ai', 'claude.ai', false];
        yield 'a query' => ['https://claude.ai?a=b@c', 'claude.ai', false];
        yield 'upper case' => ['HTTPS://Claude.AI/Callback', 'claude.ai', false];
        yield 'the default https port' => ['https://claude.ai:443/x', 'claude.ai', false];
        yield 'another port' => ['https://claude.ai:8443/x', 'claude.ai:8443', false];
        yield 'port 80 over https' => ['https://claude.ai:80/x', 'claude.ai:80', false];
        yield 'punycode' => ['https://xn--bcher-kva.example/x', 'xn--bcher-kva.example', false];
        yield 'localhost' => ['http://localhost:5000/callback', 'localhost:5000', true];
        yield 'the default http port' => ['http://localhost:80/callback', 'localhost', true];
        yield 'port 443 over http' => ['http://localhost:443/callback', 'localhost:443', true];
        yield 'IPv4 loopback' => ['http://127.0.0.1:65535/', '127.0.0.1:65535', true];
        yield 'IPv6 loopback' => ['http://[::1]:1/', '[::1]:1', true];
        yield 'https loopback' => ['https://localhost/x', 'localhost', true];
    }

    #[DataProvider('accepted')]
    public function test_the_host_is_what_a_browser_gives(string $uri, string $host, bool $isLoopback): void
    {
        $redirectUri = RedirectUri::fromString($uri);

        self::assertNotNull($redirectUri);
        self::assertSame($uri, $redirectUri->uri);
        self::assertSame($host, $redirectUri->host);
        self::assertSame($isLoopback, AssistantHost::isLoopback($redirectUri->host));
    }

    public static function refused(): iterable
    {
        yield 'http' => ['http://claude.ai/x'];
        yield 'custom scheme' => ['cursor://anysphere.cursor-mcp/oauth/callback'];
        yield 'javascript' => ['javascript://localhost/%0aalert(1)'];
        yield 'user' => ['https://user@claude.ai/'];
        yield 'user and password' => ['https://user:password@claude.ai/'];
        yield 'loopback as a user' => ['http://localhost:80@evil.example/'];
        yield 'fragment' => ['https://claude.ai/#x'];
        yield 'empty fragment' => ['https://claude.ai/#'];
        yield 'backslash' => ['https://claude.ai\\@evil.example/'];
        yield 'backslash in the path' => ['https://claude.ai/\\x'];
        yield 'space' => ['https://claude.ai/ x'];
        yield 'trailing newline' => ["https://claude.ai/\n"];
        yield 'leading space' => [' https://claude.ai/'];
        yield 'tab in the host' => ["https://claude\t.ai/"];
        yield 'percent-encoded host' => ['https://claude%2eai/'];
        yield 'unicode host' => ['https://bücher.example/'];
        yield 'unicode full stop' => ['https://claude。ai/'];
        yield 'trailing dot' => ['https://claude.ai./'];
        yield 'empty port' => ['https://claude.ai:/'];
        yield 'port 0' => ['https://claude.ai:0/'];
        yield 'leading zero' => ['https://claude.ai:0443/'];
        yield 'port too high' => ['https://claude.ai:65536/'];
        yield 'IPv4' => ['https://203.0.113.4/'];
        yield 'short IPv4 loopback' => ['http://127.1/'];
        yield 'numeric host' => ['https://2130706433/'];
        yield 'hexadecimal last label' => ['https://1.0x7f/'];
        yield 'IPv6' => ['https://[2001:db8::1]/'];
        yield 'no dot' => ['https://intranet/'];
        yield 'localhost subdomain' => ['http://evil.localhost/'];
        yield 'missing slashes' => ['https:claude.ai'];
        yield 'one slash' => ['https:/claude.ai'];
        yield 'three slashes' => ['https:///claude.ai'];
        yield 'too long' => ['https://claude.ai/' . str_repeat('a', RedirectUri::MAX_LENGTH)];
        yield 'nothing' => [''];
    }

    #[DataProvider('refused')]
    public function test_anything_else_is_refused(string $uri): void
    {
        self::assertNull(RedirectUri::fromString($uri));
    }

    public static function registered(): iterable
    {
        yield 'the same' => ['https://claude.ai/callback', 'https://claude.ai/callback', true];
        yield 'another path' => ['https://claude.ai/callback2', 'https://claude.ai/callback', false];
        yield 'an added query' => ['https://claude.ai/callback?x=1', 'https://claude.ai/callback', false];
        yield 'another case' => ['https://Claude.ai/callback', 'https://claude.ai/callback', false];
        yield 'another https port' => ['https://claude.ai:8443/callback', 'https://claude.ai/callback', false];
        yield 'localhost with a port' => ['http://localhost:5000/callback', 'http://localhost/callback', true];
        yield 'IPv4 loopback with another port' => ['http://127.0.0.1:5000/', 'http://127.0.0.1:33418/', true];
        yield 'IPv6 loopback with a port' => ['http://[::1]:5000/x?y=1', 'http://[::1]/x?y=1', true];
        yield 'another loopback path' => ['http://localhost:5000/other', 'http://localhost/callback', false];
        yield 'another loopback name' => ['http://127.0.0.1:5000/callback', 'http://localhost/callback', false];
        yield 'another loopback scheme' => ['https://localhost:5000/callback', 'http://localhost/callback', false];
        yield 'another query on loopback' => ['http://localhost:5000/callback?x', 'http://localhost/callback', false];
        yield 'not a valid registration' => ['http://localhost:5000/callback', 'http://user@localhost/callback', false];
    }

    #[DataProvider('registered')]
    public function test_only_a_loopback_port_may_differ_from_what_is_registered(string $uri, string $registered, bool $expected): void
    {
        self::assertSame($expected, RedirectUri::fromString($uri)?->matches($registered));
    }

    public static function hosts(): iterable
    {
        yield 'a host' => ['assistant.example', 'assistant.example'];
        yield 'upper case' => ['Assistant.Example', 'assistant.example'];
        yield 'surrounding spaces' => [' assistant.example ', 'assistant.example'];
        yield 'a port' => ['assistant.example:8443', 'assistant.example:8443'];
        yield 'the default port' => ['assistant.example:443', 'assistant.example'];
        yield 'unicode' => ['Bücher.example', 'xn--bcher-kva.example'];
        yield 'sharp s' => ['straße.example', 'xn--strae-oqa.example'];
        yield 'a label of 63' => [str_repeat('a', 63) . '.example', str_repeat('a', 63) . '.example'];
        yield 'a label of 64' => [str_repeat('a', 64) . '.example', null];
        yield 'a URL' => ['https://assistant.example', null];
        yield 'a path' => ['assistant.example/x', null];
        yield 'a wildcard' => ['*.assistant.example', null];
        yield 'a user' => ['user@assistant.example', null];
        yield 'an IPv4 address' => ['203.0.113.4', null];
        yield 'an IPv4 address with a port' => ['203.0.113.4:8443', null];
        yield 'an IPv6 address' => ['[2001:db8::1]', null];
        yield 'localhost' => ['localhost', null];
        yield 'localhost with a port' => ['localhost:5000', null];
        yield 'localhost subdomain' => ['a.localhost', null];
        yield 'loopback' => ['127.0.0.1', null];
        yield 'invalid punycode' => ['xn--a-.example', null];
        yield 'invalid UTF-8' => ["\xff.example", null];
        yield 'a full-width address' => ['１２７.0.0.1', null];
        yield 'a bad port' => ['assistant.example:99999', null];
        yield 'a hyphen first' => ['-a.example', null];
        yield 'nothing' => ['', null];
    }

    #[DataProvider('hosts')]
    public function test_a_typed_host_is_stored_as_a_browser_gives_it_or_refused(string $typed, ?string $expected): void
    {
        self::assertSame($expected, AssistantHost::normalise($typed));
    }
}
