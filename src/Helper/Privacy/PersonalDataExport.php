<?php

/*
 * This file is part of the CWA API Bundle
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Cwa\ApiBundle\Helper\Privacy;

use ApiPlatform\Metadata\IriConverterInterface;
use Cwa\ApiBundle\Entity\Sso\SsoIdentity;
use Cwa\ApiBundle\Entity\TwoFactor\TwoFactorPasskey;
use Cwa\ApiBundle\Entity\TwoFactor\TwoFactorRecoveryCode;
use Cwa\ApiBundle\Entity\User\AbstractUser;
use Cwa\ApiBundle\Helper\AuditLog\AuditLogReader;
use Cwa\ApiBundle\Helper\Session\IdleTimeout;
use Cwa\ApiBundle\Helper\TwoFactor\TwoFactorStore;
use Cwa\ApiBundle\Mcp\SignIn\AllowedHosts;
use Cwa\ApiBundle\Mcp\SignIn\Connections;
use Cwa\ApiBundle\Mcp\SignIn\Entity\AssistantAllowedHost;
use Cwa\ApiBundle\Mcp\SignIn\Entity\AssistantConnection;
use Cwa\ApiBundle\Repository\ChangeHistory\ChangeHistoryContributorRepository;
use Cwa\ApiBundle\Repository\ChangeHistory\ChangeHistoryEntryRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Security\Core\Role\RoleHierarchyInterface;

/**
 * @phpstan-import-type Entry from AuditLogReader
 */
