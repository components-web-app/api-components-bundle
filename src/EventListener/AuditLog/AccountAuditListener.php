<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\EventListener\AuditLog;

use Doctrine\ORM\Event\OnFlushEventArgs;
use Doctrine\ORM\Event\PostFlushEventArgs;
use Doctrine\ORM\UnitOfWork;
use Silverback\ApiComponentsBundle\Entity\Core\SiteConfigParameter;
use Silverback\ApiComponentsBundle\Entity\User\AbstractUser;
use Silverback\ApiComponentsBundle\EventListener\Console\FixtureLoadListener;
use Silverback\ApiComponentsBundle\Helper\AuditLog\AuditLog;
use Silverback\ApiComponentsBundle\Mcp\SignIn\Entity\AssistantConnection;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Contracts\Service\ResetInterface;

final class AccountAuditListener implements ResetInterface
{
    /** @var \WeakMap<object, list<array{event: string, target: object, targetIri: ?string, assistant: ?array{?string, ?string}, roles: ?array{list<string>, list<string>}}>> */
    private \WeakMap $pending;

    public function __construct(
        private readonly AuditLog $auditLog,
        private readonly TokenStorageInterface $tokenStorage,
        private readonly ?FixtureLoadListener $fixtureLoad = null,
    ) {
        $this->pending = new \WeakMap();
    }

    public function onFlush(OnFlushEventArgs $eventArgs): void
    {
        $entityManager = $eventArgs->getObjectManager();
        unset($this->pending[$entityManager]);
        if ($this->fixtureLoad?->isLoadingFixtures()) {
            return;
        }
        $unitOfWork = $entityManager->getUnitOfWork();
        $events = [];
        foreach ($unitOfWork->getScheduledEntityInsertions() as $entity) {
            $event = match (true) {
                $entity instanceof AbstractUser => AuditLog::USER_CREATED,
                $entity instanceof SiteConfigParameter => AuditLog::SITE_SETTING_CHANGED,
                $entity instanceof AssistantConnection => AuditLog::ASSISTANT_CONNECTED,
                default => null,
            };
            null !== $event && $events[] = $this->event($event, $entity, $entity instanceof AbstractUser ? [[], self::sortedRoles($entity->getRoles())] : null);
        }
        foreach ($unitOfWork->getScheduledEntityUpdates() as $entity) {
            $changeSet = $unitOfWork->getEntityChangeSet($entity);
            foreach ($this->updates($unitOfWork, $entity) as $event) {
                $events[] = $this->event($event, $entity, AuditLog::USER_ROLES_CHANGED === $event ? [self::sortedRoles($changeSet['roles'][0]), self::sortedRoles($changeSet['roles'][1])] : null);
            }
        }
        foreach ($unitOfWork->getScheduledEntityDeletions() as $entity) {
            $event = match (true) {
                $entity instanceof AbstractUser => AuditLog::USER_DELETED,
                $entity instanceof SiteConfigParameter => AuditLog::SITE_SETTING_CHANGED,
                default => null,
            };
            null !== $event && $events[] = $this->event($event, $entity);
        }
        if (null === $this->tokenStorage->getToken()?->getUser()) {
            $events = array_values(array_filter($events, static fn (array $event): bool => AuditLog::SITE_SETTING_CHANGED !== $event['event']));
        }
        if ([] !== $events) {
            $this->pending[$entityManager] = $events;
        }
    }

    public function postFlush(PostFlushEventArgs $eventArgs): void
    {
        $entityManager = $eventArgs->getObjectManager();
        $events = $this->pending[$entityManager] ?? [];
        unset($this->pending[$entityManager]);
        foreach ($events as $event) {
            $this->auditLog->record($event['event'], $event['target'], targetIri: $event['targetIri'], assistant: $event['assistant'], roles: $event['roles']);
        }
    }

    public function reset(): void
    {
        $this->pending = new \WeakMap();
    }

    /**
     * @param array{list<string>, list<string>}|null $roles
     *
     * @return array{event: string, target: object, targetIri: ?string, assistant: ?array{?string, ?string}, roles: ?array{list<string>, list<string>}}
     */
    private function event(string $event, object $entity, ?array $roles = null): array
    {
        if ($entity instanceof AssistantConnection) {
            return ['event' => $event, 'target' => $entity->user, 'targetIri' => $this->auditLog->iri($entity->user), 'assistant' => [null === $entity->getId() ? null : (string) $entity->getId(), $entity->clientName], 'roles' => null];
        }

        return ['event' => $event, 'target' => $entity, 'targetIri' => $this->auditLog->iri($entity), 'assistant' => null, 'roles' => $roles];
    }

    /**
     * @return list<string>
     */
    private function updates(UnitOfWork $unitOfWork, object $entity): array
    {
        $changeSet = $unitOfWork->getEntityChangeSet($entity);
        if ($entity instanceof SiteConfigParameter) {
            return [AuditLog::SITE_SETTING_CHANGED];
        }
        if ($entity instanceof AssistantConnection) {
            return isset($changeSet['liveChanges']) ? [$entity->liveChanges ? AuditLog::ASSISTANT_LIVE_CHANGES_ENABLED : AuditLog::ASSISTANT_LIVE_CHANGES_DISABLED] : [];
        }
        if (!$entity instanceof AbstractUser) {
            return [];
        }
        $events = [];
        if (isset($changeSet['password'])) {
            $events[] = null !== ($changeSet['newPasswordConfirmationToken'][0] ?? null) && null === $changeSet['newPasswordConfirmationToken'][1] ? AuditLog::PASSWORD_RESET_COMPLETED : AuditLog::PASSWORD_CHANGED;
        }
        if (null !== ($changeSet['passwordRequestedAt'][1] ?? null)) {
            $events[] = AuditLog::PASSWORD_RESET_REQUESTED;
        }
        if (null !== ($changeSet['newEmailAddress'][1] ?? null)) {
            $events[] = AuditLog::EMAIL_ADDRESS_CHANGE_REQUESTED;
        }
        if (isset($changeSet['emailAddress'])) {
            $events[] = AuditLog::EMAIL_ADDRESS_CHANGED;
        }
        if (isset($changeSet['username'])) {
            $events[] = AuditLog::USERNAME_CHANGED;
        }
        if (isset($changeSet['enabled'])) {
            $events[] = $entity->isEnabled() ? AuditLog::USER_ENABLED : AuditLog::USER_DISABLED;
        }
        if (isset($changeSet['roles']) && self::sortedRoles($changeSet['roles'][0]) !== self::sortedRoles($changeSet['roles'][1])) {
            $events[] = AuditLog::USER_ROLES_CHANGED;
        }
        if (isset($changeSet['twoFactorEnabled'])) {
            $events[] = match (true) {
                $entity->isTwoFactorEnabled() => AuditLog::TWO_FACTOR_ENABLED,
                $this->isActingOn($entity) => AuditLog::TWO_FACTOR_DISABLED,
                default => AuditLog::TWO_FACTOR_RESET,
            };
        }

        return $events;
    }

    private function isActingOn(AbstractUser $user): bool
    {
        $actor = $this->tokenStorage->getToken()?->getUser();

        return $actor instanceof AbstractUser && null !== $actor->getId() && null !== $user->getId() && $actor->getId()->equals($user->getId());
    }

    /**
     * @return list<string>
     */
    private static function sortedRoles(mixed $roles): array
    {
        $roles = \is_array($roles) ? array_values(array_filter($roles, \is_string(...))) : [];
        sort($roles);

        return $roles;
    }
}
