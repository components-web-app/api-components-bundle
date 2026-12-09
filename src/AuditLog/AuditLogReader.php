<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\AuditLog;

use ApiPlatform\Metadata\Exception\ExceptionInterface;
use ApiPlatform\Metadata\IriConverterInterface;
use ApiPlatform\Metadata\UrlGeneratorInterface;
use Doctrine\DBAL\Query\QueryBuilder;
use Doctrine\DBAL\Types\Types;
use Ramsey\Uuid\Uuid;
use Silverback\ApiComponentsBundle\Entity\User\AbstractUser;

/**
 * @phpstan-type Entry array{id: string, createdAt: string, event: string, outcome: string, reason: ?string, source: string, actor: ?array{'@id': ?string, username: ?string}, assistant: ?array{id: ?string, name: ?string}, target: ?array{'@id': ?string, type: ?string, label: ?string}, clientAddress: ?string, userAgent: ?string, attemptFingerprint: ?string}
 */
final class AuditLogReader
{
    public const int PER_PAGE = 50;
    public const int EXPORT_LIMIT = 10000;

    /**
     * @param class-string<AbstractUser> $userClass
     */
    public function __construct(
        private readonly AuditLogWriter $writer,
        private readonly IriConverterInterface $iriConverter,
        private readonly string $userClass,
    ) {
    }

    /**
     * @return array{totalItems: int, entries: list<Entry>}
     */
    public function list(AuditLogFilters $filters, int $page): array
    {
        [$connection, $table, $columns] = $this->writer->table();
        $query = $connection->createQueryBuilder()->from($table);
        $this->applyFilters($query, $columns, $filters);
        $total = (int) (clone $query)->select('COUNT(*)')->executeQuery()->fetchOne();
        $rows = $query->select('*')
            ->orderBy($columns['sequence'], 'DESC')
            ->addOrderBy($columns['id'], 'DESC')
            ->setFirstResult(($page - 1) * self::PER_PAGE)
            ->setMaxResults(self::PER_PAGE)
            ->executeQuery()
            ->fetchAllAssociative();

        return ['totalItems' => $total, 'entries' => array_map(fn (array $row): array => $this->entry($row, $columns), $rows)];
    }

    /**
     * @return list<Entry>
     */
    public function aboutUser(string $userId, string $userIri, int $limit = self::EXPORT_LIMIT): array
    {
        [$connection, $table, $columns] = $this->writer->table();
        $rows = $connection->createQueryBuilder()
            ->select('*')
            ->from($table)
            ->where($columns['actorId'] . ' = :id OR ' . $columns['targetIri'] . ' = :iri')
            ->setParameter('id', strtolower($userId))
            ->setParameter('iri', $userIri)
            ->orderBy($columns['sequence'], 'DESC')
            ->addOrderBy($columns['id'], 'DESC')
            ->setMaxResults($limit)
            ->executeQuery()
            ->fetchAllAssociative();

        return array_map(fn (array $row): array => $this->entry($row, $columns), $rows);
    }

    public function userIdFromIri(string $iri): ?string
    {
        try {
            $user = $this->iriConverter->getResourceFromIri($iri, ['fetch_data' => false]);
        } catch (ExceptionInterface) {
            return null;
        }

        return $user instanceof AbstractUser && null !== $user->getId() ? strtolower((string) $user->getId()) : null;
    }

    /**
     * @param array<string, string> $columns
     */
    private function applyFilters(QueryBuilder $query, array $columns, AuditLogFilters $filters): void
    {
        foreach (['actorId' => $filters->actorId, 'event' => $filters->event, 'targetIri' => $filters->targetIri, 'outcome' => $filters->outcome] as $field => $value) {
            if (null !== $value) {
                $query->andWhere($columns[$field] . ' = :' . $field)->setParameter($field, $value);
            }
        }
        if (null !== $filters->after) {
            $query->andWhere($columns['createdAt'] . ' >= :after')->setParameter('after', AuditLogWriter::utc($filters->after), Types::DATETIME_IMMUTABLE);
        }
        if (null !== $filters->before) {
            $query->andWhere($columns['createdAt'] . ' <= :before')->setParameter('before', AuditLogWriter::utc($filters->before), Types::DATETIME_IMMUTABLE);
        }
    }

    /**
     * @param array<string, mixed>  $row
     * @param array<string, string> $columns
     *
     * @return Entry
     */
    private function entry(array $row, array $columns): array
    {
        [$connection] = $this->writer->table();
        $stored = $connection->convertToPHPValue($row[$columns['createdAt']], Types::DATETIME_IMMUTABLE);
        \assert($stored instanceof \DateTimeImmutable);
        $createdAt = new \DateTimeImmutable($stored->format('Y-m-d H:i:s'), new \DateTimeZone('UTC'));
        $value = static fn (string $field): ?string => null === $row[$columns[$field]] ? null : (string) $row[$columns[$field]];
        $actorId = $value('actorId');

        return [
            'id' => (string) $row[$columns['id']],
            'createdAt' => $createdAt->format(\DateTimeInterface::RFC3339),
            'event' => (string) $row[$columns['event']],
            'outcome' => (string) $row[$columns['outcome']],
            'reason' => $value('reason'),
            'source' => (string) $row[$columns['source']],
            'actor' => null === $actorId && null === $value('actorUsername') ? null : ['@id' => null === $actorId ? null : $this->userIri($actorId), 'username' => $value('actorUsername')],
            'assistant' => null === $value('assistantId') ? null : ['id' => $value('assistantId'), 'name' => $value('assistantName')],
            'target' => null === $value('targetIri') && null === $value('targetType') ? null : ['@id' => $value('targetIri'), 'type' => $value('targetType'), 'label' => $value('targetLabel')],
            'clientAddress' => $value('clientAddress'),
            'userAgent' => $value('userAgent'),
            'attemptFingerprint' => $value('attemptFingerprint'),
        ];
    }

    private function userIri(string $id): ?string
    {
        $iri = null;
        if (Uuid::isValid($id)) {
            try {
                $iri = $this->iriConverter->getIriFromResource($this->userClass, UrlGeneratorInterface::ABS_PATH, null, ['uri_variables' => ['id' => $id]]);
            } catch (ExceptionInterface) {
            }
        }

        return $iri;
    }
}
