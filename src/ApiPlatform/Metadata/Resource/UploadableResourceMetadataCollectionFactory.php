<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\ApiPlatform\Metadata\Resource;

use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\CollectionOperationInterface;
use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\HttpOperation;
use ApiPlatform\Metadata\Metadata;
use ApiPlatform\Metadata\Operation;
use ApiPlatform\Metadata\Operation\PathSegmentNameGeneratorInterface;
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
use JetBrains\PhpStorm\Pure;
use Silverback\ApiComponentsBundle\AttributeReader\UploadableAttributeReaderInterface;
use Silverback\ApiComponentsBundle\DataProvider\StateProvider\DownloadStateProvider;
use Silverback\ApiComponentsBundle\DataProvider\StateProvider\UploadStateProvider;

/**
 * @author Daniel West <daniel@silverback.is>
 */
class UploadableResourceMetadataCollectionFactory implements ResourceMetadataCollectionFactoryInterface
{
    private const array BINARY_SCHEMA = ['type' => 'string', 'format' => 'binary'];

    private ResourceMetadataCollectionFactoryInterface $decorated;
    private UploadableAttributeReaderInterface $uploadableFileManager;
    private PathSegmentNameGeneratorInterface $pathSegmentNameGenerator;

    public function __construct(ResourceMetadataCollectionFactoryInterface $decorated, UploadableAttributeReaderInterface $annotationReader, PathSegmentNameGeneratorInterface $pathSegmentNameGenerator)
    {
        $this->decorated = $decorated;
        $this->uploadableFileManager = $annotationReader;
        $this->pathSegmentNameGenerator = $pathSegmentNameGenerator;
    }

    public function create(string $resourceClass): ResourceMetadataCollection
    {
        $resourceMetadata = $this->decorated->create($resourceClass);
        if (!$this->uploadableFileManager->isConfigured($resourceClass)) {
            return $resourceMetadata;
        }

        $fields = $this->uploadableFileManager->getConfiguredProperties($resourceClass, false);
        $multipartProperties = [];
        foreach ($fields as $field => $configuration) {
            $multipartProperties[$field] = self::BINARY_SCHEMA;
        }

        /** @var ApiResource $resourceMetadatum */
        foreach ($resourceMetadata as $resourceMetadatum) {
            $resourceShortName = $resourceMetadatum->getShortName();
            $pathSegmentName = $this->pathSegmentNameGenerator->getSegmentName($resourceShortName);
            $operations = $resourceMetadatum->getOperations();
            if (!$operations) {
                continue;
            }
            $itemWriteOperation = self::findItemWriteOperation($operations);
            foreach ($operations as $operation) {
                if ($operation instanceof Post) {
                    $postUploadOperation = static::generatePostOperation($operation, $multipartProperties, $pathSegmentName);
                    $postUploadName = self::generateOperationName($postUploadOperation);
                    $operations->add($postUploadName, $postUploadOperation->withName($postUploadName));
                }
                if ($operation instanceof Get) {
                    if (null !== $itemWriteOperation) {
                        $uploadItemOperation = self::generateUploadItemOperation($operation, $itemWriteOperation, $multipartProperties, $pathSegmentName);
                        $uploadName = self::generateOperationName($uploadItemOperation);
                        $operations->add($uploadName, $uploadItemOperation->withName($uploadName));
                    }

                    $downloadItemOperation = self::generateDownloadItemOperation($operation, array_keys($multipartProperties), $pathSegmentName);
                    $downloadName = self::generateOperationName($downloadItemOperation);
                    $operations->add($downloadName, $downloadItemOperation->withName($downloadName));
                }
            }
        }

        return $resourceMetadata;
    }

    /**
     * @param iterable<Operation> $operations
     */
    private static function findItemWriteOperation(iterable $operations): ?HttpOperation
    {
        $put = null;
        foreach ($operations as $operation) {
            if ($operation instanceof Patch) {
                return $operation;
            }
            if (null === $put && $operation instanceof Put) {
                $put = $operation;
            }
        }

        return $put;
    }

