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

use Composer\InstalledVersions;
use PHPUnit\Framework\Attributes\DataProvider;
use Silverback\ApiComponentsBundle\DataProvider\StateProvider\BundleVersionStateProvider;
use Silverback\ApiComponentsBundle\Tests\Functional\FunctionalTestCase;
use Silverback\ApiComponentsBundle\Tests\Functional\Trait\ApiRequestTrait;
use Silverback\ApiComponentsBundle\Tests\Functional\Trait\AuthenticationTrait;

final class BundleVersionTest extends FunctionalTestCase
{
    use ApiRequestTrait;
    use AuthenticationTrait;

    public function test_a_cms_admin_reads_the_installed_version_and_no_cache_stores_it(): void
    {
        $client = static::createClient();
        self::loginWithRoles($client, ['ROLE_CMS_ADMIN']);

        $response = self::requestJsonLd($client, 'GET', '/_/version');

        self::assertResponseStatusCodeSame(200);
        self::assertResponseHeaderSame('content-type', 'application/ld+json');
        self::assertResponseHeaderSame('cache-control', 'no-store, private');
        $body = $response->toArray();
        self::assertSame(['@context', '@id', '@type', 'version', 'reference'], array_keys($body));
        self::assertSame('/_/version', $body['@id']);
        self::assertSame(InstalledVersions::getPrettyVersion(BundleVersionStateProvider::PACKAGE), $body['version']);
        self::assertSame(InstalledVersions::getReference(BundleVersionStateProvider::PACKAGE) ?: null, $body['reference']);
    }

    public function test_the_reference_is_null_when_composer_knows_none(): void
    {
        $client = static::createClient();
        self::loginAsAdmin($client);
        static::getContainer()->set(BundleVersionStateProvider::class, new BundleVersionStateProvider('api-platform/metadata'));

        $body = self::requestJsonLd($client, 'GET', '/_/version')->toArray();

        self::assertArrayHasKey('reference', $body);
        self::assertNull($body['reference']);
    }

    public function test_an_anonymous_caller_cannot_read_the_version(): void
    {
        self::requestJsonLd(static::createClient(), 'GET', '/_/version');

        self::assertResponseStatusCodeSame(401);
    }

    public function test_a_user_who_is_not_a_cms_admin_cannot_read_the_version(): void
    {
        $client = static::createClient();
        self::loginAsUser($client);

        self::requestJsonLd($client, 'GET', '/_/version');

        self::assertResponseStatusCodeSame(403);
    }

    #[DataProvider('publicDocuments')]
    public function test_no_public_document_names_the_installed_version(string $path, string $accept): void
    {
        $response = static::createClient()->request('GET', $path, ['headers' => ['accept' => $accept]]);

        self::assertResponseStatusCodeSame(200);
        $public = $response->getContent() . json_encode($response->getHeaders());
        self::assertStringNotContainsString('1.0.0 (', $public);
        $reference = InstalledVersions::getReference(BundleVersionStateProvider::PACKAGE);
        if ($reference) {
            self::assertStringNotContainsString($reference, $public);
        }
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function publicDocuments(): iterable
    {
        yield 'the Hydra documentation' => ['/docs.jsonld', 'application/ld+json'];
        yield 'the OpenAPI document' => ['/docs.jsonopenapi', 'application/vnd.openapi+json'];
        yield 'the JSON documentation' => ['/docs.json', 'application/json'];
        yield 'the entrypoint' => ['/', 'application/ld+json'];
        yield 'the health check' => ['/_/health', 'application/json'];
        yield 'the liveness check' => ['/_/health/live', 'application/json'];
    }
}
