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
use Silverback\ApiComponentsBundle\Message\CheckContentHealthMessage;
use Silverback\ApiComponentsBundle\MessageHandler\CheckContentHealthHandler;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * @implements ProcessorInterface<mixed, null>
 */
final class ContentHealthScanStateProcessor implements ProcessorInterface
{
    public function __construct(
        private readonly ?MessageBusInterface $messageBus,
        private readonly CheckContentHealthHandler $handler,
    ) {
    }

    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): null
    {
        $message = new CheckContentHealthMessage();
        if ($this->messageBus) {
            $this->messageBus->dispatch($message);

            return null;
        }
        ($this->handler)($message);

        return null;
    }
}
