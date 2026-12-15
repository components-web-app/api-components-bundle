<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\EventListener\Privacy;

use Doctrine\ORM\Event\OnFlushEventArgs;
use Doctrine\ORM\Event\PostFlushEventArgs;
use Silverback\ApiComponentsBundle\Entity\User\AbstractUser;
use Silverback\ApiComponentsBundle\Helper\AuditLog\AuditLog;
use Silverback\ApiComponentsBundle\Helper\Privacy\ErasedUser;
use Silverback\ApiComponentsBundle\Helper\Privacy\UserErasure;

final class UserDeletionListener
{
    /** @var \WeakMap<object, list<array{ErasedUser, list<string>}>> */
    private \WeakMap $pending;

    public function __construct(
        private readonly UserErasure $erasure,
        private readonly AuditLog $auditLog,
    ) {
        $this->pending = new \WeakMap();
    }

    public function onFlush(OnFlushEventArgs $eventArgs): void
    {
        $entityManager = $eventArgs->getObjectManager();
        unset($this->pending[$entityManager]);
        $deleted = [];
        foreach ($entityManager->getUnitOfWork()->getScheduledEntityDeletions() as $entity) {
            if ($entity instanceof AbstractUser) {
                $deleted[] = [ErasedUser::of($entity, $this->auditLog->iri($entity)), $this->erasure->changeHistoryIdsOf($entity)];
            }
        }
        if ([] !== $deleted) {
            $this->pending[$entityManager] = $deleted;
        }
    }

    public function postFlush(PostFlushEventArgs $eventArgs): void
    {
        $entityManager = $eventArgs->getObjectManager();
        $deleted = $this->pending[$entityManager] ?? [];
        unset($this->pending[$entityManager]);
        foreach ($deleted as [$user, $changeHistoryIds]) {
            $this->erasure->pseudonymise($user, $changeHistoryIds);
        }
    }

    public function reset(): void
    {
        $this->pending = new \WeakMap();
    }
}
