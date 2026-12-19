<?php

/*
 * This file is part of the CWA API Bundle
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Cwa\ApiBundle\Tests\Functional\TestBundle\StateProvider;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use ApiPlatform\State\ProviderInterface;
use Cwa\ApiBundle\Tests\Functional\TestBundle\Model\DummyOutput;

final readonly class DummyOutputStateProvider implements ProviderInterface, ProcessorInterface
{
    public function provide(Operation $operation, array $uriVariables = [], array $context = []): DummyOutput
    {
        return new DummyOutput('https://example.com/' . $uriVariables['id']);
    }

    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): DummyOutput
    {
        return new DummyOutput('https://example.com/started/' . $uriVariables['id']);
    }
}
