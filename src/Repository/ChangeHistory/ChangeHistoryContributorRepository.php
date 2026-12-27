<?php

/*
 * This file is part of the CWA API Bundle
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Cwa\ApiBundle\Repository\ChangeHistory;

use Cwa\ApiBundle\ChangeHistory\Entity\ChangeHistoryContributor;
use Cwa\ApiBundle\Entity\User\AbstractUser;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\Persistence\ManagerRegistry;
use Ramsey\Uuid\Uuid;

/**
 * @phpstan-type Contributor array{id: string, username: ?string}
 *
 * @extends ServiceEntityRepository<ChangeHistoryContributor>
 */
class ChangeHistoryContributorRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, ChangeHistoryContributor::class);
    }

    /**
     * @param list<Contributor> $contributors
     */
    public function addMissing(string $entryId, array $contributors): void
    {
        [$connection, $table, $columns] = $this->table();
        $stored = array_map(static fn (mixed $id): string => strtolower((string) $id), $connection->createQueryBuilder()
            ->select($columns['user'])
            ->from($table)
            ->where($columns['entry'] . ' = :entry')
            ->setParameter('entry', $entryId)
            ->executeQuery()
            ->fetchFirstColumn());
        foreach ($contributors as $contributor) {
            if (\in_array(strtolower($contributor['id']), $stored, true)) {
                continue;
            }
            $connection->insert($table, [
                $columns['id'] => Uuid::uuid4()->toString(),
                $columns['entry'] => $entryId,
                $columns['user'] => $contributor['id'],
                $columns['username'] => null === $contributor['username'] ? null : mb_substr($contributor['username'], 0, 255),
            ]);
            $stored[] = strtolower($contributor['id']);
        }
    }

    /**
     * @param list<string> $entryIds
     *
     * @return array<string, list<array{user: ?string, username: ?string}>> keyed by the entry's id in lower case
     */
    public function findByEntries(array $entryIds): array
    {
        if ([] === $entryIds) {
            return [];
        }
        [$connection, $table, $columns] = $this->table();
        $rows = $connection->createQueryBuilder()
            ->select($columns['entry'], $columns['user'], $columns['username'])
            ->from($table)
            ->where($columns['entry'] . ' IN (:entries)')
            ->setParameter('entries', $entryIds, ArrayParameterType::STRING)
            ->orderBy($columns['username'])
            ->addOrderBy($columns['id'])
            ->executeQuery()
            ->fetchAllAssociative();
        $contributors = [];
        foreach ($rows as $row) {
            $contributors[strtolower((string) $row[$columns['entry']])][] = [
                'user' => null === $row[$columns['user']] ? null : (string) $row[$columns['user']],
                'username' => $row[$columns['username']],
            ];
        }

        return $contributors;
    }

    /**
     * @return list<string>
     */
    public function idsByUser(AbstractUser $user): array
    {
        return array_map(static fn (array $row): string => (string) $row['id'], $this->getEntityManager()->createQuery(\sprintf('SELECT c.id FROM %s c WHERE c.user = :user', ChangeHistoryContributor::class))
            ->setParameter('user', $user)
            ->getArrayResult());
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function findByUser(AbstractUser $user, int $limit): array
    {
        return $this->getEntityManager()->createQuery(\sprintf('SELECT e.resourceIri, e.resourceClass, e.kind, e.label, c.username, e.createdAt, e.modifiedAt FROM %s c JOIN c.entry e WHERE c.user = :user ORDER BY e.sequence DESC, e.id DESC', ChangeHistoryContributor::class))
            ->setParameter('user', $user)
            ->setMaxResults($limit)
            ->getArrayResult();
    }

    public function countByUsername(string $username): int
    {
        return (int) $this->getEntityManager()->createQuery(\sprintf('SELECT COUNT(c.id) FROM %s c WHERE c.username = :label', ChangeHistoryContributor::class))
            ->setParameter('label', $username)
            ->getSingleScalarResult();
    }

    /**
     * @param list<string> $ids
     */
    public function pseudonymise(array $ids, string $pseudonym): void
    {
        foreach (array_chunk($ids, ChangeHistoryEntryRepository::BATCH) as $chunk) {
            $this->getEntityManager()->createQuery(\sprintf('UPDATE %s c SET c.username = :pseudonym WHERE c.id IN (:ids)', ChangeHistoryContributor::class))
                ->setParameter('pseudonym', $pseudonym)
                ->setParameter('ids', $chunk)
                ->execute();
        }
    }

    /**
     * @param list<string> $names
     */
    public function pseudonymiseNamed(array $names, string $pseudonym): void
    {
        if ([] === $names) {
            return;
        }
        $placeholders = [];
        $query = $this->getEntityManager()->createQueryBuilder()
            ->update(ChangeHistoryContributor::class, 'c')
            ->set('c.username', ':pseudonym')
            ->setParameter('pseudonym', $pseudonym);
        foreach ($names as $index => $name) {
            $placeholders[] = 'LOWER(:name_' . $index . ')';
            $query->setParameter('name_' . $index, $name);
        }
        $query->where('LOWER(c.username) IN (' . implode(', ', $placeholders) . ')')->getQuery()->execute();
    }

    /**
     * @return array{Connection, string, array{id: string, entry: string, user: string, username: string}}
     */
    public function table(): array
    {
        $entityManager = $this->getEntityManager();
        $metadata = $entityManager->getClassMetadata(ChangeHistoryContributor::class);

        return [$entityManager->getConnection(), $metadata->getTableName(), [
            'id' => $metadata->getColumnName('id'),
            'entry' => $metadata->getSingleAssociationJoinColumnName('entry'),
            'user' => $metadata->getSingleAssociationJoinColumnName('user'),
            'username' => $metadata->getColumnName('username'),
        ]];
    }
}
