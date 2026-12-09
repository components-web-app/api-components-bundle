<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Tests\Functional\Configuration;

use PHPUnit\Framework\Attributes\DataProvider;
use Silverback\ApiComponentsBundle\Entity\Component\Collection;
use Silverback\ApiComponentsBundle\Tests\Functional\FunctionalTestCase;
use Silverback\ApiComponentsBundle\Tests\Functional\TestBundle\Entity\RefreshToken;
use Silverback\ApiComponentsBundle\Tests\Functional\Trait\ApiRequestTrait;
use Silverback\ApiComponentsBundle\Tests\Functional\Trait\AuthenticationTrait;
use Silverback\ApiComponentsBundle\Tests\Functional\Trait\CookieTrait;
use Silverback\ApiComponentsBundle\Tests\Functional\Trait\ResourceTrait;

final class BundleConfigurationTest extends FunctionalTestCase
{
    use ApiRequestTrait;
    use AuthenticationTrait;
    use CookieTrait;
    use ResourceTrait;

    private const array ENV = [
        'CWA_TEST_TTL' => '1234',
        'CWA_TEST_SWITCH' => '0',
        'CWA_TEST_SECONDS' => '45',
        'CWA_TEST_BASE_URL' => 'http://cache.test',
        'CWA_TEST_MEMORY' => '512M',
        'CWA_TEST_NAME' => 'Environment Website',
    ];

    protected function setUp(): void
    {
        foreach (self::ENV as $name => $value) {
            $_ENV[$name] = $value;
        }
        parent::setUp();
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        foreach (array_keys(self::ENV) as $name) {
            unset($_ENV[$name]);
        }
    }

    public function test_the_application_compiles_and_logs_in_with_typed_options_from_the_environment(): void
    {
        static::bootKernel(['bundleConfig' => [
            'website_name' => '%env(CWA_TEST_NAME)%',
            'refresh_token' => ['ttl' => '%env(int:CWA_TEST_TTL)%'],
            'mercure' => ['secure_subscriptions' => '%env(bool:CWA_TEST_SWITCH)%'],
            'imagine' => ['memory_limit' => '%env(CWA_TEST_MEMORY)%'],
            'user' => [
                'email_verification' => ['verify_on_register' => '%env(bool:CWA_TEST_SWITCH)%', 'deny_unverified_login' => '%env(bool:CWA_TEST_SWITCH)%', 'repeat_ttl_seconds' => '%env(int:CWA_TEST_SECONDS)%'],
                'password_reset' => ['repeat_ttl_seconds' => '%env(int:CWA_TEST_SECONDS)%'],
            ],
            'http_cache' => ['warm_after_flush' => ['enabled' => true, 'base_url' => '%env(CWA_TEST_BASE_URL)%', 'max_time' => '%env(float:CWA_TEST_SECONDS)%', 'limit' => '%env(int:CWA_TEST_SECONDS)%']],
        ]]);
        $client = static::createClient();
        self::createUser(['ROLE_ADMIN'], 'admin', 'admin@example.com', 'admin-password');
        $before = time();

        $response = self::requestJsonLd($client, 'POST', '/login', ['username' => 'admin', 'password' => 'admin-password']);

        self::assertResponseStatusCodeSame(204);
        $tokens = self::getEntityManager()->getRepository(RefreshToken::class)->findAll();
        self::assertCount(1, $tokens);
        self::assertEqualsWithDelta($before + 1234, $tokens[0]->getExpiresAt()->getTimestamp(), 10);
        $mercureCookies = array_values(array_filter($response->getHeaders()['set-cookie'], static fn (string $cookie): bool => str_contains($cookie, 'mercure')));
        self::assertCount(1, $mercureCookies);
        self::assertMatchesRegularExpression('/Max-Age=(3600|359\d)/i', $mercureCookies[0]);

        self::assertSame('Environment Website', $client->request('GET', '/docs.jsonopenapi', ['headers' => ['accept' => 'application/vnd.openapi+json']])->toArray()['info']['title']);
    }

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function builtInComponents(): iterable
    {
        yield 'form' => ['form', '/component/forms', '/component/collections'];
        yield 'collection' => ['collection', '/component/collections', '/component/forms'];
    }

    #[DataProvider('builtInComponents')]
    public function test_switching_off_one_built_in_component_removes_only_its_endpoints(string $component, string $disabledPath, string $enabledPath): void
    {
        static::bootKernel(['bundleConfig' => ['enabled_components' => [$component => false]]]);
        $client = static::createClient();
        self::loginAsAdmin($client);

        self::requestJsonLd($client, 'POST', $disabledPath, []);
        self::assertResponseStatusCodeSame(404);

        self::requestJsonLd($client, 'POST', $enabledPath, []);
        self::assertResponseStatusCodeSame(422);

        $client->request('GET', '/docs.jsonld', ['headers' => ['accept' => 'application/ld+json']]);
        self::assertResponseStatusCodeSame(200);
    }

    public function test_a_stored_collection_does_not_break_a_write_once_the_collection_component_is_switched_off(): void
    {
        static::bootKernel(['bundleConfig' => ['enabled_components' => ['collection' => false]]]);
        $client = static::createClient();
        self::loginAsAdmin($client);
        $collection = new Collection();
        $collection->setResourceIri('/_/layouts');
        self::persistAndFlush($collection);

        self::requestJsonLd($client, 'POST', '/_/layouts', ['reference' => 'main', 'uiComponent' => 'CwaLayoutPrimary']);

        self::assertResponseStatusCodeSame(201);
    }
}
