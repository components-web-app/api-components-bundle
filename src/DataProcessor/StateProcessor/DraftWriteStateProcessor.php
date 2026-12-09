<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\DataProcessor\StateProcessor;

use ApiPlatform\Metadata\HttpOperation;
use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use Silverback\ApiComponentsBundle\ApiPlatform\Metadata\Resource\ContentWriteSecurityResourceMetadataCollectionFactory;
use Silverback\ApiComponentsBundle\Helper\Publishable\DraftWriteGuard;
use Symfony\Component\HttpFoundation\Request;

/**
 * @implements ProcessorInterface<mixed, mixed>
 */
final readonly class DraftWriteStateProcessor implements ProcessorInterface
{
    /**
     * @param ProcessorInterface<mixed, mixed> $decorated
     */
    public function __construct(
        private ProcessorInterface $decorated,
        private DraftWriteGuard $guard,
    ) {
    }

    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): mixed
    {
        if (
            \is_object($data)
            && $operation instanceof HttpOperation
            && HttpOperation::METHOD_GET !== $operation->getMethod()
            && false !== ($operation->getExtraProperties()[ContentWriteSecurityResourceMetadataCollectionFactory::OPT_OUT_EXTRA_PROPERTY] ?? true)
            && ContentWriteSecurityResourceMetadataCollectionFactory::isContent($data::class)
        ) {
            $request = $context['request'] ?? null;
            $this->guard->assertMayWrite($data, $operation->getMethod(), $request instanceof Request ? $request : null);
        }

        return $this->decorated->process($data, $operation, $uriVariables, $context);
    }
}
