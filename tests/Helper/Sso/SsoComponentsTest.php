<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Tests\Helper\Sso;

use Lexik\Bundle\JWTAuthenticationBundle\Security\Http\Cookie\JWTCookieProvider;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Silverback\ApiComponentsBundle\Action\Sso\CallbackAction;
use Silverback\ApiComponentsBundle\Action\Sso\IdentitiesAction;
use Silverback\ApiComponentsBundle\Action\Sso\ProvidersAction;
use Silverback\ApiComponentsBundle\Action\Sso\SsoRouteLoader;
use Silverback\ApiComponentsBundle\Action\Sso\StartAction;
use Silverback\ApiComponentsBundle\Helper\Sso\SsoProviders;
use Silverback\ApiComponentsBundle\Helper\Sso\SsoUrls;
use Silverback\ApiComponentsBundle\Helper\Sso\StateCookie;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\DependencyInjection\Config\ContainerParametersResource;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Generator\UrlGenerator;
use Symfony\Component\Routing\RequestContext;

final class SsoComponentsTest extends TestCase
{
    public function test_every_route_is_loaded_when_enabled(): void
    {
        $routes = (new SsoRouteLoader(true))->load();

        $summary = [];
        foreach ($routes->all() as $name => $route) {
            $summary[$name] = [$route->getMethods(), $route->getPath(), $route->getDefault('_controller'), $route->getRequirement('provider'), $route->getDefault('_format')];
        }
        self::assertSame([
            SsoRouteLoader::PROVIDERS => [['GET'], '/sso/providers', ProvidersAction::class, null, 'json'],
            SsoRouteLoader::START => [['GET'], '/sso/{provider}/start', StartAction::class, '[a-z][a-z0-9_-]{0,31}', 'json'],
            SsoRouteLoader::CALLBACK => [['GET'], '/sso/{provider}/callback', CallbackAction::class, '[a-z][a-z0-9_-]{0,31}', 'json'],
            SsoRouteLoader::LINK => [['POST'], '/sso/{provider}/link', StartAction::class . '::link', '[a-z][a-z0-9_-]{0,31}', 'json'],
            SsoRouteLoader::REAUTHENTICATE => [['POST'], '/sso/{provider}/reauthenticate', StartAction::class . '::reauthenticate', '[a-z][a-z0-9_-]{0,31}', 'json'],
            SsoRouteLoader::IDENTITIES => [['GET'], '/sso/identities', IdentitiesAction::class . '::list', null, 'json'],
            SsoRouteLoader::UNLINK => [['POST'], '/sso/identities/{provider}/unlink', IdentitiesAction::class . '::unlink', '[a-z][a-z0-9_-]{0,31}', 'json'],
        ], $summary);
        self::assertEquals([new ContainerParametersResource([SsoRouteLoader::ENABLED_PARAMETER => true])], $routes->getResources());
    }

    public function test_only_the_provider_list_is_loaded_when_disabled(): void
    {
        $routes = (new SsoRouteLoader(false))->load();

        self::assertSame([SsoRouteLoader::PROVIDERS], array_keys($routes->all()));
        self::assertEquals([new ContainerParametersResource([SsoRouteLoader::ENABLED_PARAMETER => false])], $routes->getResources());
    }

    public function test_providers_are_ordered_by_preset_and_found_by_id(): void
    {
        $github = new FakeSsoProvider('github');
        $google = new FakeSsoProvider('google');
        $providers = new SsoProviders([$github, $google]);

        self::assertSame([$google, $github], $providers->all());
        self::assertSame($github, $providers->get('github'));
        self::assertNull($providers->get('microsoft'));
        self::assertSame([], (new SsoProviders([]))->all());
        self::assertSame('Microsoft', $providers->label('microsoft'));
        self::assertSame('okta', $providers->label('okta'));
    }

