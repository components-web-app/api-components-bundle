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

use ApiPlatform\Metadata\Exception\ExceptionInterface;
use ApiPlatform\Metadata\IriConverterInterface;
use ApiPlatform\Metadata\UrlGeneratorInterface;
use Cwa\ApiBundle\Entity\User\AbstractUser;
use Cwa\ApiBundle\Helper\AuditLog\AuditLog;
use Cwa\ApiBundle\Repository\AuditLog\AuditLogEntryRepository;
use Cwa\ApiBundle\Repository\ChangeHistory\ChangeHistoryContributorRepository;
use Cwa\ApiBundle\Repository\ChangeHistory\ChangeHistoryEntryRepository;
use Cwa\ApiBundle\Security\DerivedKey;

final readonly class UserErasure
{
    public const string PSEUDONYM_PREFIX = 'deleted-user-';
    public const string FORGOTTEN = 'forgotten-user';
    private const string PSEUDONYM_PURPOSE = 'cwa audit log user pseudonym';

    private string $pseudonymKey;

    /**
     * @param class-string<AbstractUser> $userClass
     */
    public function __construct(
        private AuditLogEntryRepository $auditLogStore,
        private AuditLog $auditLog,
        private IriConverterInterface $iriConverter,
        private string $userClass,
        #[\SensitiveParameter]
        string $secret,
        private ?ChangeHistoryEntryRepository $changeHistory = null,
        private ?ChangeHistoryContributorRepository $changeHistoryContributors = null,
    ) {
        $this->pseudonymKey = DerivedKey::from($secret, self::PSEUDONYM_PURPOSE);
    }

    public function pseudonym(string $userId): string
    {
        return self::PSEUDONYM_PREFIX . substr(hash_hmac('sha256', strtolower($userId), $this->pseudonymKey), 0, 16);
    }

    public function auditEntriesLabelled(string $label): int
    {
        return $this->auditLogStore->countLabelled($label);
    }

    public function changeHistoryEntriesLabelled(string $label): ?int
    {
        return $this->changeHistory?->countByUsername($label);
    }

    public function changeHistoryContributionsLabelled(string $label): ?int
    {
        return $this->changeHistoryContributors?->countByUsername($label);
    }

    /**
     * @return list<string>
     */
    public function changeHistoryIdsOf(AbstractUser $user): array
    {
        return $this->changeHistory?->idsByUser($user) ?? [];
    }

    /**
     * @return list<string>
     */
    public function changeHistoryContributionIdsOf(AbstractUser $user): array
    {
        return $this->changeHistoryContributors?->idsByUser($user) ?? [];
    }

    /**
     * @param list<string> $changeHistoryIds
     * @param list<string> $contributionIds
     */
    public function pseudonymise(ErasedUser $user, array $changeHistoryIds = [], array $contributionIds = []): void
    {
        if (null !== $user->id) {
            $pseudonym = $this->pseudonym($user->id);
            $this->auditLogStore->pseudonymise(['actorUsername' => $pseudonym], 'actorId', [$user->id]);
            $this->auditLogStore->pseudonymise(['impersonatorUsername' => $pseudonym, 'impersonatorId' => null], 'impersonatorId', [$user->id]);
            if (null !== $user->iri) {
                $this->auditLogStore->pseudonymise(['targetLabel' => $pseudonym], 'targetIri', [$user->iri]);
            }
        }
        $this->changeHistory?->pseudonymise($changeHistoryIds, null === $user->id ? self::FORGOTTEN : $this->pseudonym($user->id));
        $this->changeHistoryContributors?->pseudonymise($contributionIds, null === $user->id ? self::FORGOTTEN : $this->pseudonym($user->id));
    }

    /**
     * @param list<string> $names
     */
    public function deletedUser(string $id, array $names = []): ErasedUser
    {
        $id = strtolower($id);
        $recorded = array_values(array_filter($this->auditLogStore->namesRecordedFor($id), static fn (string $name): bool => !str_starts_with($name, self::PSEUDONYM_PREFIX)));

        return new ErasedUser($id, $this->userIri($id), ErasedUser::names([...$names, ...$recorded]));
    }

    public function deletedUserNamed(string $name): ErasedUser
    {
        $ids = $this->auditLogStore->actorIdsNamed($name);

        return 1 === \count($ids) ? $this->deletedUser($ids[0], [$name]) : new ErasedUser(null, null, ErasedUser::names([$name]));
    }

    public function forget(ErasedUser $user): void
    {
        $this->pseudonymise($user);
        $pseudonym = null === $user->id ? self::FORGOTTEN : $this->pseudonym($user->id);
        if ([] !== $user->names) {
            $this->auditLogStore->pseudonymise(['actorUsername' => $pseudonym], 'actorUsername', $user->names, true);
            $this->auditLogStore->pseudonymise(['impersonatorUsername' => $pseudonym, 'impersonatorId' => null], 'impersonatorUsername', $user->names, true);
            $this->auditLogStore->pseudonymise(['targetLabel' => $pseudonym], 'targetLabel', $user->names, true);
            $this->auditLogStore->pseudonymise([], 'attemptFingerprint', array_map($this->auditLog->fingerprint(...), $user->names));
        }
        if ([] !== $user->names) {
            $this->changeHistory?->pseudonymiseNamed($user->names, $pseudonym);
            $this->changeHistoryContributors?->pseudonymiseNamed($user->names, $pseudonym);
        }
        $needles = array_map(mb_strtolower(...), [...$user->names, ...(null === $user->iri ? [] : [$user->iri])]);
        if ([] !== $needles) {
            $this->changeHistory?->scrubValues($needles);
        }
    }

    private function userIri(string $id): ?string
    {
        try {
            return $this->iriConverter->getIriFromResource($this->userClass, UrlGeneratorInterface::ABS_PATH, null, ['uri_variables' => ['id' => $id]]);
        } catch (ExceptionInterface) {
            return null;
        }
    }
}
