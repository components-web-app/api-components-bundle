<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\DataProvider\StateProvider;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProviderInterface;
use Silverback\ApiComponentsBundle\ApiPlatform\Metadata\Resource\ContentWriteSecurityResourceMetadataCollectionFactory;
use Silverback\ApiComponentsBundle\Exception\PublishPermissionRequiredException;
use Silverback\ApiComponentsBundle\Helper\Publishable\DraftWriteGuard;
use Silverback\ApiComponentsBundle\Helper\Publishable\PublishableStatusChecker;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

/**
 * @implements ProviderInterface<object>
 */
final readonly class PublishPermissionStateProvider implements ProviderInterface
{
    /**
     * @param ProviderInterface<object> $decorated
     */
    public function __construct(private ProviderInterface $decorated, private PublishableStatusChecker $publishableStatusChecker)
    {
    }

    public function provide(Operation $operation, array $uriVariables = [], array $context = []): object|array|null
    {
        try {
            return $this->decorated->provide($operation, $uriVariables, $context);
        } catch (AccessDeniedException $exception) {
            $class = $operation->getClass();
            if (true !== ($operation->getExtraProperties()[ContentWriteSecurityResourceMetadataCollectionFactory::PUBLISH_ONLY_EXTRA_PROPERTY] ?? null) || null === $class || !$this->publishableStatusChecker->isGranted($class) || $this->publishableStatusChecker->isPublishGranted($class)) {
                throw $exception;
            }

            throw new PublishPermissionRequiredException(DraftWriteGuard::REASONS[DraftWriteGuard::PUBLISH_REQUIRED], $exception->getMessage(), $exception);
        }
    }
}
