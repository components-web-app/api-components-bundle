<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Tests\ApiPlatform\Metadata\Resource;

use ApiPlatform\Doctrine\Orm\State\Options;
use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\GetCollection;
use ApiPlatform\Metadata\HttpOperation;
use ApiPlatform\Metadata\NotExposed;
use ApiPlatform\Metadata\Operation;
use ApiPlatform\Metadata\Operation\PathSegmentNameGeneratorInterface;
use ApiPlatform\Metadata\Operations;
use ApiPlatform\Metadata\Patch;
use ApiPlatform\Metadata\Post;
use ApiPlatform\Metadata\Put;
use ApiPlatform\Metadata\Resource\Factory\ResourceMetadataCollectionFactoryInterface;
use ApiPlatform\Metadata\Resource\ResourceMetadataCollection;
use ApiPlatform\OpenApi\Model\MediaType;
use ApiPlatform\OpenApi\Model\Operation as OpenApiOperation;
use ApiPlatform\OpenApi\Model\Parameter;
use ApiPlatform\OpenApi\Model\RequestBody;
use ApiPlatform\OpenApi\Model\Response;
use PHPUnit\Framework\TestCase;
use Silverback\ApiComponentsBundle\Annotation\UploadableField;
use Silverback\ApiComponentsBundle\ApiPlatform\Metadata\Resource\ComponentResourceMetadataFactory;
use Silverback\ApiComponentsBundle\ApiPlatform\Metadata\Resource\ContentWriteSecurityResourceMetadataCollectionFactory;
use Silverback\ApiComponentsBundle\ApiPlatform\Metadata\Resource\UploadableResourceMetadataCollectionFactory;
use Silverback\ApiComponentsBundle\ApiPlatform\Metadata\Resource\UserResourceMetadataCollectionFactory;
use Silverback\ApiComponentsBundle\AttributeReader\UploadableAttributeReaderInterface;
use Silverback\ApiComponentsBundle\DataProcessor\StateProcessor\ComponentMoveStateProcessor;
use Silverback\ApiComponentsBundle\DataProvider\StateProvider\ComponentUsageStateProvider;
use Silverback\ApiComponentsBundle\DataProvider\StateProvider\DownloadStateProvider;
use Silverback\ApiComponentsBundle\DataProvider\StateProvider\UploadStateProvider;
use Silverback\ApiComponentsBundle\Metadata\ComponentUsageMetadata;
use Silverback\ApiComponentsBundle\Model\Component\ComponentMove;
use Silverback\ApiComponentsBundle\Tests\Functional\TestBundle\Entity\DummyComponent;
use Silverback\ApiComponentsBundle\Tests\Functional\TestBundle\Entity\DummyUploadable;
use Silverback\ApiComponentsBundle\Tests\Functional\TestBundle\Entity\User;

class StateOperationMetadataTest extends TestCase
{
    public function test_the_usage_operation_is_an_admin_get_of_the_usage_marked_for_its_provider(): void
    {
        $segments = $this->createStub(PathSegmentNameGeneratorInterface::class);
        $segments->method('getSegmentName')->willReturn('dummy_components');
        $factory = new ComponentResourceMetadataFactory($this->decorated(DummyComponent::class, 'DummyComponent'), $segments);

        $operation = $factory->create(DummyComponent::class)->getOperation('_api_/dummy_components/{id}/usage_get_usage');

        self::assertSame('_api_/dummy_components/{id}/usage_get_usage', $operation->getName());
        self::assertSame('/dummy_components/{id}/usage', $operation->getUriTemplate());
        self::assertSame(['public' => false, 'no_store' => true], $operation->getCacheHeaders());
        self::assertSame('main_controller', $operation->getController());
        self::assertSame("is_granted('ROLE_CMS_ADMIN')", $operation->getSecurity());
        self::assertInstanceOf(Get::class, $operation);
        self::assertSame(['id'], $operation->getUriVariables());
        self::assertSame([ComponentUsageStateProvider::OPERATION_EXTRA_PROPERTY => true, ContentWriteSecurityResourceMetadataCollectionFactory::DRAFT_PERMISSION_EXTRA_PROPERTY => true], $operation->getExtraProperties());
        self::assertSame(['class' => ComponentUsageMetadata::class], $operation->getOutput());
        self::assertSame(['groups' => ['AbstractComponent:cwa_resource:read']], $operation->getNormalizationContext());
        self::assertNull($operation->getOpenapi());
    }

