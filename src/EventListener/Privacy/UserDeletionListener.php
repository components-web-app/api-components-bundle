<?php

/*
 * This file is part of the CWA API Bundle
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Cwa\ApiBundle\EventListener\Privacy;

use Cwa\ApiBundle\Entity\User\AbstractUser;
use Cwa\ApiBundle\Helper\AuditLog\AuditLog;
use Cwa\ApiBundle\Helper\Privacy\ErasedUser;
use Cwa\ApiBundle\Helper\Privacy\UserErasure;
use Doctrine\ORM\Event\OnFlushEventArgs;
use Doctrine\ORM\Event\PostFlushEventArgs;

final class UserDeletionListener
{
    /** @var \WeakMap<object, list<array{ErasedUser, list<string>, list<string>}>> */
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
                $deleted[] = [ErasedUser::of($entity, $this->auditLog->iri($entity)), $this->erasure->changeHistoryIdsOf($entity), $this->erasure->changeHistoryContributionIdsOf($entity)];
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
        foreach ($deleted as [$user, $changeHistoryIds, $contributionIds]) {
            $this->erasure->pseudonymise($user, $changeHistoryIds, $contributionIds);
        }
    }

    public function reset(): void
    {
        $this->pending = new \WeakMap();
    }
}
