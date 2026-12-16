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
use Silverback\ApiComponentsBundle\ApiResource\ContentOrphanDeletion;
use Silverback\ApiComponentsBundle\Helper\HealthCheck\Content\ContentOrphanDeleter;
use Silverback\ApiComponentsBundle\MessageHandler\CheckContentHealthHandler;

final class ContentOrphanDeletionStateProcessor implements ProcessorInterface
{
    public function __construct(
        private readonly ContentOrphanDeleter $deleter,
        private readonly CheckContentHealthHandler $scanner,
    ) {
    }

    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): ContentOrphanDeletion
    {
        if (!$data instanceof ContentOrphanDeletion) {
            throw new \InvalidArgumentException(\sprintf('Expected an %s.', ContentOrphanDeletion::class));
        }

        $result = $this->deleter->delete($data->all ? null : $data->iris);
        $this->scanner->scan();

        return $result;
    }
}
