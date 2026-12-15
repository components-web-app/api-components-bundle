<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Tests\Helper\Sso\Provider;

use Silverback\ApiComponentsBundle\Helper\Sso\IdToken\IdTokenValidator;
use Silverback\ApiComponentsBundle\Helper\Sso\IdToken\JwksProvider;
use Silverback\ApiComponentsBundle\Helper\Sso\Provider\OAuthHttp;
use Silverback\ApiComponentsBundle\Tests\Functional\TestBundle\Stub\SsoProviderStub;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpClient\MockHttpClient;

trait ProviderHarnessTrait
{
    private const string NOW = '2026-12-09 12:00:00';
    private const string REDIRECT_URI = 'https://api.example/sso/x/callback';

    protected function setUp(): void
    {
        SsoProviderStub::reset();
    }

    protected function tearDown(): void
    {
        SsoProviderStub::reset();
    }

    private static function http(): OAuthHttp
    {
        return new OAuthHttp(new MockHttpClient(new SsoProviderStub()));
    }

    private static function idTokens(): IdTokenValidator
    {
        $clock = new MockClock(self::NOW);

        return new IdTokenValidator(new JwksProvider(new MockHttpClient(new SsoProviderStub()), new ArrayAdapter(), $clock), $clock);
    }

    /**
     * @return array<string, mixed>
     */
    private static function baseClaims(string $issuer, string $audience): array
    {
        $now = (new \DateTimeImmutable(self::NOW))->getTimestamp();

        return ['iss' => $issuer, 'aud' => $audience, 'sub' => 'subject', 'nonce' => 'nonce', 'iat' => $now, 'exp' => $now + 300];
    }

    /**
     * @return array<string, string>
     */
    private static function query(string $url): array
    {
        parse_str((string) parse_url($url, \PHP_URL_QUERY), $query);

        return array_map(strval(...), $query);
    }
}
