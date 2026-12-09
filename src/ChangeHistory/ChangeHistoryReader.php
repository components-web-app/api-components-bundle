<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\ChangeHistory;

use ApiPlatform\Metadata\Exception\ExceptionInterface;
use ApiPlatform\Metadata\IriConverterInterface;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use Ramsey\Uuid\Uuid;
use Silverback\ApiComponentsBundle\Entity\User\AbstractUser;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

final readonly class ChangeHistoryReader
{
    public const int PER_PAGE = 30;
    public const array UNDOABLE = [ChangeHistoryRecorder::UPDATE, ChangeHistoryRecorder::PUBLISH, ChangeHistoryRecorder::SCHEDULE, ChangeHistoryRecorder::MOVE, ChangeHistoryRecorder::REORDER];
    public const array KINDS = [ChangeHistoryRecorder::CREATE, ...self::UNDOABLE, ChangeHistoryRecorder::DELETE];

    /**
     * @param class-string<AbstractUser> $userClass
     */
    public function __construct(
        private ChangeHistoryWriter $writer,
        private ManagerRegistry $registry,
        private IriConverterInterface $iriConverter,
        private UrlGeneratorInterface $urlGenerator,
        private string $userClass,
        private FieldAccess $fieldAccess,
    ) {
    }

    /**
     * @return array{totalItems: int, entries: list<array<string, mixed>>}
     */
    public function list(?string $resource, ?string $userIri, ?string $kind, int $page): array
    {
        [$connection, $table, $columns] = $this->writer->table();
        $query = $connection->createQueryBuilder()->from($table);
        if (null !== $resource) {
            $query->andWhere($columns['resourceIri'] . ' = :resource')->setParameter('resource', $resource);
        }
        if (null !== $kind) {
            $query->andWhere($columns['kind'] . ' = :kind')->setParameter('kind', $kind);
        }
        if (null !== $userIri) {
            $userId = $this->userId($userIri);
            if (null === $userId) {
                return ['totalItems' => 0, 'entries' => []];
            }
            $query->andWhere($columns['user'] . ' = :user')->setParameter('user', $userId);
        }
        $total = (int) (clone $query)->select('COUNT(*)')->executeQuery()->fetchOne();
        $rows = $query->select('*')
            ->orderBy($columns['sequence'], 'DESC')
            ->setFirstResult(($page - 1) * self::PER_PAGE)
            ->setMaxResults(self::PER_PAGE)
            ->executeQuery()
            ->fetchAllAssociative();

        return ['totalItems' => $total, 'entries' => array_map(fn (array $row): array => $this->entry($row, $columns, $connection), $rows)];
    }

    /**
     * @return array<string, mixed>|null
     */
    public function find(string $id, bool $unfiltered = false): ?array
    {
        [$connection, $table, $columns] = $this->writer->table();
        $query = $connection->createQueryBuilder();
        $row = $query->select('*')->from($table)->where($columns['id'] . ' = :id')->setParameter('id', $id)->executeQuery()->fetchAssociative();

        return false === $row ? null : $this->entry($row, $columns, $connection, $unfiltered);
    }

    /**
     * @param array<string, mixed>  $row
     * @param array<string, string> $columns
     *
     * @return array<string, mixed>
     */
    private function entry(array $row, array $columns, Connection $connection, bool $unfiltered = false): array
    {
        $userId = $row[$columns['user']];
        $agentId = $row[$columns['agentId']];
        $before = $connection->convertToPHPValue($row[$columns['before']], Types::JSON);
        $after = $connection->convertToPHPValue($row[$columns['after']], Types::JSON);
        $kind = $row[$columns['kind']];
        $withheld = $this->fieldAccess->denied((string) $row[$columns['resourceClass']], array_values(array_unique([...array_keys($before ?? []), ...array_keys($after ?? [])])));
        if (!$unfiltered && [] !== $withheld) {
            $before = null === $before ? null : array_diff_key($before, array_flip($withheld));
            $after = null === $after ? null : array_diff_key($after, array_flip($withheld));
        }

        $entry = [
            '@id' => $this->urlGenerator->generate(ChangeHistoryRouteLoader::ENTRY, ['id' => strtolower((string) $row[$columns['id']])]),
            'id' => strtolower((string) $row[$columns['id']]),
            'resource' => $row[$columns['resourceIri']],
            'resourceType' => substr(strrchr('\\' . $row[$columns['resourceClass']], '\\'), 1),
            'kind' => $kind,
            'label' => $row[$columns['label']],
            'user' => null === $userId && null === $row[$columns['username']] ? null : ['@id' => null === $userId ? null : $this->userIri((string) $userId), 'username' => $row[$columns['username']]],
            'agent' => null === $agentId ? null : ['id' => $agentId, 'name' => $row[$columns['agentName']]],
            'changeCount' => (int) $row[$columns['changeCount']],
            'createdAt' => $connection->convertToPHPValue($row[$columns['createdAt']], Types::DATETIME_IMMUTABLE)->format(\DATE_ATOM),
            'modifiedAt' => $connection->convertToPHPValue($row[$columns['modifiedAt']], Types::DATETIME_IMMUTABLE)->format(\DATE_ATOM),
            'before' => self::object($before),
            'after' => self::object($after),
            'canUndo' => \in_array($kind, self::UNDOABLE, true) && !Snapshots::hasOmitted($before) && [] === $withheld,
        ];

        return $unfiltered ? $entry + ['withheld' => $withheld] : $entry;
    }

    /**
     * @param array<string, mixed>|null $values
     *
     * @return array<string, mixed>|\stdClass|null
     */
    private static function object(?array $values): array|\stdClass|null
    {
        return [] === $values ? new \stdClass() : $values;
    }

    private function userIri(string $id): ?string
    {
        $entityManager = $this->registry->getManagerForClass($this->userClass);
        if (!$entityManager instanceof EntityManagerInterface) {
            return null;
        }
        try {
            return $this->iriConverter->getIriFromResource($entityManager->getReference($this->userClass, Uuid::fromString($id)));
        } catch (ExceptionInterface) {
            return null;
        }
    }

    private function userId(string $iri): ?string
    {
        try {
            $user = $this->iriConverter->getResourceFromIri($iri, ['fetch_data' => false]);
        } catch (ExceptionInterface) {
            return null;
        }

        return $user instanceof AbstractUser && null !== $user->getId() ? (string) $user->getId() : null;
    }
}
