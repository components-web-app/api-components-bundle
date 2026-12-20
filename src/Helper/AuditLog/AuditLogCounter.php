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

use Cwa\ApiBundle\Repository\AuditLog\AuditLogEntryRepository;
use Psr\Clock\ClockInterface;

/**
 * @phpstan-type Value array{value: ?string, count: int}
 * @phpstan-type Bucket array{from: string, to: string, success: int, failure: int, timedOut: int}
 * @phpstan-type Counts array{totalItems: int, failures: int, timedOut: int, from: ?string, to: ?string, buckets: list<Bucket>, values: array{event: list<Value>, outcome: list<Value>, source: list<Value>, clientAddress: list<Value>, actor: list<array{value: ?string, label: ?string, count: int}>}}
 */
final readonly class AuditLogCounter
{
    public const int DEFAULT_BUCKETS = 30;
    public const int MAX_BUCKETS = 60;
    public const int TOP = 10;

    public function __construct(
        private AuditLogEntryRepository $repository,
        private AuditLogReader $reader,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @return Counts
     */
    public function count(AuditLogFilters $filters, int $buckets): array
    {
        $totals = $this->repository->totals($filters);
        $from = $filters->after ?? $totals['first'];
        $to = $filters->before ?? (null === $filters->after ? $totals['last'] : max($this->clock->now(), $filters->after));

        return [
            'totalItems' => $totals['total'],
            'failures' => $totals['failures'],
            'timedOut' => $totals['timedOut'],
            'from' => self::format($from),
            'to' => self::format($to),
            'buckets' => null === $from || null === $to ? [] : $this->buckets($filters, $from->getTimestamp(), $to->getTimestamp(), $buckets),
            'values' => [
                'event' => $this->values($filters, 'event', \count(AuditLog::EVENTS)),
                'outcome' => $this->values($filters, 'outcome'),
                'source' => $this->values($filters, 'source'),
                'clientAddress' => $this->values($filters, 'clientAddress'),
                'actor' => $this->actors($filters),
            ],
        ];
    }

    /**
     * @return list<Bucket>
     */
    private function buckets(AuditLogFilters $filters, int $from, int $to, int $count): array
    {
        if ($to < $from) {
            return [];
        }
        $count = max(1, min($count, $to - $from));
        $bounds = array_map(static fn (int $index): \DateTimeImmutable => new \DateTimeImmutable('@' . ($from + intdiv(($to - $from) * $index, $count))), range(0, $count));
        $counts = $this->repository->countByPeriod($filters, \array_slice($bounds, 1, -1));

        $buckets = [];
        for ($index = 0; $index < $count; ++$index) {
            $timedOut = $counts[$index][AuditLogEntryRepository::TIMED_OUT] ?? 0;
            $buckets[] = [
                'from' => (string) self::format($bounds[$index]),
                'to' => (string) self::format($bounds[$index + 1]),
                'success' => $counts[$index][AuditLog::SUCCESS] ?? 0,
                'failure' => ($counts[$index][AuditLog::FAILURE] ?? 0) + $timedOut,
                'timedOut' => $timedOut,
            ];
        }

        return $buckets;
    }

    /**
     * @return list<array{value: string, count: int}>
     */
    private function values(AuditLogFilters $filters, string $field, int $limit = self::TOP): array
    {
        return $this->repository->countByValue($filters->withoutIncluded($field), $field, $limit);
    }

    /**
     * @return list<array{value: ?string, label: ?string, count: int}>
     */
    private function actors(AuditLogFilters $filters): array
    {
        $actors = $this->values($filters, 'actorId');
        $names = $this->repository->latestActorNames($filters->withIncluded('actorId', array_column($actors, 'value')));

        return array_map(fn (array $actor): array => ['value' => $this->reader->userIri($actor['value']), 'label' => $names[$actor['value']] ?? null, 'count' => $actor['count']], $actors);
    }

    private static function format(?\DateTimeImmutable $time): ?string
    {
        return null === $time ? null : AuditLogEntryRepository::utc($time)->format(\DateTimeInterface::RFC3339);
    }
}
