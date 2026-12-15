<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Tests\Functional\Page;

use PHPUnit\Framework\Attributes\DataProvider;
use Silverback\ApiComponentsBundle\Tests\Functional\FunctionalTestCase;
use Silverback\ApiComponentsBundle\Tests\Functional\Trait\JsonTrait;

final class OpenapiCompatibilityTest extends FunctionalTestCase
{
    use JsonTrait;

    public function test_i_can_view_the_swagger_api_docs(): void
    {
        static::createClient()->request('GET', '/', ['headers' => ['accept' => 'text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8']]);

        self::assertResponseStatusCodeSame(200);
    }

    public function test_concrete_component_endpoints_are_included_in_the_openapi_paths(): void
    {
        static::createClient()->request('GET', '/docs.json', ['headers' => ['accept' => 'application/json']]);

        self::assertResponseStatusCodeSame(200);
        self::assertArrayHasKey('/component/dummy_components', self::jsonNode('paths'));
        self::assertArrayHasKey('get', self::jsonNode('paths')['/component/dummy_components']);
    }

    #[DataProvider('removedPaths')]
    public function test_the_paths_of_abstract_and_internal_resources_are_left_out_of_the_openapi_documentation(string $path): void
    {
        static::createClient()->request('GET', '/docs.json', ['headers' => ['accept' => 'application/json']]);

        self::assertResponseStatusCodeSame(200);
        self::assertArrayNotHasKey($path, self::jsonNode('paths'));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function removedPaths(): iterable
    {
        yield 'an abstract component' => ['/_/abstract_components/{id}'];
        yield 'the usage of an abstract component' => ['/_/abstract_components/{id}/usage'];
        yield 'the move of an abstract component' => ['/_/abstract_components/{id}/move'];
        yield 'abstract page data' => ['/_/abstract_page_datas/{id}'];
        yield 'a media object' => ['/_/media_objects/{id}'];
    }

    public function test_the_documented_version_is_the_applications_own(): void
    {
        $version = static::createClient()->getContainer()->getParameter('api_platform.version');

        self::assertSame($version, self::openApiDocument()['info']['version']);
    }

    public function test_every_path_has_an_operation_and_every_schema_reference_resolves(): void
    {
        $document = self::openApiDocument();

        self::assertSame([], array_keys(array_filter($document['paths'], static fn (array $path): bool => [] === $path)));
        preg_match_all('~"\$ref":"#/components/schemas/([^"]+)"~', (string) json_encode($document, \JSON_UNESCAPED_SLASHES), $references);
        self::assertSame([], array_values(array_diff(array_unique($references[1]), array_keys($document['components']['schemas']))));
    }

    public function test_a_components_usage_is_documented_as_the_usage(): void
    {
        $document = self::openApiDocument();
        $reference = $document['paths']['/component/dummy_components/{id}/usage']['get']['responses'][200]['content']['application/ld+json']['schema']['$ref'];

        self::assertStringStartsWith('#/components/schemas/DummyComponent.ComponentUsageMetadata.', $reference);
        $schema = $document['components']['schemas'][substr($reference, \strlen('#/components/schemas/'))];
        self::assertSame(['positionCount', 'pageDataCount', 'componentCount', 'locations', 'total'], array_keys($schema['allOf'][1]['properties']));
    }

    public function test_a_download_is_documented_as_a_file_of_one_of_the_resources_uploadable_fields(): void
    {
        $download = self::openApiDocument()['paths']['/dummy_uploadables/{id}/download/{property}']['get'];

        self::assertSame(['*/*' => ['schema' => ['type' => 'string', 'format' => 'binary']]], $download['responses'][200]['content']);
        self::assertSame(['property', 'id'], array_column($download['parameters'], 'name'));
        self::assertSame(['path', 'path'], array_column($download['parameters'], 'in'));
        self::assertSame(['type' => 'string', 'enum' => ['file']], $download['parameters'][0]['schema']);
    }

    public function test_uploads_are_documented_as_multipart_files_beside_the_json_create(): void
    {
        $paths = self::openApiDocument()['paths'];
        $multipart = ['multipart/form-data' => ['schema' => ['type' => 'object', 'properties' => ['file' => ['type' => 'string', 'format' => 'binary']]]]];

        self::assertSame($multipart, $paths['/dummy_uploadables/upload']['post']['requestBody']['content']);
        self::assertSame($multipart, $paths['/dummy_uploadables/{id}/upload']['post']['requestBody']['content']);
        self::assertArrayHasKey('application/ld+json', $paths['/dummy_uploadables']['post']['requestBody']['content']);
    }

    public function test_me_is_documented_as_the_user(): void
    {
        $paths = self::openApiDocument()['paths'];

        self::assertNotEmpty($paths['/me']['get']['responses'][200]['content']['application/ld+json']['schema']['$ref']);
        self::assertSame($paths['/users/{id}']['get']['responses'][200]['content'], $paths['/me']['get']['responses'][200]['content']);
    }

    public function test_the_endpoints_that_read_their_own_body_document_it(): void
    {
        $document = self::openApiDocument();
        $paths = $document['paths'];
        $realtime = $paths['/_/realtime']['post']['requestBody'];

        self::assertArrayNotHasKey('requestBody', $paths['/_/http_cache/flush']['post']);
        self::assertTrue($realtime['required']);
        self::assertSame(['clientId', 'event', 'iri', 'data'], array_keys($realtime['content']['application/json']['schema']['properties']));
        self::assertSame(['clientId', 'event'], $realtime['content']['application/json']['schema']['required']);
    }

    public function test_the_scoped_purge_documents_its_input(): void
    {
        $document = self::openApiDocument();
        $purge = $document['paths']['/_/http_cache/purge']['post']['requestBody'];

        self::assertTrue($purge['required']);
        $reference = $purge['content']['application/json']['schema']['$ref'];
        $schema = $document['components']['schemas'][substr($reference, \strlen('#/components/schemas/'))];
        self::assertSame(['paths', 'tags'], array_keys($schema['properties']));
    }

    /**
     * @return array<string, mixed>
     */
    private static function openApiDocument(): array
    {
        return static::createClient()->request('GET', '/docs.jsonopenapi', ['headers' => ['accept' => 'application/vnd.openapi+json']])->toArray();
    }
}
