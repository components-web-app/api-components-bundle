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
use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProviderInterface;
use Cwa\ApiBundle\Entity\User\AbstractUser;
use Cwa\ApiBundle\Helper\TwoFactor\TwoFactorMethods;

/**
 * @implements ProviderInterface<object>
 */
final readonly class TwoFactorMethodsStateProvider implements ProviderInterface
{
    /**
     * @param ProviderInterface<object> $decorated
     */
    public function __construct(private ProviderInterface $decorated, private TwoFactorMethods $methods)
    {
    }

    public function provide(Operation $operation, array $uriVariables = [], array $context = []): object|array|null
    {
        $data = $this->decorated->provide($operation, $uriVariables, $context);

        if (is_iterable($data) && $operation instanceof CollectionOperationInterface && is_a((string) $operation->getClass(), AbstractUser::class, true)) {
            $this->methods->prefetch($data);
        }

        return $data;
    }
}