    public function test_a_generic_provider_is_listed_after_the_presets_by_its_own_label(): void
    {
        $okta = new FakeSsoProvider('okta', 'Company sign-in');
        $github = new FakeSsoProvider('github');
        $providers = new SsoProviders([$okta, $github]);

        self::assertSame([$github, $okta], $providers->all());
        self::assertSame('Company sign-in', $providers->label('okta'));
        self::assertSame('GitHub', $providers->label('github'));
        self::assertSame('oidc', SsoProviders::preset('okta'));
        self::assertSame('github', SsoProviders::preset('github'));
    }

    public function test_urls_use_the_configured_origins_and_the_route_prefix(): void
    {
        $urls = self::urls('https://api.example.com/', 'https://app.example.com:8443', '/_api');

        self::assertSame('https://api.example.com/_api/sso/google/start', $urls->start('google'));
        self::assertSame('https://api.example.com/_api/sso/google/callback', $urls->callback('google'));
        self::assertSame('/_api/sso/', $urls->cookiePath());
        self::assertSame('https://app.example.com:8443/account', $urls->land('/account'));
        self::assertSame('https://app.example.com:8443/account?sso_linked=google', $urls->land('/account', ['sso_linked' => 'google']));
        self::assertSame('https://app.example.com:8443/account?tab=1&sso_error=a%20b', $urls->land('/account?tab=1', ['sso_error' => 'a b']));
        self::assertSame('https://app.example.com:8443/sign-in?sso_error=cancelled', $urls->login(['sso_error' => 'cancelled']));
        self::assertSame('/home', $urls->redirectPath('/_api/me'));
        self::assertSame('/_apiary', $urls->redirectPath('/_apiary'));
        self::assertSame('/sso/', self::urls('https://api.example.com', 'https://app.example.com', '')->cookiePath());
    }

    /**
     * @return iterable<string, array{?string, ?string, string}>
     */
    public static function badOrigins(): iterable
    {
        yield 'no api origin' => [null, 'https://app.example.com', 'silverback_api_components.sso.api_origin must be a scheme and host with an optional port.'];
        yield 'an api origin with a path' => ['https://api.example.com/x', 'https://app.example.com', 'silverback_api_components.sso.api_origin must be a scheme and host with an optional port.'];
        yield 'no front-end origin' => ['https://api.example.com', null, 'silverback_api_components.sso.front_end_origin must be a scheme and host with an optional port.'];
    }

    #[DataProvider('badOrigins')]
    public function test_an_origin_that_is_not_one_is_refused(?string $api, ?string $frontEnd, string $message): void
    {
        $urls = self::urls($api, $frontEnd, '');
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage($message);

        $urls->callback('google');
        $urls->land('/');
    }

    public function test_the_state_cookie_must_equal_the_query_state(): void
    {
        $request = static fn (?string $cookie, mixed $query): Request => new Request(null === $query ? [] : ['state' => $query], [], [], null === $cookie ? [] : [StateCookie::NAME => $cookie]);
        $cookies = new StateCookie(self::urls('https://api.example.com', 'https://app.example.com', ''), new JWTCookieProvider('jwt', null, 'lax', '/', null), new MockClock());

        self::assertSame('abc', $cookies->state($request('abc', 'abc')));
        self::assertNull($cookies->state($request('abc', 'abd')));
        self::assertNull($cookies->state($request(null, 'abc')));
        self::assertNull($cookies->state($request('abc', null)));
        self::assertNull($cookies->state($request('', '')));
        self::assertNull($cookies->state($request('abc', ['abc'])));
        self::assertNull($cookies->state(new Request(['state' => 'abc'], [], [], [StateCookie::NAME => ['abc']])));
        self::assertNull($cookies->clear()->getDomain());
        self::assertSame('', $cookies->clear()->getValue());
        self::assertSame(1, $cookies->clear()->getExpiresTime());
    }

    private static function urls(?string $api, ?string $frontEnd, string $prefix): SsoUrls
    {
        $routes = (new SsoRouteLoader(true))->load();
        $routes->addPrefix($prefix);

        return new SsoUrls(new UrlGenerator($routes, new RequestContext()), $api, $frontEnd, '/sign-in', '/home');
    }
}
