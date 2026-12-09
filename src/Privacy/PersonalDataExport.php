<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Privacy;

use ApiPlatform\Metadata\IriConverterInterface;
use Doctrine\ORM\EntityManagerInterface;
use Silverback\ApiComponentsBundle\AuditLog\AuditLogReader;
use Silverback\ApiComponentsBundle\ChangeHistory\Entity\ChangeHistoryEntry;
use Silverback\ApiComponentsBundle\Entity\User\AbstractUser;
use Silverback\ApiComponentsBundle\Mcp\SignIn\AllowedHosts;
use Silverback\ApiComponentsBundle\Mcp\SignIn\Connections;
use Silverback\ApiComponentsBundle\Mcp\SignIn\Entity\AssistantAllowedHost;
use Silverback\ApiComponentsBundle\Mcp\SignIn\Entity\AssistantConnection;
use Silverback\ApiComponentsBundle\RefreshToken\RefreshToken;
use Silverback\ApiComponentsBundle\Security\Session\IdleTimeout;
use Silverback\ApiComponentsBundle\Sso\Entity\SsoIdentity;
use Silverback\ApiComponentsBundle\TwoFactor\Entity\TwoFactorPasskey;
use Silverback\ApiComponentsBundle\TwoFactor\Entity\TwoFactorRecoveryCode;
use Symfony\Component\Security\Core\Role\RoleHierarchyInterface;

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
        private bool $changeHistoryEnabled = false,
        private ?Connections $connections = null,
        private ?AllowedHosts $allowedHosts = null,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function export(AbstractUser $user): array
    {
        $iri = $this->iriConverter->getIriFromResource($user);

        return [
            'exportedAt' => self::date(new \DateTimeImmutable()),
            'user' => $this->profile($user, $iri),
            'sessions' => $this->sessions($user),
            'twoFactor' => $this->twoFactor($user),
            'ssoIdentities' => $this->ssoIdentities($user),
            'assistantConnections' => $this->assistantConnections($user),
            'assistantAllowedHosts' => array_map(static fn (AssistantAllowedHost $host): string => $host->host, $this->allowedHosts?->of($user) ?? []),
            'auditLog' => $this->auditLogReader->aboutUser((string) $user->getId(), $iri),
            'changeHistory' => $this->changeHistory($user),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function profile(AbstractUser $user, string $iri): array
    {
        return [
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
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function sessions(AbstractUser $user): array
    {
        if (null === $this->refreshTokenClass || '' === $this->refreshTokenClass) {
            return [];
        }
        /** @var list<RefreshToken> $tokens */
        $tokens = $this->entityManager->getRepository($this->refreshTokenClass)->findBy(['user' => $user], ['createdAt' => 'DESC'], self::LIMIT);

        return array_map(static fn (RefreshToken $token): array => [
            'createdAt' => self::date($token->getCreatedAt()),
            'expiresAt' => self::date($token->getExpiresAt()),
            'live' => !$token->isExpired(),
        ], $tokens);
    }

    /**
     * @return array<string, mixed>
     */
    private function twoFactor(AbstractUser $user): array
    {
        $passkeys = $this->entityManager->getRepository(TwoFactorPasskey::class)->findBy(['user' => $user], ['createdAt' => 'ASC']);

        return [
            'enabled' => $user->isTwoFactorEnabled(),
            'authenticatorApp' => null !== $user->getTwoFactorSecret(),
            'recoveryCodesRemaining' => $this->entityManager->getRepository(TwoFactorRecoveryCode::class)->count(['user' => $user]),
            'passkeys' => array_map(static fn (TwoFactorPasskey $passkey): array => [
                'name' => $passkey->name,
                'aaguid' => $passkey->aaguid,
                'transports' => $passkey->transports,
                'backupEligible' => $passkey->backupEligible,
                'backupStatus' => $passkey->backupStatus,
                'createdAt' => self::date($passkey->createdAt),
                'lastUsedAt' => self::date($passkey->lastUsedAt),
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
        if (!$this->changeHistoryEnabled) {
            return [];
        }
        $entries = $this->entityManager->getRepository(ChangeHistoryEntry::class)->findBy(['user' => $user], ['sequence' => 'DESC'], self::LIMIT);

        return array_map(static fn (ChangeHistoryEntry $entry): array => [
            'resource' => $entry->resourceIri,
            'resourceClass' => $entry->resourceClass,
            'kind' => $entry->kind,
            'label' => $entry->label,
            'username' => $entry->username,
            'assistant' => null === $entry->agentName ? null : ['id' => $entry->agentId, 'name' => $entry->agentName],
            'changeCount' => $entry->changeCount,
            'createdAt' => self::date($entry->createdAt),
            'modifiedAt' => self::date($entry->modifiedAt),
        ], $entries);
    }

    private static function date(?\DateTimeInterface $date): ?string
    {
        return $date?->format(\DateTimeInterface::RFC3339_EXTENDED);
    }
}
