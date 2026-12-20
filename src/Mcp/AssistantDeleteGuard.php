<?php

/*
 * This file is part of the CWA API Bundle
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Cwa\ApiBundle\Mcp;

use Cwa\ApiBundle\AttributeReader\PublishableAttributeReader;
use Cwa\ApiBundle\Entity\Core\ComponentPosition;
use Doctrine\ORM\Event\OnFlushEventArgs;
use Doctrine\ORM\UnitOfWork;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

final readonly class AssistantDeleteGuard
{
    public const string BIN_MESSAGE = 'Assistants cannot put anything in the bin or take anything out of it. An admin has to do it in the CMS.';
    public const string MESSAGE = 'Assistants cannot delete anything, and this change would delete %s. An admin has to make it in the CMS.';

    public function __construct(
        private AssistantContext $assistantContext,
        private PublishableAttributeReader $publishableAttributeReader,
    ) {
    }

    public function onFlush(OnFlushEventArgs $args): void
    {
        if (!$this->assistantContext->isActive()) {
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
        if (self::changesTheBin($unitOfWork)) {
            throw new AccessDeniedHttpException(self::BIN_MESSAGE);
        }
    }

    private static function changesTheBin(UnitOfWork $unitOfWork): bool
    {
        return array_any($unitOfWork->getScheduledEntityUpdates(), static fn (object $entity): bool => $entity instanceof ComponentPosition && isset($unitOfWork->getEntityChangeSet($entity)['deletedAt']));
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