    public function test_the_move_operation_is_a_post_of_a_move_under_the_components_iri_through_the_main_controller(): void
    {
        $segments = $this->createStub(PathSegmentNameGeneratorInterface::class);
        $segments->method('getSegmentName')->willReturn('dummy_components');
        $factory = new ComponentResourceMetadataFactory($this->decorated(DummyComponent::class, 'DummyComponent'), $segments);

        $operation = $factory->create(DummyComponent::class)->getOperation('_api_/dummy_components/{id}/move_post_move');

        self::assertInstanceOf(HttpOperation::class, $operation);
        self::assertSame('_api_/dummy_components/{id}/move_post_move', $operation->getName());
        self::assertSame('/dummy_components/{id}/move', $operation->getUriTemplate());
        self::assertSame('POST', $operation->getMethod());
        self::assertSame(200, $operation->getStatus());
        self::assertSame(['id'], $operation->getUriVariables());
        self::assertSame('main_controller', $operation->getController());
        self::assertTrue($operation->canRead());
        self::assertTrue($operation->canDeserialize());
        self::assertTrue($operation->canValidate());
        self::assertTrue($operation->canWrite());
        self::assertSame(ComponentMove::class, $operation->getInput()['class'] ?? null);
        self::assertSame(ComponentMove::class, $operation->getOutput()['class'] ?? null);
        self::assertSame(['groups' => ['ComponentMove:read'], 'skip_null_values' => false], $operation->getNormalizationContext());
        self::assertSame(['groups' => ['ComponentMove:write'], 'api_assign_object_to_populate' => false], $operation->getDenormalizationContext());
        self::assertSame(ComponentMoveStateProcessor::class, $operation->getProcessor());
    }

    public function test_the_usage_and_move_operations_do_not_depend_on_the_order_or_the_options_of_the_components_own_operations(): void
    {
        $patch = new Patch(uriTemplate: '/items/{id}', uriVariables: ['patched'], shortName: 'DummyComponent', class: DummyComponent::class, security: 'patch', name: 'item_patch', provider: 'patch_provider');
        $get = new Get(
            uriTemplate: '/items/{id}',
            inputFormats: ['in' => ['application/in']],
            outputFormats: ['out' => ['application/out']],
            uriVariables: ['id'],
            routePrefix: '/prefix',
            requirements: ['id' => '.+'],
            stateless: true,
            host: 'example.com',
            schemes: ['https'],
            condition: 'condition',
            controller: 'main_controller',
            exceptionToStatus: ['Exception' => 400],
            shortName: 'DummyComponent',
            class: DummyComponent::class,
            security: 'get',
            securityMessage: 'get message',
            securityPostDenormalize: 'get denormalize',
            validationContext: ['groups' => ['get']],
            messenger: true,
            name: 'item_get',
            provider: 'get_provider',
            stateOptions: $stateOptions = new Options(entityClass: DummyComponent::class),
            extraProperties: [ContentWriteSecurityResourceMetadataCollectionFactory::OPT_OUT_EXTRA_PROPERTY => false],
        );

        $metadata = $this->componentFactory([new GetCollection(name: 'collection', class: DummyComponent::class), $patch, $get])->create(DummyComponent::class);
        $usage = $metadata->getOperation('_api_/items/{id}/usage_get_usage');
        $move = $metadata->getOperation('_api_/items/{id}/move_post_move');

        self::assertInstanceOf(Get::class, $usage);
        self::assertSame('GET', $usage->getMethod());
        self::assertInstanceOf(Post::class, $move);
        foreach ([$usage, $move] as $operation) {
            self::assertSame(['out' => ['application/out']], $operation->getOutputFormats());
            self::assertSame(['id'], $operation->getUriVariables());
            self::assertSame('/prefix', $operation->getRoutePrefix());
            self::assertSame(['id' => '.+'], $operation->getRequirements());
            self::assertTrue($operation->getStateless());
            self::assertSame('example.com', $operation->getHost());
            self::assertSame(['https'], $operation->getSchemes());
            self::assertSame('condition', $operation->getCondition());
            self::assertSame('main_controller', $operation->getController());
            self::assertSame(['Exception' => 400], $operation->getExceptionToStatus());
            self::assertSame('DummyComponent', $operation->getShortName());
            self::assertSame(DummyComponent::class, $operation->getClass());
            self::assertSame('get_provider', $operation->getProvider());
            self::assertSame($stateOptions, $operation->getStateOptions());
            self::assertNull($operation->getSecurityPostDenormalize());
            self::assertNull($operation->getValidationContext());
            self::assertNull($operation->getMessenger());
        }
        self::assertSame(['in' => ['application/in']], $move->getInputFormats());
        self::assertSame('get', $move->getSecurity());
        self::assertSame('get message', $move->getSecurityMessage());
        self::assertSame(['resource' => 1, ComponentMoveStateProcessor::OPERATION_EXTRA_PROPERTY => true], $move->getExtraProperties());
        self::assertSame(['resource' => 1, ComponentUsageStateProvider::OPERATION_EXTRA_PROPERTY => true, ContentWriteSecurityResourceMetadataCollectionFactory::DRAFT_PERMISSION_EXTRA_PROPERTY => true], $usage->getExtraProperties());
    }

