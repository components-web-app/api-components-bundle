<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Helper\Privacy;

use ApiPlatform\Metadata\Exception\ExceptionInterface;
use ApiPlatform\Metadata\IriConverterInterface;
use ApiPlatform\Metadata\UrlGeneratorInterface;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\ORM\EntityManagerInterface;
use Silverback\ApiComponentsBundle\ChangeHistory\Entity\ChangeHistoryEntry;
use Silverback\ApiComponentsBundle\Entity\User\AbstractUser;
use Silverback\ApiComponentsBundle\Helper\AuditLog\AuditLog;
use Silverback\ApiComponentsBundle\Helper\AuditLog\AuditLogWriter;
use Silverback\ApiComponentsBundle\Security\DerivedKey;

final readonly class UserErasure
{
    public const string PSEUDONYM_PREFIX = 'deleted-user-';
    public const string FORGOTTEN = 'forgotten-user';
    public const int BATCH = 500;
    private const string PSEUDONYM_PURPOSE = 'cwa audit log user pseudonym';

    private string $pseudonymKey;

    /**
     * @param class-string<AbstractUser> $userClass
     */
    public function __construct(
        private EntityManagerInterface $entityManager,
        private AuditLogWriter $auditLogWriter,
        private AuditLog $auditLog,
        private IriConverterInterface $iriConverter,
        private string $userClass,
        #[\SensitiveParameter]
        string $secret,
        private bool $changeHistoryEnabled = false,
    ) {
        $this->pseudonymKey = DerivedKey::from($secret, self::PSEUDONYM_PURPOSE);
    }

    public function pseudonym(string $userId): string
    {
        return self::PSEUDONYM_PREFIX . substr(hash_hmac('sha256', strtolower($userId), $this->pseudonymKey), 0, 16);
    }

    public function auditEntriesLabelled(string $label): int
    {
        [$connection, $table, $columns] = $this->auditLogWriter->table();

        return (int) $connection->createQueryBuilder()
            ->select('COUNT(*)')
            ->from($table)
            ->where($columns['actorUsername'] . ' = :label OR ' . $columns['targetLabel'] . ' = :label OR ' . $columns['impersonatorUsername'] . ' = :label')
            ->setParameter('label', $label)
            ->executeQuery()
            ->fetchOne();
    }

    public function changeHistoryEntriesLabelled(string $label): ?int
    {
        if (!$this->changeHistoryEnabled) {
            return null;
        }

        return (int) $this->entityManager->createQuery(\sprintf('SELECT COUNT(e.id) FROM %s e WHERE e.username = :label', ChangeHistoryEntry::class))
            ->setParameter('label', $label)
            ->getSingleScalarResult();
    }

    /**
     * @return list<string>
     */
    public function changeHistoryIdsOf(AbstractUser $user): array
    {
        if (!$this->changeHistoryEnabled) {
            return [];
        }

        return array_map(static fn (array $row): string => (string) $row['id'], $this->entityManager->createQuery(\sprintf('SELECT e.id FROM %s e WHERE e.user = :user', ChangeHistoryEntry::class))
            ->setParameter('user', $user)
            ->getArrayResult());
    }

    /**
     * @param list<string> $changeHistoryIds
     */
    public function pseudonymise(ErasedUser $user, array $changeHistoryIds = []): void
    {
        if (null !== $user->id) {
            $pseudonym = $this->pseudonym($user->id);
            $this->updateAudit(['actorUsername' => $pseudonym], 'actorId', [$user->id], false);
            $this->updateAudit(['impersonatorUsername' => $pseudonym, 'impersonatorId' => null], 'impersonatorId', [$user->id], false);
            if (null !== $user->iri) {
                $this->updateAudit(['targetLabel' => $pseudonym], 'targetIri', [$user->iri], false);
            }
        }
        if (!$this->changeHistoryEnabled) {
            return;
        }
        $pseudonym = null === $user->id ? self::FORGOTTEN : $this->pseudonym($user->id);
        foreach (array_chunk($changeHistoryIds, self::BATCH) as $ids) {
            $this->entityManager->createQuery(\sprintf('UPDATE %s e SET e.username = :pseudonym, e.agentName = NULL WHERE e.id IN (:ids)', ChangeHistoryEntry::class))
                ->setParameter('pseudonym', $pseudonym)
                ->setParameter('ids', $ids)
                ->execute();
        }
    }

    /**
     * @param list<string> $names
     */
    public function deletedUser(string $id, array $names = []): ErasedUser
    {
        $id = strtolower($id);
        [$connection, $table, $columns] = $this->auditLogWriter->table();
        $recorded = [];
        foreach (['actorId' => 'actorUsername', 'impersonatorId' => 'impersonatorUsername'] as $idField => $nameField) {
            $recorded = [...$recorded, ...$connection->createQueryBuilder()
                ->select('DISTINCT ' . $columns[$nameField])
                ->from($table)
                ->where($columns[$idField] . ' = :id')
                ->andWhere($columns[$nameField] . ' IS NOT NULL')
                ->setParameter('id', $id)
                ->executeQuery()
                ->fetchFirstColumn()];
        }
        $recorded = array_values(array_filter(array_map(strval(...), $recorded), static fn (string $name): bool => !str_starts_with($name, self::PSEUDONYM_PREFIX)));

        return new ErasedUser($id, $this->userIri($id), ErasedUser::names([...$names, ...$recorded]));
    }

    public function deletedUserNamed(string $name): ErasedUser
    {
        [$connection, $table, $columns] = $this->auditLogWriter->table();
        $ids = $connection->createQueryBuilder()
            ->select('DISTINCT ' . $columns['actorId'])
            ->from($table)
            ->where('LOWER(' . $columns['actorUsername'] . ') = LOWER(:name)')
            ->andWhere($columns['actorId'] . ' IS NOT NULL')
            ->setParameter('name', trim($name))
            ->executeQuery()
            ->fetchFirstColumn();

        return 1 === \count($ids) ? $this->deletedUser((string) $ids[0], [$name]) : new ErasedUser(null, null, ErasedUser::names([$name]));
    }

    public function forget(ErasedUser $user): void
    {
        $this->pseudonymise($user);
        $pseudonym = null === $user->id ? self::FORGOTTEN : $this->pseudonym($user->id);
        if ([] !== $user->names) {
            $this->updateAudit(['actorUsername' => $pseudonym], 'actorUsername', $user->names, true);
            $this->updateAudit(['impersonatorUsername' => $pseudonym, 'impersonatorId' => null], 'impersonatorUsername', $user->names, true);
            $this->updateAudit(['targetLabel' => $pseudonym], 'targetLabel', $user->names, true);
            $this->updateAudit([], 'attemptFingerprint', array_map($this->auditLog->fingerprint(...), $user->names), false);
        }
        if ($this->changeHistoryEnabled) {
            $this->forgetInChangeHistory($user, $pseudonym);
        }
    }

    /**
     * @param array<string, ?string> $set
     * @param list<string>           $values
     */
    private function updateAudit(array $set, string $field, array $values, bool $caseInsensitive): void
    {
        [$connection, $table, $columns] = $this->auditLogWriter->table();
        $query = $connection->createQueryBuilder()->update($table);
        foreach ($set as $column => $value) {
            null === $value ? $query->set($columns[$column], 'NULL') : $query->set($columns[$column], ':set_' . $column)->setParameter('set_' . $column, $value);
        }
        foreach (['clientAddress', 'userAgent', 'attemptFingerprint'] as $column) {
            $query->set($columns[$column], 'NULL');
        }
        if ($caseInsensitive) {
            $placeholders = [];
            foreach ($values as $index => $value) {
                $placeholders[] = 'LOWER(:value_' . $index . ')';
                $query->setParameter('value_' . $index, $value);
            }
            $query->where('LOWER(' . $columns[$field] . ') IN (' . implode(', ', $placeholders) . ')');
        } else {
            $query->where($columns[$field] . ' IN (:values)')->setParameter('values', $values, ArrayParameterType::STRING);
        }
        $query->executeStatement();
    }

    private function forgetInChangeHistory(ErasedUser $user, string $pseudonym): void
    {
        if ([] !== $user->names) {
            $placeholders = [];
            $query = $this->entityManager->createQueryBuilder()
                ->update(ChangeHistoryEntry::class, 'e')
                ->set('e.username', ':pseudonym')
                ->set('e.agentName', 'NULL')
                ->setParameter('pseudonym', $pseudonym);
            foreach ($user->names as $index => $name) {
                $placeholders[] = 'LOWER(:name_' . $index . ')';
                $query->setParameter('name_' . $index, $name);
            }
            $query->where('LOWER(e.username) IN (' . implode(', ', $placeholders) . ')')->getQuery()->execute();
        }
        $needles = array_map(mb_strtolower(...), [...$user->names, ...(null === $user->iri ? [] : [$user->iri])]);
        if ([] === $needles) {
            return;
        }
        for ($offset = 0;; $offset += self::BATCH) {
            $rows = $this->entityManager->createQuery(\sprintf('SELECT e.id, e.before, e.after, e.restoredFrom FROM %s e ORDER BY e.id ASC', ChangeHistoryEntry::class))
                ->setFirstResult($offset)
                ->setMaxResults(self::BATCH)
                ->getArrayResult();
            foreach ($rows as $row) {
                $changed = [];
                foreach (['before', 'after', 'restoredFrom'] as $field) {
                    $scrubbed = self::scrub($row[$field], $needles);
                    if ($scrubbed !== $row[$field]) {
                        $changed[$field] = $scrubbed;
                    }
                }
                if ([] === $changed) {
                    continue;
                }
                $update = $this->entityManager->createQueryBuilder()->update(ChangeHistoryEntry::class, 'e')->where('e.id = :id')->setParameter('id', $row['id']);
                foreach ($changed as $field => $value) {
                    $update->set('e.' . $field, ':' . $field)->setParameter($field, $value, 'json');
                }
                $update->getQuery()->execute();
            }
            if (\count($rows) < self::BATCH) {
                return;
            }
        }
    }

    /**
     * @param list<string> $needles
     */
    private static function scrub(mixed $value, array $needles): mixed
    {
        if (\is_string($value)) {
            return \in_array(mb_strtolower(trim($value)), $needles, true) ? null : $value;
        }
        if (\is_array($value)) {
            return array_map(static fn (mixed $item): mixed => self::scrub($item, $needles), $value);
        }

        return $value;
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
