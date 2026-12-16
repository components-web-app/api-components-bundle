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

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use Silverback\ApiComponentsBundle\ApiResource\UploadableOrphanDeletion;
use Silverback\ApiComponentsBundle\Helper\HealthCheck\Uploadable\UploadableOrphanDeleter;

/**
 * @implements ProcessorInterface<mixed, UploadableOrphanDeletion>
 */
final class UploadableOrphanDeletionStateProcessor implements ProcessorInterface
{
    public function __construct(private readonly UploadableOrphanDeleter $deleter)
    {
    }

    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): UploadableOrphanDeletion
    {
        if (!$data instanceof UploadableOrphanDeletion) {
            throw new \InvalidArgumentException(\sprintf('Expected an %s.', UploadableOrphanDeletion::class));
        }

        return $this->deleter->delete($data->all ? null : $data->paths);
    }
}
