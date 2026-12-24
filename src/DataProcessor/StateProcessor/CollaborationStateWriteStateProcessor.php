<?php

/*
 * This file is part of the CWA API Bundle
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Cwa\ApiBundle\DataProcessor\StateProcessor;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use Cwa\ApiBundle\Entity\Core\AbstractComponent;
use Cwa\ApiBundle\Entity\Core\AbstractPageData;
use Cwa\ApiBundle\Entity\Core\CollaborationState;
use Cwa\ApiBundle\Exception\ResourceVersionConflictException;
use Cwa\ApiBundle\Model\CollaborationState\CollaborationStateWrite;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @implements ProcessorInterface<mixed, mixed>
 */
final readonly class CollaborationStateWriteStateProcessor implements ProcessorInterface
{
    /**
     * @param ProcessorInterface<mixed, mixed> $decorated
     */
    public function __construct(
        private ProcessorInterface $decorated,
        private ManagerRegistry $registry,
    ) {
    }

    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): mixed
    {
        if (!$data instanceof AbstractComponent && !$data instanceof AbstractPageData) {
            return $this->decorated->process($data, $operation, $uriVariables, $context);
        }
        $writes = $data->collaborationStatesToWrite();
        $data->clearCollaborationStates();
        if ([] !== $writes) {
            $manager = $this->registry->getManagerForClass(CollaborationState::class);
            if (!$manager instanceof EntityManagerInterface) {
                throw new \LogicException('CollaborationState has no entity manager.');
            }
            foreach ($writes as $field => $write) {
                $manager->persist($this->applied($manager, $data, (string) $field, $write)->markSavedWithContent());
            }
        }

        return $this->decorated->process($data, $operation, $uriVariables, $context);
    }

    private function applied(EntityManagerInterface $manager, AbstractComponent|AbstractPageData $resource, string $field, CollaborationStateWrite $write): CollaborationState
    {
        $state = $this->stored($manager, $resource, $field);
        if ($state?->getResourceVersion() !== $write->version) {
            throw new ResourceVersionConflictException();
        }
        if (null === $state) {
            $state = new CollaborationState();
            if ($resource instanceof AbstractComponent) {
                $state->setComponent($resource);
            } else {
                $state->setPageData($resource);
            }
            $state->setField($field);
        }

        return $state->setState($write->state)->setHtmlHash($write->htmlHash);
    }

    private function stored(EntityManagerInterface $manager, AbstractComponent|AbstractPageData $resource, string $field): ?CollaborationState
    {
        if (!$manager->contains($resource) || $manager->getUnitOfWork()->isScheduledForInsert($resource)) {
            return null;
        }

        return $manager->getRepository(CollaborationState::class)->findOneBy([$resource instanceof AbstractComponent ? 'component' : 'pageData' => $resource, 'field' => $field]);
    }
}