    public function test_a_component_with_no_get_takes_its_usage_and_move_from_its_first_item_operation(): void
    {
        $metadata = $this->componentFactory([
            new Patch(uriTemplate: '/items/{id}', uriVariables: ['id'], class: DummyComponent::class, name: 'item_patch', provider: 'first'),
            new Put(uriTemplate: '/items/{id}', uriVariables: ['id'], class: DummyComponent::class, name: 'item_put', provider: 'second'),
        ])->create(DummyComponent::class);

        self::assertInstanceOf(Get::class, $metadata->getOperation('_api_/items/{id}/usage_get_usage'));
        self::assertSame('first', $metadata->getOperation('_api_/items/{id}/usage_get_usage')->getProvider());
        self::assertSame('first', $metadata->getOperation('_api_/items/{id}/move_post_move')->getProvider());
    }

    public function test_the_usage_never_comes_before_the_operation_a_components_iri_is_made_from(): void
    {
        $withGet = $this->componentFactory([
            new Get(uriTemplate: '/items/{id}', uriVariables: ['id'], class: DummyComponent::class, priority: 3, name: 'item_get'),
            new Patch(uriTemplate: '/items/{id}', uriVariables: ['id'], class: DummyComponent::class, priority: 7, name: 'item_patch'),
        ])->create(DummyComponent::class);
        $withoutGet = $this->componentFactory([
            new Patch(uriTemplate: '/items/{id}', uriVariables: ['id'], class: DummyComponent::class, priority: 2, name: 'item_patch'),
            new NotExposed(uriTemplate: '/items/{id}', uriVariables: ['id'], class: DummyComponent::class, priority: 5, name: 'not_exposed'),
        ])->create(DummyComponent::class);
        $generated = ['_api_/items/{id}/usage_get_usage', '_api_/items/{id}/move_post_move'];

        self::assertSame(['item_get', 'item_patch', ...$generated], array_keys(iterator_to_array($withGet[0]->getOperations()?->sort() ?? [])));
        self::assertSame(['item_patch', 'not_exposed', ...$generated], array_keys(iterator_to_array($withoutGet[0]->getOperations()?->sort() ?? [])));
    }

    public function test_a_component_with_no_item_operation_gets_no_usage_or_move_operation(): void
    {
        $metadata = $this->componentFactory([new GetCollection(class: DummyComponent::class, name: 'collection')])->create(DummyComponent::class);

        self::assertSame(['collection'], array_keys(iterator_to_array($metadata[0]->getOperations() ?? [])));
    }

    public function test_operations_generated_from_an_undocumented_operation_are_undocumented(): void
    {
        $component = $this->componentFactory([new Get(uriTemplate: '/items/{id}', uriVariables: ['id'], openapi: false, class: DummyComponent::class, name: 'item_get')])->create(DummyComponent::class);
        $uploadable = $this->uploadableFactory([
            self::securedGet()->withOpenapi(false),
            new Post(uriTemplate: '/items', openapi: false, shortName: 'DummyUploadable', class: DummyUploadable::class, name: 'collection_post'),
            new Patch(uriTemplate: '/items/{id}', shortName: 'DummyUploadable', class: DummyUploadable::class, name: 'item_patch'),
        ])->create(DummyUploadable::class);

        self::assertFalse($component->getOperation('_api_/items/{id}/usage_get_usage')->getOpenapi());
        self::assertFalse($component->getOperation('_api_/items/{id}/move_post_move')->getOpenapi());
        self::assertFalse($uploadable->getOperation('_api_/items/upload_post')->getOpenapi());
        self::assertFalse($uploadable->getOperation(self::UPLOAD)->getOpenapi());
        self::assertFalse($uploadable->getOperation(self::DOWNLOAD)->getOpenapi());
    }

