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

use ApiPlatform\Metadata\CollectionOperationInterface;
use ApiPlatform\Metadata\HttpOperation;
use ApiPlatform\Metadata\Resource\Factory\ResourceMetadataCollectionFactoryInterface;
use ApiPlatform\Metadata\Resource\ResourceMetadataCollection;
use Silverback\ApiComponentsBundle\ApiResource\ComponentGroupOrder;
use Silverback\ApiComponentsBundle\AttributeReader\PublishableAttributeReader;
use Silverback\ApiComponentsBundle\DataProcessor\StateProcessor\ComponentMoveStateProcessor;
use Silverback\ApiComponentsBundle\Entity\Core\AbstractComponent;
use Silverback\ApiComponentsBundle\Entity\Core\AbstractPageData;
use Silverback\ApiComponentsBundle\Entity\Core\ComponentGroup;
use Silverback\ApiComponentsBundle\Entity\Core\ComponentPosition;
use Silverback\ApiComponentsBundle\Entity\Core\Layout;
use Silverback\ApiComponentsBundle\Entity\Core\Page;
use Silverback\ApiComponentsBundle\Entity\Core\Route;
use Silverback\ApiComponentsBundle\Helper\Publishable\DraftWriteGuard;
use Silverback\ApiComponentsBundle\Security\PublishablePermissions;

/**
 * @author Daniel West <daniel@silverback.is>
 */
final readonly class ContentWriteSecurityResourceMetadataCollectionFactory implements ResourceMetadataCollectionFactoryInterface
{
    public const string OPT_OUT_EXTRA_PROPERTY = 'publishable_permission';
    public const string PUBLISH_ONLY_EXTRA_PROPERTY = 'silverback_publish_only';
    public const string DRAFT_PERMISSION_EXTRA_PROPERTY = 'silverback_draft_permission';

    private const array CONTENT_CLASSES = [
        Page::class,
        Layout::class,
        Route::class,
        ComponentGroup::class,
        ComponentGroupOrder::class,
        ComponentPosition::class,
        AbstractComponent::class,
        AbstractPageData::class,
    ];

    private const array WRITE_METHODS = [
        HttpOperation::METHOD_POST,
        HttpOperation::METHOD_PUT,
        HttpOperation::METHOD_PATCH,
        HttpOperation::METHOD_DELETE,
    ];

    private PublishablePermissions $permissions;

    public function __construct(
        private ResourceMetadataCollectionFactoryInterface $decorated,
        private PublishableAttributeReader $publishableAttributeReader,
        string $draftPermission,
        string $publishPermission,
    ) {
        $this->permissions = new PublishablePermissions($draftPermission, $publishPermission);
    }

    public function create(string $resourceClass): ResourceMetadataCollection
    {
        $resourceMetadataCollection = $this->decorated->create($resourceClass);

        $isContent = self::isContent($resourceClass);
        $configuration = $this->publishableAttributeReader->isConfigured($resourceClass) ? $this->publishableAttributeReader->getConfiguration($resourceClass) : null;
        $draftPermission = $this->permissions->draft($configuration);
        $publishPermission = $this->permissions->publish($configuration);
        foreach ($resourceMetadataCollection as $i => $resource) {
            $operations = $resource->getOperations();
            if (null === $operations) {
                continue;
            }
            foreach ($operations as $key => $operation) {
                if (true === ($operation->getExtraProperties()[self::DRAFT_PERMISSION_EXTRA_PROPERTY] ?? null)) {
                    $operations->add($key, $operation->withSecurity($draftPermission));
                    continue;
                }
                $listsComponents = self::listsComponents($resourceClass, $operation);
                if (!$isContent || (!$listsComponents && !\in_array($operation->getMethod(), self::WRITE_METHODS, true)) || false === ($operation->getExtraProperties()[self::OPT_OUT_EXTRA_PROPERTY] ?? true)) {
                    continue;
                }
                $isDraft = $listsComponents || self::writesDraft($resourceClass, null !== $configuration, $operation);
                $secured = $operation->withSecurity(self::security($isDraft ? $draftPermission : $publishPermission, $operation->getSecurity()));
                if (!$isDraft && $draftPermission !== $publishPermission) {
                    $secured = $secured->withExtraProperties([...$secured->getExtraProperties(), self::PUBLISH_ONLY_EXTRA_PROPERTY => true]);
                    if (null === $secured->getSecurityMessage()) {
                        $secured = $secured->withSecurityMessage(DraftWriteGuard::PUBLISH_REQUIRED);
                    }
                }
                $operations->add($key, $listsComponents ? $secured->withCacheHeaders(['public' => false, 'no_store' => true]) : $secured);
            }
            $resourceMetadataCollection[$i] = $resource->withOperations($operations);
        }

        return $resourceMetadataCollection;
    }

    private static function writesDraft(string $resourceClass, bool $isPublishable, HttpOperation $operation): bool
    {
        if ($isPublishable) {
            return true !== ($operation->getExtraProperties()[ComponentMoveStateProcessor::OPERATION_EXTRA_PROPERTY] ?? null);
        }

        return HttpOperation::METHOD_POST === $operation->getMethod()
            && (is_a($resourceClass, ComponentPosition::class, true) || is_a($resourceClass, ComponentGroup::class, true));
    }

    public static function isContent(string $resourceClass): bool
    {
        foreach (self::CONTENT_CLASSES as $contentClass) {
            if (is_a($resourceClass, $contentClass, true)) {
                return true;
            }
        }

        return false;
    }

    private static function listsComponents(string $resourceClass, HttpOperation $operation): bool
    {
        return $operation instanceof CollectionOperationInterface
            && HttpOperation::METHOD_GET === $operation->getMethod()
            && is_a($resourceClass, AbstractComponent::class, true);
    }

    private static function security(string $permission, ?string $security): string
    {
        if (null === $security || '' === $security) {
            return $permission;
        }

        return \sprintf('(%s) and (%s)', $permission, $security);
    }
}
