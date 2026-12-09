<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Tests\Functional\Sso;

use Silverback\ApiComponentsBundle\Tests\Functional\FunctionalTestCase;

final class SsoProvidersTest extends FunctionalTestCase
{
    use SsoTrait;

    public function test_the_enabled_providers_are_listed_publicly_in_a_fixed_order(): void
    {
        $client = self::ssoClient();

        $client->request('GET', self::API . '/sso/providers');

        self::assertResponseIsSuccessful();
        self::assertSame(['providers' => [
            ['id' => 'google', 'name' => 'Google', 'preset' => 'google', 'startUrl' => 'https://example.com/sso/google/start'],
            ['id' => 'microsoft', 'name' => 'Microsoft', 'preset' => 'microsoft', 'startUrl' => 'https://example.com/sso/microsoft/start'],
            ['id' => 'github', 'name' => 'GitHub', 'preset' => 'github', 'startUrl' => 'https://example.com/sso/github/start'],
            ['id' => 'acme', 'name' => 'Acme sign-in', 'preset' => 'oidc', 'startUrl' => 'https://example.com/sso/acme/start'],
        ]], $client->getResponse()->toArray());
        self::assertSame('max-age=300, public, s-maxage=300', $client->getResponse()->getHeaders(false)['cache-control'][0]);
    }

    public function test_a_disabled_provider_is_neither_listed_nor_started(): void
    {
        static::bootKernel(['bundleConfig' => ['sso' => ['microsoft' => ['enabled' => false]]]]);
        $client = self::ssoClient();

        $client->request('GET', self::API . '/sso/providers');
        self::assertSame(['google', 'github', 'acme'], array_column($client->getResponse()->toArray()['providers'], 'id'));

        $client->request('GET', self::API . '/sso/microsoft/start');
        self::assertResponseStatusCodeSame(404);
    }

    public function test_the_start_urls_follow_the_route_prefix(): void
    {
        static::bootKernel(['routePrefix' => '/_api']);
        $client = self::ssoClient();

        $client->request('GET', self::API . '/_api/sso/providers');

        self::assertSame('https://example.com/_api/sso/google/start', $client->getResponse()->toArray()['providers'][0]['startUrl']);
    }
}