    public function test_the_upload_and_download_operations_document_the_files_they_take_and_return(): void
    {
        $metadata = $this->uploadableFactory([
            self::securedGet()->withOpenapi(new OpenApiOperation(operationId: 'getItem', tags: ['Files'])),
            new Post(uriTemplate: '/items', shortName: 'DummyUploadable', class: DummyUploadable::class, name: 'collection_post'),
            new Patch(uriTemplate: '/items/{id}', shortName: 'DummyUploadable', class: DummyUploadable::class, name: 'item_patch'),
        ], ['image' => new UploadableField(adapter: 'local'), 'file' => new UploadableField(adapter: 'local')])->create(DummyUploadable::class);
        $binary = ['type' => 'string', 'format' => 'binary'];
        $body = new RequestBody('The files to upload, by field', new \ArrayObject(['multipart/form-data' => new MediaType(new \ArrayObject(['type' => 'object', 'properties' => ['image' => $binary, 'file' => $binary]]))]), true);

        self::assertSame('_api_/items/upload_post', $metadata->getOperation('_api_/items/upload_post')->getName());
        self::assertEquals(new OpenApiOperation(requestBody: $body), $metadata->getOperation('_api_/items/upload_post')->getOpenapi());
        self::assertEquals(new OpenApiOperation(tags: ['Files'], requestBody: $body), $metadata->getOperation(self::UPLOAD)->getOpenapi());
        self::assertEquals(new OpenApiOperation(
            tags: ['Files'],
            responses: [200 => new Response('The stored file', new \ArrayObject(['*/*' => new MediaType(new \ArrayObject($binary))])), 404 => new Response('Not found')],
            parameters: [new Parameter('property', 'path', 'The uploadable field', true, schema: ['type' => 'string', 'enum' => ['image', 'file']])],
        ), $metadata->getOperation(self::DOWNLOAD)->getOpenapi());
    }

    public function test_a_resource_that_is_not_a_component_gets_no_move_operation(): void
    {
        $segments = $this->createStub(PathSegmentNameGeneratorInterface::class);
        $segments->method('getSegmentName')->willReturn('users');
        $factory = new ComponentResourceMetadataFactory($this->decorated(User::class, 'User'), $segments);

        self::assertSame(['item_get'], array_keys(iterator_to_array($factory->create(User::class)[0]->getOperations() ?? [])));
    }

    public function test_the_me_operation_keeps_the_controller_of_the_get_operation_it_is_made_from(): void
    {
        $factory = new UserResourceMetadataCollectionFactory($this->decorated(User::class, 'User'));

        $operation = $factory->create(User::class)->getOperation('_api_me');

        self::assertSame('_api_me', $operation->getName());
        self::assertTrue(UserResourceMetadataCollectionFactory::isMeOperation($operation));
        self::assertFalse(UserResourceMetadataCollectionFactory::isMeOperation($factory->create(User::class)->getOperation('item_get')));
        self::assertFalse(UserResourceMetadataCollectionFactory::isMeOperation(null));
        self::assertSame(['jsonld' => ['application/ld+json']], $operation->getOutputFormats());
        self::assertSame('main_controller', $operation->getController());
    }

    public function test_a_user_put_merges_into_the_stored_user_instead_of_replacing_it(): void
    {
        $get = new Get(uriTemplate: '/items/{id}', uriVariables: ['id'], shortName: 'User', class: User::class, name: 'item_get', extraProperties: ['kept' => 1]);
        $put = new Put(uriTemplate: '/items/{id}', uriVariables: ['id'], shortName: 'User', class: User::class, name: 'item_put', extraProperties: ['kept' => 1, 'standard_put' => true]);
        $decorated = $this->createStub(ResourceMetadataCollectionFactoryInterface::class);
        $decorated->method('create')->willReturn(new ResourceMetadataCollection(User::class, [
            (new ApiResource(shortName: 'User', class: User::class))->withOperations(new Operations(['item_get' => $get, 'item_put' => $put])),
        ]));
        $factory = new UserResourceMetadataCollectionFactory($decorated);

        $metadata = $factory->create(User::class);

        self::assertSame(['kept' => 1, 'standard_put' => false], $metadata->getOperation('item_put')->getExtraProperties());
        self::assertSame(['kept' => 1], $metadata->getOperation('item_get')->getExtraProperties());
    }

