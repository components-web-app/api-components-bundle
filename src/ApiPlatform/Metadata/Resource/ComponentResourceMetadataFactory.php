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
use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\HttpOperation;
use ApiPlatform\Metadata\Operation\PathSegmentNameGeneratorInterface;
use ApiPlatform\Metadata\Post;
use ApiPlatform\Metadata\Resource\Factory\ResourceMetadataCollectionFactoryInterface;
use ApiPlatform\Metadata\Resource\ResourceMetadataCollection;
use ApiPlatform\State\SerializerContextBuilderInterface;
use Silverback\ApiComponentsBundle\DataProcessor\StateProcessor\ComponentMoveStateProcessor;
use Silverback\ApiComponentsBundle\DataProvider\StateProvider\ComponentUsageStateProvider;
use Silverback\ApiComponentsBundle\Entity\Core\ComponentInterface;
use Silverback\ApiComponentsBundle\Metadata\ComponentUsageMetadata;
use Silverback\ApiComponentsBundle\Model\Component\ComponentMove;
use Silverback\ApiComponentsBundle\Security\AdminRoles;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Serializer\Normalizer\AbstractObjectNormalizer;

/**
 * @author Daniel West <daniel@silverback.is>
 */
class ComponentResourceMetadataFactory implements ResourceMetadataCollectionFactoryInterface
{
    private ResourceMetadataCollectionFactoryInterface $decorated;
    private PathSegmentNameGeneratorInterface $pathSegmentNameGenerator;

    public function __construct(ResourceMetadataCollectionFactoryInterface $decorated, PathSegmentNameGeneratorInterface $pathSegmentNameGenerator)
    {
        $this->decorated = $decorated;
        $this->pathSegmentNameGenerator = $pathSegmentNameGenerator;
    }

    public function create(string $resourceClass): ResourceMetadataCollection
    {
        $resourceMetadata = $this->decorated->create($resourceClass);
        $interfaces = class_implements($resourceClass);
        if (!\in_array(ComponentInterface::class, $interfaces, true)) {
            return $resourceMetadata;
        }

        /** @var ApiResource $resourceMetadatum */
        foreach ($resourceMetadata as $resourceMetadatum) {
            $resourceShortName = $resourceMetadatum->getShortName();
            if (!$resourceShortName) {
                throw new \RuntimeException(\sprintf('Could not find short name from resource metadata for %s', $resourceClass));
            }

            $pathSegmentName = $this->pathSegmentNameGenerator->getSegmentName($resourceShortName);
            $usagePath = \sprintf('/%s/{id}/usage', $pathSegmentName);

            $operations = $resourceMetadatum->getOperations();
            $itemOperation = self::findItemOperation($operations ?? []);
            if (null === $operations || null === $itemOperation) {
                continue;
            }

            $priority = max(array_map(static fn (HttpOperation $operation): int => $operation->getPriority() ?? 0, iterator_to_array($operations, false)));

            $usageOperation = self::usageOperation($resourceMetadatum, $itemOperation, $usagePath)->withPriority($priority);
            $operations->add((string) $usageOperation->getName(), $usageOperation);

            $moveOperation = self::moveOperation($resourceMetadatum, $itemOperation, \sprintf('/%s/{id}/move', $pathSegmentName))->withPriority($priority);
            $operations->add((string) $moveOperation->getName(), $moveOperation);
        }

        return $resourceMetadata;
    }

    /**
     * @param iterable<HttpOperation> $operations
     */
    private static function findItemOperation(iterable $operations): ?HttpOperation
    {
        $itemOperation = null;
        foreach ($operations as $operation) {
            if (!$operation->getUriVariables()) {
                continue;
            }
            if ($operation instanceof Get) {
                return $operation;
            }
            $itemOperation ??= $operation;
        }

        return $itemOperation;
    }

    private static function usageOperation(ApiResource $resource, HttpOperation $itemOperation, string $path): Get
    {
        return new Get(
            uriTemplate: $path,
            outputFormats: $itemOperation->getOutputFormats(),
            uriVariables: $itemOperation->getUriVariables(),
            routePrefix: $itemOperation->getRoutePrefix(),
            requirements: $itemOperation->getRequirements(),
            stateless: $itemOperation->getStateless(),
            host: $itemOperation->getHost(),
            schemes: $itemOperation->getSchemes(),
            condition: $itemOperation->getCondition(),
            controller: $itemOperation->getController(),
            cacheHeaders: ['public' => false, 'no_store' => true],
            openapi: self::openapi($itemOperation),
            exceptionToStatus: $itemOperation->getExceptionToStatus(),
            shortName: $itemOperation->getShortName(),
            class: $itemOperation->getClass(),
            normalizationContext: ['groups' => [ComponentUsageMetadata::READ_GROUP]],
            security: AdminRoles::CMS_ADMIN_SECURITY,
            output: ['class' => ComponentUsageMetadata::class],
            name: '_api_' . $path . '_get_usage',
            provider: $itemOperation->getProvider(),
            stateOptions: $itemOperation->getStateOptions(),
            extraProperties: [...$resource->getExtraProperties(), ComponentUsageStateProvider::OPERATION_EXTRA_PROPERTY => true, ContentWriteSecurityResourceMetadataCollectionFactory::DRAFT_PERMISSION_EXTRA_PROPERTY => true],
        );
    }

    private static function moveOperation(ApiResource $resource, HttpOperation $itemOperation, string $path): Post
    {
        return new Post(
            uriTemplate: $path,
            inputFormats: $itemOperation->getInputFormats(),
            outputFormats: $itemOperation->getOutputFormats(),
            uriVariables: $itemOperation->getUriVariables(),
            routePrefix: $itemOperation->getRoutePrefix(),
            requirements: $itemOperation->getRequirements(),
            stateless: $itemOperation->getStateless(),
            status: Response::HTTP_OK,
            host: $itemOperation->getHost(),
            schemes: $itemOperation->getSchemes(),
            condition: $itemOperation->getCondition(),
            controller: $itemOperation->getController(),
            cacheHeaders: $itemOperation->getCacheHeaders(),
            openapi: self::openapi($itemOperation),
            exceptionToStatus: $itemOperation->getExceptionToStatus(),
            shortName: $itemOperation->getShortName(),
            class: $itemOperation->getClass(),
            normalizationContext: ['groups' => ['ComponentMove:read'], AbstractObjectNormalizer::SKIP_NULL_VALUES => false],
            denormalizationContext: ['groups' => ['ComponentMove:write'], SerializerContextBuilderInterface::ASSIGN_OBJECT_TO_POPULATE => false],
            security: $itemOperation->getSecurity(),
            securityMessage: $itemOperation->getSecurityMessage(),
            input: ['class' => ComponentMove::class],
            output: ['class' => ComponentMove::class],
            read: true,
            deserialize: true,
            validate: true,
            write: true,
            name: '_api_' . $path . '_post_move',
            provider: $itemOperation->getProvider(),
            processor: ComponentMoveStateProcessor::class,
            stateOptions: $itemOperation->getStateOptions(),
            extraProperties: [...$resource->getExtraProperties(), ComponentMoveStateProcessor::OPERATION_EXTRA_PROPERTY => true],
        );
    }

    private static function openapi(HttpOperation $itemOperation): ?bool
    {
        return false === $itemOperation->getOpenapi() ? false : null;
    }
}
