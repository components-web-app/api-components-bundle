<?php

/*
 * This file is part of the CWA API Bundle
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Cwa\ApiBundle\Helper\AuditLog;

use ApiPlatform\Metadata\Exception\ExceptionInterface;
use ApiPlatform\Metadata\IriConverterInterface;
use ApiPlatform\Metadata\UrlGeneratorInterface;
use Cwa\ApiBundle\Entity\User\AbstractUser;
use Cwa\ApiBundle\Repository\AuditLog\AuditLogEntryRepository;
use Doctrine\DBAL\Types\Types;
use Ramsey\Uuid\Uuid;

/**
 * @phpstan-import-type Row from AuditLogEntryRepository
 *
 * @phpstan-type Entry array{id: string, createdAt: string, event: string, outcome: string, reason: ?string, source: string, actor: ?array{'@id': ?string, username: ?string}, assistant: ?array{id: ?string, name: ?string}, target: ?array{'@id': ?string, type: ?string, label: ?string}, clientAddress: ?string, userAgent: ?string, attemptFingerprint: ?string, impersonatedBy: ?array{'@id': ?string, label: ?string}}
 */
final class AuditLogReader
{
    public const int PER_PAGE = 50;
    public const int EXPORT_LIMIT = 10000;
    private const array OPTIONAL_FIELDS = ['reason', 'actorId', 'actorUsername', 'assistantId', 'assistantName', 'targetIri', 'targetType', 'targetLabel', 'clientAddress', 'userAgent', 'attemptFingerprint', 'impersonatorId', 'impersonatorUsername'];

    /**
     * @param class-string<AbstractUser> $userClass
     */
    public function __construct(
        private readonly AuditLogEntryRepository $store,
        private readonly IriConverterInterface $iriConverter,
        private readonly string $userClass,
    ) {
    }

    /**
     * @return array{totalItems: int, entries: list<Entry>}
     */
    public function list(AuditLogFilters $filters, int $page): array
    {
        [$total, $rows] = $this->store->findPage($filters, ($page - 1) * self::PER_PAGE, self::PER_PAGE);

        return ['totalItems' => $total, 'entries' => array_map($this->entry(...), $rows)];
    }

    /**
     * @return list<Entry>
     */
    public function aboutUser(string $userId, string $userIri, int $limit = self::EXPORT_LIMIT): array
    {
        return array_map($this->entry(...), $this->store->findAboutUser($userId, $userIri, $limit));
    }

    /**
     * @return iterable<Entry>
     */
    public function newest(AuditLogFilters $filters, int $limit): iterable
    {
        foreach ($this->store->iterateNewest($filters, $limit) as $row) {
            yield $this->entry($row);
        }
    }

    /**
     * @return array{int, string}|null
     */
    public function position(string $id): ?array
    {
        return $this->store->findPosition($id);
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
     * @return Entry
     */
    public function normalize(WrittenAuditLogEntry $written): array
    {
        $record = $written->record;

        return $this->shape($written->id, $written->createdAt, $record->event, $record->outcome, $record->source, [
            'reason' => $record->reason,
            'actorId' => $record->actorId,
            'actorUsername' => $record->actorUsername,
            'assistantId' => $record->assistantId,
            'assistantName' => $record->assistantName,
            'targetIri' => $record->targetIri,
            'targetType' => $record->targetType,
            'targetLabel' => $record->targetLabel,
            'clientAddress' => $record->clientAddress,
            'userAgent' => $record->userAgent,
            'attemptFingerprint' => $record->attemptFingerprint,
            'impersonatorId' => $record->impersonatorId,
            'impersonatorUsername' => $record->impersonatorUsername,
        ]);
    }

    /**
     * @param Row $row
     *
     * @return Entry
     */
    private function entry(array $row): array
    {
        [$connection] = $this->store->table();
        $stored = $connection->convertToPHPValue($row['createdAt'], Types::DATETIME_IMMUTABLE);
        \assert($stored instanceof \DateTimeImmutable);
        $values = [];
        foreach (self::OPTIONAL_FIELDS as $field) {
            $values[$field] = null === $row[$field] ? null : (string) $row[$field];
        }

        return $this->shape((string) $row['id'], $stored, (string) $row['event'], (string) $row['outcome'], (string) $row['source'], $values);
    }

    /**
     * @param array<string, ?string> $value
     *
     * @return Entry
     */
    private function shape(string $id, \DateTimeImmutable $stored, string $event, string $outcome, string $source, array $value): array
    {
        $createdAt = new \DateTimeImmutable($stored->format('Y-m-d H:i:s'), new \DateTimeZone('UTC'));
        $actorId = $value['actorId'];

        return [
            'id' => $id,
            'createdAt' => $createdAt->format(\DateTimeInterface::RFC3339),
            'event' => $event,
            'outcome' => $outcome,
            'reason' => $value['reason'],
            'source' => $source,
            'actor' => null === $actorId && null === $value['actorUsername'] ? null : ['@id' => null === $actorId ? null : $this->userIri($actorId), 'username' => $value['actorUsername']],
            'assistant' => null === $value['assistantId'] ? null : ['id' => $value['assistantId'], 'name' => $value['assistantName']],
            'target' => null === $value['targetIri'] && null === $value['targetType'] ? null : ['@id' => $value['targetIri'], 'type' => $value['targetType'], 'label' => $value['targetLabel']],
            'clientAddress' => $value['clientAddress'],
            'userAgent' => $value['userAgent'],
            'attemptFingerprint' => $value['attemptFingerprint'],
            'impersonatedBy' => null === $value['impersonatorId'] && null === $value['impersonatorUsername'] ? null : ['@id' => null === $value['impersonatorId'] ? null : $this->userIri($value['impersonatorId']), 'label' => $value['impersonatorUsername']],
        ];
    }

    public function userIri(string $id): ?string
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
