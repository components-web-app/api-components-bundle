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

use ApiPlatform\Doctrine\Orm\State\CollectionProvider;
use ApiPlatform\Doctrine\Orm\State\ItemProvider;
use ApiPlatform\Metadata\CollectionOperationInterface;
use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProviderInterface;
use Cwa\ApiBundle\Entity\Component\Form;
use Cwa\ApiBundle\Form\Type\User\PasswordUpdateType;
use Ramsey\Uuid\Uuid;

/**
 * @author Daniel West <daniel@silverback.is>
 */
final class FormStateProvider implements ProviderInterface
{
    public function __construct(private readonly ProviderInterface $defaultProvider)
    {
    }

    public function provide(Operation $operation, array $uriVariables = [], array $context = []): object|array|null
    {
        if ($operation instanceof CollectionOperationInterface) {
            return $this->defaultProvider->provide($operation->withProvider(CollectionProvider::class), $uriVariables, $context);
        }

        $id = $uriVariables['id'];
        if ('password_reset' === $id) {
            $dummyFormComponent = new Form();
            $dummyFormComponent->formType = PasswordUpdateType::class;
            $refObject = new \ReflectionObject($dummyFormComponent);
            $refProperty = $refObject->getProperty('id');
            $refProperty->setValue($dummyFormComponent, Uuid::uuid4());

            return $dummyFormComponent;
        }

        if (\is_string($id)) {
            return null;
        }

        return $this->defaultProvider->provide($operation->withProvider(ItemProvider::class), $uriVariables, $context);
    }
}
