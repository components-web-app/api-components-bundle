<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Tests\Security\Http;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Silverback\ApiComponentsBundle\Security\Http\CrossSiteGuard;
use Symfony\Component\HttpFoundation\Request;

final class CrossSiteGuardTest extends TestCase
{
    #[DataProvider('fetchSites')]
    public function test_a_request_is_cross_site_only_when_the_browser_says_so_in_any_case(?string $site, bool $expected): void
    {
        self::assertSame($expected, CrossSiteGuard::isCrossSite(self::request(site: $site)));
    }

    /**
     * @return iterable<string, array{?string, bool}>
     */
    public static function fetchSites(): iterable
    {
        yield 'cross-site' => ['cross-site', true];
        yield 'Cross-Site' => ['Cross-Site', true];
        yield 'same-site' => ['same-site', false];
        yield 'same-origin' => ['same-origin', false];
        yield 'none' => ['none', false];
        yield 'no header' => [null, false];
    }

    #[DataProvider('contentTypes')]
    public function test_a_cross_site_request_without_a_json_content_type_is_refused(?string $site, ?string $contentType, bool $expected): void
    {
        self::assertSame($expected, CrossSiteGuard::refusesWithoutJson(self::request(site: $site, contentType: $contentType)));
    }

    /**
     * @return iterable<string, array{?string, ?string, bool}>
     */
    public static function contentTypes(): iterable
    {
        yield 'cross-site text' => ['cross-site', 'text/plain', true];
        yield 'cross-site form' => ['cross-site', 'application/x-www-form-urlencoded', true];
        yield 'cross-site with no content type' => ['cross-site', null, true];
        yield 'cross-site JSON' => ['cross-site', 'application/json', false];
        yield 'cross-site JSON-LD with a charset' => ['cross-site', 'application/ld+json; charset=utf-8', false];
        yield 'same-site text' => ['same-site', 'text/plain', false];
        yield 'no header with text' => [null, 'text/plain', false];
    }

    #[DataProvider('routes')]
    public function test_only_a_post_to_a_json_only_route_requires_json_from_another_site(string $method, ?string $policy, bool $expected): void
    {
        $request = self::request(method: $method);
        if (null !== $policy) {
            $request->attributes->set(CrossSiteGuard::ROUTE_ATTRIBUTE, $policy);
        }

        self::assertSame($expected, CrossSiteGuard::requiresJsonFromAnotherSite($request));
    }

    /**
     * @return iterable<string, array{string, ?string, bool}>
     */
    public static function routes(): iterable
    {
        yield 'a POST to a JSON-only route' => ['POST', CrossSiteGuard::JSON_ONLY, true];
        yield 'a GET to a JSON-only route' => ['GET', CrossSiteGuard::JSON_ONLY, false];
        yield 'a POST to a route with another value' => ['POST', 'other', false];
        yield 'a POST to a route with no value' => ['POST', null, false];
    }

    public function test_the_route_defaults_name_the_json_only_rule(): void
    {
        self::assertSame(['_cwa_cross_site' => 'json_only'], CrossSiteGuard::JSON_ONLY_ROUTE_DEFAULTS);
    }

    private static function request(string $method = 'POST', ?string $site = 'cross-site', ?string $contentType = 'text/plain'): Request
    {
        $request = Request::create('https://example.com/2fa/reset/1', $method);
        if (null !== $site) {
            $request->headers->set('Sec-Fetch-Site', $site);
        }
        if (null !== $contentType) {
            $request->headers->set('Content-Type', $contentType);
        }

        return $request;
    }
}
