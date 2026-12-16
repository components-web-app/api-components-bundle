<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Cwa\ApiBundle\DataProvider\StateProvider;

use ApiPlatform\Metadata\CollectionOperationInterface;
use ApiPlatform\Metadata\HttpOperation;
use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProviderInterface;
use Cwa\ApiBundle\Helper\Publishable\PublishableDraftMerger;
use Cwa\ApiBundle\Helper\Publishable\PublishableStatusChecker;
use Cwa\ApiBundle\Mercure\AnonymousResourceReader;
use Symfony\Component\HttpFoundation\Request;

/**
 * @implements ProviderInterface<object>
 *
 * @author Daniel West <daniel@silverback.is>
 */
final readonly class PublishableReadStateProvider implements ProviderInterface
{
    /**
     * @param ProviderInterface<object> $decorated
     */
    public function __construct(
        private ProviderInterface $decorated,
        private PublishableStatusChecker $publishableStatusChecker,
        private PublishableDraftMerger $publishableDraftMerger,
    ) {
    }

    public function provide(Operation $operation, array $uriVariables = [], array $context = []): object|array|null
    {
        $data = $this->decorated->provide($operation, $uriVariables, $context);

        $request = $context['request'] ?? null;
        if (
            !$request instanceof Request
            || !\is_object($data)
            || !$operation instanceof HttpOperation
            || HttpOperation::METHOD_GET !== $operation->getMethod()
            || $operation instanceof CollectionOperationInterface
            || !$this->publishableStatusChecker->getAttributeReader()->isConfigured($data)
            || $request->attributes->getBoolean(AnonymousResourceReader::REQUEST_ATTRIBUTE)
        ) {
            return $data;
        }

        return $this->publishableDraftMerger->mergeDueDraft($request, $data, true);
    }
}