final readonly class PersonalDataExport
{
    public const int LIMIT = AuditLogReader::EXPORT_LIMIT;

    public function __construct(
        private EntityManagerInterface $entityManager,
        private IriConverterInterface $iriConverter,
        private AuditLogReader $auditLogReader,
        private RoleHierarchyInterface $roleHierarchy,
        private IdleTimeout $idleTimeout,
        private ?string $refreshTokenClass = null,
        private ?ChangeHistoryEntryRepository $changeHistory = null,
        private ?ChangeHistoryContributorRepository $changeHistoryContributors = null,
        private ?Connections $connections = null,
        private ?AllowedHosts $allowedHosts = null,
        private int $limit = self::LIMIT,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function export(AbstractUser $user, bool $isSelf): array
    {
        $iri = $this->iriConverter->getIriFromResource($user);
        [$sessions, $sessionsCut] = $this->cut($this->sessions($user));
        [$auditLog, $auditLogCut] = $this->cut($this->auditLogReader->aboutUser((string) $user->getId(), $iri, $this->limit + 1));
        [$changeHistory, $changeHistoryCut] = $this->cut($this->changeHistory($user));
        [$contributions, $contributionsCut] = $this->cut($this->changeHistoryContributions($user));

        return [
            'exportedAt' => self::date(new \DateTimeImmutable()),
            'user' => $this->profile($user, $iri, $isSelf),
            'sessions' => $sessions,
            'twoFactor' => $this->twoFactor($user),
            'ssoIdentities' => $this->ssoIdentities($user),
            'assistantConnections' => $this->assistantConnections($user),
            'assistantAllowedHosts' => array_map(static fn (AssistantAllowedHost $host): string => $host->host, $this->allowedHosts?->of($user) ?? []),
            'auditLog' => array_map(static fn (array $entry): array => self::auditEntry($entry, $iri), $auditLog),
            'changeHistory' => $changeHistory,
            'changeHistoryContributions' => $contributions,
            'truncated' => ['sessions' => $sessionsCut, 'auditLog' => $auditLogCut, 'changeHistory' => $changeHistoryCut, 'changeHistoryContributions' => $contributionsCut],
        ];
    }

    /**
     * @template T
     *
     * @param list<T> $rows
     *
     * @return array{list<T>, bool}
     */
    private function cut(array $rows): array
    {
        return [\array_slice($rows, 0, $this->limit), \count($rows) > $this->limit];
    }

    /**
     * @param Entry $entry
     *
     * @return array<string, mixed>
     */
    private static function auditEntry(array $entry, string $userIri): array
    {
        $impersonator = $entry['impersonatedBy']['@id'] ?? null;
        if ($userIri === $impersonator) {
            return [...$entry, 'actor' => ['source' => $entry['source']]];
        }
        if ($userIri === ($entry['actor']['@id'] ?? null) && null === $entry['impersonatedBy']) {
            return $entry;
        }
        $hidden = ['assistant' => null, 'clientAddress' => null, 'userAgent' => null, 'attemptFingerprint' => null, 'impersonatedBy' => null === $entry['impersonatedBy'] ? null : ['source' => $entry['source']]];

        return $userIri === ($entry['actor']['@id'] ?? null) ? [...$entry, ...$hidden] : [...$entry, ...$hidden, 'actor' => ['source' => $entry['source']]];
    }

    /**
     * @return array<string, mixed>
     */
    private function profile(AbstractUser $user, string $iri, bool $isSelf): array
    {
        $profile = [
            '@id' => $iri,
            'id' => (string) $user->getId(),
            'username' => $user->getUsername(),
            'emailAddress' => $user->getEmailAddress(),
            'emailAddressVerified' => $user->isEmailAddressVerified(),
            'newEmailAddress' => $user->getNewEmailAddress(),
            'roles' => $this->roleHierarchy->getReachableRoleNames($user->getRoles()),
            'enabled' => $user->isEnabled(),
            'ssoOnly' => $user->isSsoOnly(),
            'twoFactorEnabled' => $user->isTwoFactorEnabled(),
            'adminPreferences' => $user->getAdminPreferences(),
            'idleTimeoutMinutes' => $user->getIdleTimeoutMinutes(),
            'effectiveIdleTimeoutMinutes' => $this->idleTimeout->minutesFor($user),
            'createdAt' => self::date($user->getCreatedAt()),
            'modifiedAt' => self::date($user->getModifiedAt()),
            'passwordUpdatedAt' => self::date($user->getPasswordUpdatedAt()),
            'passwordRequestedAt' => self::date($user->getPasswordRequestedAt()),
            'emailLastUpdatedAt' => self::date($user->getEmailLastUpdatedAt()),
            'emailAddressVerificationRequestedAt' => self::date($user->getEmailAddressVerificationRequestedAt()),
            'newEmailAddressChangeRequestedAt' => self::date($user->getNewEmailAddressChangeRequestedAt()),
        ];
        if (!$isSelf) {
            unset($profile['adminPreferences']);
        }

        return $profile;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function sessions(AbstractUser $user): array
    {
        if (null === $this->refreshTokenClass || '' === $this->refreshTokenClass) {
            return [];
        }
        $now = new \DateTimeImmutable();
        $rows = $this->entityManager->createQuery(\sprintf('SELECT t.createdAt, t.expiresAt, t.lastActivityAt FROM %s t WHERE t.user = :user ORDER BY t.createdAt DESC', $this->refreshTokenClass))
            ->setParameter('user', $user)
            ->setMaxResults($this->limit + 1)
            ->getArrayResult();

        return array_map(static fn (array $row): array => [
            'createdAt' => self::date($row['createdAt']),
            'expiresAt' => self::date($row['expiresAt']),
            'lastActivityAt' => self::date($row['lastActivityAt']),
            'live' => $row['expiresAt'] >= $now,
        ], $rows);
    }

    /**
     * @return array<string, mixed>
     */
    private function twoFactor(AbstractUser $user): array
    {
        $passkeys = $this->entityManager->getRepository(TwoFactorPasskey::class)->findBy(['user' => $user], ['createdAt' => 'ASC']);

        return [
            'enabled' => $user->isTwoFactorEnabled(),
            'authenticatorApp' => TwoFactorStore::hasTotp($user),
            'lastTotpStep' => $user->getTwoFactorLastTotpStep(),
            'setupSkippedAt' => self::date($user->getTwoFactorSetupSkippedAt()),
            'recoveryCodesRemaining' => $this->entityManager->getRepository(TwoFactorRecoveryCode::class)->count(['user' => $user]),
            'passkeys' => array_map(static fn (TwoFactorPasskey $passkey): array => [
                'name' => $passkey->name,
                'aaguid' => $passkey->aaguid,
                'transports' => $passkey->transports,
                'signCount' => (int) $passkey->signCount,
                'backupEligible' => $passkey->backupEligible,
                'backupStatus' => $passkey->backupStatus,
                'uvInitialized' => $passkey->uvInitialized,
                'createdAt' => self::date($passkey->createdAt),
                'lastUsedAt' => self::date($passkey->lastUsedAt),
                'lastChallengeAt' => null === $passkey->lastChallengeAt ? null : (int) $passkey->lastChallengeAt,
            ], $passkeys),
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function ssoIdentities(AbstractUser $user): array
    {
        $identities = $this->entityManager->getRepository(SsoIdentity::class)->findBy(['user' => $user], ['provider' => 'ASC']);

        return array_map(static fn (SsoIdentity $identity): array => [
            'provider' => $identity->provider,
            'subject' => $identity->subject,
            'emailAddress' => $identity->emailAddress,
            'autoLinked' => $identity->autoLinked,
            'createdAt' => self::date($identity->createdAt),
            'lastUsedAt' => self::date($identity->lastUsedAt),
        ], $identities);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function assistantConnections(AbstractUser $user): array
    {
        return array_map(static fn (AssistantConnection $connection): array => [
            'id' => (string) $connection->getId(),
            'clientName' => $connection->clientName,
            'clientHost' => $connection->clientHost,
            'redirectUri' => $connection->redirectUri,
            'resource' => $connection->resource,
            'liveChanges' => $connection->liveChanges,
            'createdAt' => self::date($connection->createdAt),
            'lastUsedAt' => self::date($connection->lastUsedAt),
        ], $this->connections?->of($user) ?? []);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function changeHistory(AbstractUser $user): array
    {
        if (null === $this->changeHistory) {
            return [];
        }
        $rows = $this->changeHistory->findByUser($user, $this->limit + 1);

        return array_map(static fn (array $row): array => [
            'resource' => $row['resourceIri'],
            'resourceClass' => $row['resourceClass'],
            'kind' => $row['kind'],
            'label' => $row['label'],
            'username' => $row['username'],
            'assistant' => null === $row['agentName'] ? null : ['id' => $row['agentId'], 'name' => $row['agentName']],
            'changeCount' => $row['changeCount'],
            'createdAt' => self::date($row['createdAt']),
            'modifiedAt' => self::date($row['modifiedAt']),
        ], $rows);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function changeHistoryContributions(AbstractUser $user): array
    {
        if (null === $this->changeHistoryContributors) {
            return [];
        }

        return array_map(static fn (array $row): array => [
            'resource' => $row['resourceIri'],
            'resourceClass' => $row['resourceClass'],
            'kind' => $row['kind'],
            'label' => $row['label'],
            'username' => $row['username'],
            'createdAt' => self::date($row['createdAt']),
            'modifiedAt' => self::date($row['modifiedAt']),
        ], $this->changeHistoryContributors->findByUser($user, $this->limit + 1));
    }

    private static function date(?\DateTimeInterface $date): ?string
    {
        return $date?->format(\DateTimeInterface::RFC3339_EXTENDED);
    }
}
