<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Mcp;

use Doctrine\ORM\Event\OnFlushEventArgs;
use Doctrine\ORM\UnitOfWork;
use Silverback\ApiComponentsBundle\AttributeReader\PublishableAttributeReader;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

final readonly class AssistantDeleteGuard
{
    public const string MESSAGE = 'Assistants cannot delete anything, and this change would delete %s. An admin has to make it in the CMS.';

    public function __construct(
        private RequestStack $requestStack,
        private PublishableAttributeReader $publishableAttributeReader,
    ) {
    }

    public function onFlush(OnFlushEventArgs $args): void
    {
        if (ToolGate::ENDPOINT_ROUTE !== $this->requestStack->getMainRequest()?->attributes->get('_route')) {
            return;
        }
        $unitOfWork = $args->getObjectManager()->getUnitOfWork();
        foreach ($unitOfWork->getScheduledEntityDeletions() as $entity) {
            if (!$this->isDraftConsumedByItsPublish($unitOfWork, $entity)) {
                throw new AccessDeniedHttpException(\sprintf(self::MESSAGE, 'a ' . new \ReflectionClass($entity)->getShortName()));
            }
        }
        if ([] !== $unitOfWork->getScheduledCollectionDeletions()) {
            throw new AccessDeniedHttpException(\sprintf(self::MESSAGE, 'the contents of a collection'));
        }
    }

    private function isDraftConsumedByItsPublish(UnitOfWork $unitOfWork, object $entity): bool
    {
        if (!$this->publishableAttributeReader->isConfigured($entity)) {
            return false;
        }
        $published = $unitOfWork->getOriginalEntityData($entity)[$this->publishableAttributeReader->getConfiguration($entity)->associationName] ?? null;

        return \is_object($published) && $unitOfWork->isScheduledForUpdate($published);
    }
}
