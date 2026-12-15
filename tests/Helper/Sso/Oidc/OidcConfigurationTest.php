<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Tests\Helper\Sso\Oidc;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Silverback\ApiComponentsBundle\Helper\Sso\Oidc\OidcConfiguration;

final class OidcConfigurationTest extends TestCase
{
    private const string ISSUER = 'https://idp.example.org/realms/acme';

    public function test_a_document_for_the_issuer_gives_its_endpoints_and_round_trips(): void
    {
        $document = self::document();

        $configuration = OidcConfiguration::fromDocument($document + ['userinfo_endpoint' => 'https://idp.example.org/userinfo'], self::ISSUER);

        self::assertEquals(new OidcConfiguration(self::ISSUER, 'https://idp.example.org/auth?tenant=1', 'https://idp.example.org/token', 'https://keys.example.org/certs'), $configuration);
        self::assertSame($document, $configuration?->toDocument());
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string}>
     */
    public static function refusedDocuments(): iterable
    {
        yield 'another issuer' => [['issuer' => 'https://idp.example.org/realms/other'] + self::document(), self::ISSUER];
        yield 'the issuer with a trailing slash' => [['issuer' => self::ISSUER . '/'] + self::document(), self::ISSUER];
        yield 'no issuer' => [array_diff_key(self::document(), ['issuer' => true]), self::ISSUER];
        yield 'a plain http issuer' => [['issuer' => 'http://idp.example.org'] + self::document(), 'http://idp.example.org'];
        yield 'no authorization endpoint' => [array_diff_key(self::document(), ['authorization_endpoint' => true]), self::ISSUER];
        yield 'a plain http token endpoint' => [['token_endpoint' => 'http://idp.example.org/token'] + self::document(), self::ISSUER];
        yield 'a jwks uri that is not a string' => [['jwks_uri' => ['https://keys.example.org/certs']] + self::document(), self::ISSUER];
    }

    /**
     * @param array<string, mixed> $document
     */
    #[DataProvider('refusedDocuments')]
    public function test_a_document_that_is_not_the_issuers_is_refused(array $document, string $issuer): void
    {
        self::assertNull(OidcConfiguration::fromDocument($document, $issuer));
    }

    /**
     * @return iterable<string, array{mixed, bool}>
     */
    public static function urls(): iterable
    {
        yield 'https' => ['https://idp.example.org', true];
        yield 'https with a path' => ['https://idp.example.org/realms/acme', true];
        yield 'http' => ['http://idp.example.org', false];
        yield 'no host' => ['https:///realms', false];
        yield 'relative' => ['/realms/acme', false];
        yield 'with a space' => ['https://idp.example.org/a b', false];
        yield 'with a newline' => ["https://idp.example.org/a\n", false];
        yield 'not a string' => [null, false];
        yield 'unparseable' => ['https://:80', false];
    }

    #[DataProvider('urls')]
    public function test_only_an_absolute_https_url_is_accepted(mixed $url, bool $isHttps): void
    {
        self::assertSame($isHttps, OidcConfiguration::isHttpsUrl($url));
    }

    /**
     * @return array<string, string>
     */
    private static function document(): array
    {
        return [
            'issuer' => self::ISSUER,
            'authorization_endpoint' => 'https://idp.example.org/auth?tenant=1',
            'token_endpoint' => 'https://idp.example.org/token',
            'jwks_uri' => 'https://keys.example.org/certs',
        ];
    }
}