    public function test_a_put_on_a_resource_that_is_not_a_user_is_left_alone(): void
    {
        $put = new Put(uriTemplate: '/items/{id}', uriVariables: ['id'], shortName: 'DummyComponent', class: DummyComponent::class, name: 'item_put', extraProperties: ['standard_put' => true]);
        $decorated = $this->createStub(ResourceMetadataCollectionFactoryInterface::class);
        $decorated->method('create')->willReturn(new ResourceMetadataCollection(DummyComponent::class, [
            (new ApiResource(shortName: 'DummyComponent', class: DummyComponent::class))->withOperations(new Operations(['item_put' => $put])),
        ]));
        $factory = new UserResourceMetadataCollectionFactory($decorated);

        self::assertSame(['standard_put' => true], $factory->create(DummyComponent::class)->getOperation('item_put')->getExtraProperties());
    }

    public function test_the_upload_and_download_operations_are_marked_for_their_providers_and_keep_the_main_controller(): void
    {
        $reader = $this->createStub(UploadableAttributeReaderInterface::class);
        $reader->method('isConfigured')->willReturn(true);
        $reader->method('getConfiguredProperties')->willReturn([]);
        $segments = $this->createStub(PathSegmentNameGeneratorInterface::class);
        $segments->method('getSegmentName')->willReturn('dummy_uploadables');
        $factory = new UploadableResourceMetadataCollectionFactory($this->decorated(DummyUploadable::class, 'DummyUploadable', ['kept' => 1], [new Patch(uriTemplate: '/items/{id}', shortName: 'DummyUploadable', class: DummyUploadable::class, name: 'item_patch')]), $reader, $segments);

        $metadata = $factory->create(DummyUploadable::class);
        $upload = $metadata->getOperation('_api_/dummy_uploadables/{id}/upload_post');
        $download = $metadata->getOperation('_api_/dummy_uploadables/{id}/download/{property}_get');

        self::assertSame(['kept' => 1, UploadStateProvider::OPERATION_EXTRA_PROPERTY => true], $upload->getExtraProperties());
        self::assertSame(['kept' => 1, DownloadStateProvider::OPERATION_EXTRA_PROPERTY => true], $download->getExtraProperties());
        self::assertSame('main_controller', $upload->getController());
        self::assertSame('main_controller', $download->getController());
        self::assertFalse($upload->canDeserialize());
        self::assertFalse($download->canSerialize());
    }

    public function test_the_upload_operation_takes_every_security_of_the_patch_operation_and_the_download_keeps_the_gets(): void
    {
        $metadata = $this->uploadableFactory([
            self::securedGet(),
            new Put(uriTemplate: '/items/{id}', shortName: 'DummyUploadable', class: DummyUploadable::class, name: 'item_put', security: 'put', securityMessage: 'put message'),
            new Patch(uriTemplate: '/items/{id}', shortName: 'DummyUploadable', class: DummyUploadable::class, name: 'item_patch', security: 'patch', securityMessage: 'patch message', securityPostDenormalize: 'patch denormalize', securityPostDenormalizeMessage: 'patch denormalize message', securityPostValidation: 'patch validation', securityPostValidationMessage: 'patch validation message'),
        ])->create(DummyUploadable::class);

        self::assertSame(['patch', 'patch message', 'patch denormalize', 'patch denormalize message', 'patch validation', 'patch validation message'], self::securityOf($metadata->getOperation(self::UPLOAD)));
        self::assertSame(['get', 'get message', 'get denormalize', 'get denormalize message', 'get validation', 'get validation message'], self::securityOf($metadata->getOperation(self::DOWNLOAD)));
        self::assertSame('/items/{id}/upload', $metadata->getOperation(self::UPLOAD)->getUriTemplate());
        self::assertSame('POST', $metadata->getOperation(self::UPLOAD)->getMethod());
    }

    public function test_the_upload_operation_takes_the_put_operations_security_when_there_is_no_patch(): void
    {
        $metadata = $this->uploadableFactory([
            self::securedGet(),
            new Put(uriTemplate: '/items/{id}', shortName: 'DummyUploadable', class: DummyUploadable::class, name: 'item_put', security: 'put', securityMessage: 'put message'),
            new Put(uriTemplate: '/other/{id}', shortName: 'DummyUploadable', class: DummyUploadable::class, name: 'other_put', security: 'other put'),
        ])->create(DummyUploadable::class);

        self::assertSame(['put', 'put message', null, null, null, null], self::securityOf($metadata->getOperation(self::UPLOAD)));
    }