    private static function withWriteSecurity(HttpOperation $operation, HttpOperation $writeOperation): HttpOperation
    {
        $secured = $operation
            ->withSecurity($writeOperation->getSecurity())
            ->withSecurityPostDenormalize($writeOperation->getSecurityPostDenormalize())
            ->withSecurityPostValidation($writeOperation->getSecurityPostValidation())
            ->withSecurityPostValidationMessage($writeOperation->getSecurityPostValidationMessage());
        foreach (['securityMessage' => $writeOperation->getSecurityMessage(), 'securityPostDenormalizeMessage' => $writeOperation->getSecurityPostDenormalizeMessage()] as $property => $message) {
            (new \ReflectionProperty(Metadata::class, $property))->setValue($secured, $message);
        }

        return $secured;
    }

    #[Pure]
    private static function generateOperationName(HttpOperation $operation): string
    {
        return \sprintf(
            '_api_%s_%s%s',
            $operation->getUriTemplate(),
            strtolower($operation->getMethod()),
            $operation instanceof CollectionOperationInterface ? '_collection' : ''
        );
    }

    private static function configurePostOperation(HttpOperation $postOperation, array $multipartProperties): HttpOperation
    {
        return $postOperation
            ->withExtraProperties([...$postOperation->getExtraProperties(), UploadStateProvider::OPERATION_EXTRA_PROPERTY => true])
            ->withDeserialize(false)
            ->withStateless(null)
            ->withOpenapi(self::openapi($postOperation, new OpenApiOperation(requestBody: new RequestBody(
                description: 'The files to upload, by field',
                content: new \ArrayObject(['multipart/form-data' => new MediaType(new \ArrayObject(['type' => 'object', 'properties' => $multipartProperties]))]),
                required: true,
            ))));
    }

    private static function openapi(HttpOperation $source, OpenApiOperation $openapi): bool|OpenApiOperation
    {
        $sourceOpenapi = $source->getOpenapi();
        if (false === $sourceOpenapi) {
            return false;
        }

        return $sourceOpenapi instanceof OpenApiOperation && null !== $sourceOpenapi->getTags() ? $openapi->withTags($sourceOpenapi->getTags()) : $openapi;
    }

    private static function generatePostOperation(Post $defaultOperation, array $multipartProperties, string $pathSegmentName): HttpOperation
    {
        $path = \sprintf('/%s/upload', $pathSegmentName);
        $newPost = $defaultOperation
            ->withUriTemplate($path)
            ->withShortName($defaultOperation->getShortName())
            ->withRoutePrefix($defaultOperation->getRoutePrefix() ?? '');

        return self::configurePostOperation($newPost, $multipartProperties);
    }

    private static function generateUploadItemOperation(Get $getOperation, HttpOperation $writeOperation, array $multipartProperties, string $pathSegmentName): HttpOperation
    {
        $path = \sprintf('/%s/{id}/upload', $pathSegmentName);
        $newUploadPost = self::withWriteSecurity($getOperation, $writeOperation)
            ->withUriTemplate($path)
            ->withMethod(HttpOperation::METHOD_POST)
            ->withShortName($getOperation->getShortName())
            ->withRoutePrefix($getOperation->getRoutePrefix() ?? '');

        return self::configurePostOperation($newUploadPost, $multipartProperties);
    }

    /**
     * @param list<string> $fields
     */
    private static function generateDownloadItemOperation(Get $getOperation, array $fields, string $pathSegmentName): HttpOperation
    {
        $downloadPath = \sprintf('/%s/{id}/download/{property}', $pathSegmentName);

        return $getOperation
            ->withUriTemplate($downloadPath)
            ->withStateless(null)
            ->withExtraProperties([...$getOperation->getExtraProperties(), DownloadStateProvider::OPERATION_EXTRA_PROPERTY => true])
            ->withSerialize(false)
            ->withOpenapi(self::openapi($getOperation, new OpenApiOperation(
                responses: [
                    200 => new Response('The stored file', new \ArrayObject(['*/*' => new MediaType(new \ArrayObject(self::BINARY_SCHEMA))])),
                    404 => new Response('Not found'),
                ],
                parameters: [new Parameter('property', 'path', 'The uploadable field', true, schema: ['type' => 'string', 'enum' => $fields])],
            )))
            ->withShortName($getOperation->getShortName())
            ->withRoutePrefix($getOperation->getRoutePrefix() ?? '');
    }
}