    public function test_a_resource_with_no_patch_or_put_gets_no_item_upload_operation_but_keeps_its_download(): void
    {
        $metadata = $this->uploadableFactory([self::securedGet()])->create(DummyUploadable::class);

        self::assertSame(['item_get', self::DOWNLOAD], array_keys(iterator_to_array($metadata[0]->getOperations() ?? [])));
    }

    private const string UPLOAD = '_api_/items/{id}/upload_post';

    private const string DOWNLOAD = '_api_/items/{id}/download/{property}_get';

    private static function securedGet(): Get
    {
        return new Get(uriTemplate: '/items/{id}', uriVariables: ['id'], shortName: 'DummyUploadable', class: DummyUploadable::class, name: 'item_get', security: 'get', securityMessage: 'get message', securityPostDenormalize: 'get denormalize', securityPostDenormalizeMessage: 'get denormalize message', securityPostValidation: 'get validation', securityPostValidationMessage: 'get validation message');
    }

    /**
     * @return list<string|\Stringable|null>
     */
    private static function securityOf(Operation $operation): array
    {
        return [
            $operation->getSecurity(),
            $operation->getSecurityMessage(),
            $operation->getSecurityPostDenormalize(),
            $operation->getSecurityPostDenormalizeMessage(),
            $operation->getSecurityPostValidation(),
            $operation->getSecurityPostValidationMessage(),
        ];
    }

    /**
     * @param list<HttpOperation> $operations
     */
    private function componentFactory(array $operations): ComponentResourceMetadataFactory
    {
        $segments = $this->createStub(PathSegmentNameGeneratorInterface::class);
        $segments->method('getSegmentName')->willReturn('items');
        $named = [];
        foreach ($operations as $operation) {
            $named[(string) $operation->getName()] = $operation;
        }
        $decorated = $this->createStub(ResourceMetadataCollectionFactoryInterface::class);
        $decorated->method('create')->willReturnCallback(static fn (): ResourceMetadataCollection => new ResourceMetadataCollection(DummyComponent::class, [
            (new ApiResource(shortName: 'DummyComponent', class: DummyComponent::class, extraProperties: ['resource' => 1]))->withOperations(new Operations($named)),
        ]));

        return new ComponentResourceMetadataFactory($decorated, $segments);
    }

    /**
     * @param list<HttpOperation>            $operations
     * @param array<string, UploadableField> $fields
     */
    private function uploadableFactory(array $operations, array $fields = []): UploadableResourceMetadataCollectionFactory
    {
        $reader = $this->createStub(UploadableAttributeReaderInterface::class);
        $reader->method('isConfigured')->willReturn(true);
        $reader->method('getConfiguredProperties')->willReturn($fields);
        $segments = $this->createStub(PathSegmentNameGeneratorInterface::class);
        $segments->method('getSegmentName')->willReturn('items');
        $decorated = $this->createStub(ResourceMetadataCollectionFactoryInterface::class);
        $named = [];
        foreach ($operations as $operation) {
            $named[(string) $operation->getName()] = $operation;
        }
        $decorated->method('create')->willReturn(new ResourceMetadataCollection(DummyUploadable::class, [
            (new ApiResource(shortName: 'DummyUploadable', class: DummyUploadable::class))->withOperations(new Operations($named)),
        ]));

        return new UploadableResourceMetadataCollectionFactory($decorated, $reader, $segments);
    }

    /**
     * @param array<string, mixed> $extraProperties
     * @param list<HttpOperation>  $otherOperations
     */
    private function decorated(string $class, string $shortName, array $extraProperties = [], array $otherOperations = []): ResourceMetadataCollectionFactoryInterface
    {
        $get = new Get(uriTemplate: '/items/{id}', uriVariables: ['id'], shortName: $shortName, class: $class, name: 'item_get', controller: 'main_controller', outputFormats: ['jsonld' => ['application/ld+json']], extraProperties: $extraProperties);
        $operations = ['item_get' => $get];
        foreach ($otherOperations as $operation) {
            $operations[(string) $operation->getName()] = $operation;
        }
        $decorated = $this->createStub(ResourceMetadataCollectionFactoryInterface::class);
        $decorated->method('create')->willReturn(new ResourceMetadataCollection($class, [
            (new ApiResource(shortName: $shortName, class: $class))->withOperations(new Operations($operations)),
        ]));

        return $decorated;
    }
}
