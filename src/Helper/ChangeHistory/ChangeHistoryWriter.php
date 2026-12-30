<?php

/*
 * This file is part of the CWA API Bundle
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Cwa\ApiBundle\Helper\ChangeHistory;

use Cwa\ApiBundle\Repository\ChangeHistory\ChangeHistoryContributorRepository;
use Cwa\ApiBundle\Repository\ChangeHistory\ChangeHistoryEntryRepository;
use Doctrine\DBAL\Exception as DBALException;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Ramsey\Uuid\Uuid;

/**
 * @phpstan-import-type Change from ChangeHistoryRecorder
 * @phpstan-import-type Author from ChangeHistoryRecorder
 */
final readonly class ChangeHistoryWriter
{
    public const string MERGE_WINDOW = '-15 minutes';

    public function __construct(
        private ChangeHistoryEntryRepository $repository,
        private ChangeHistoryContributorRepository $contributors,
        private ClockInterface $clock,
        private ?LoggerInterface $logger = null,
    ) {
    }

    /**
     * @param list<Change> $changes
     * @param Author       $author
     */
    public function write(array $changes, array $author, bool $merge): void
    {
        $now = $this->clock->now();
        try {
            foreach ($changes as $change) {
                $entryId = $merge && ChangeHistoryRecorder::UPDATE === $change['kind'] && !isset($change['newDraft']) ? $this->merged($change, $author, $now) : null;
                if (null === $entryId) {
                    $entryId = Uuid::uuid4()->toString();
                    $this->repository->insert($entryId, $change, $author, self::sequence($now), $now);
                }
                if ([] !== ($author['contributors'] ?? [])) {
                    $this->contributors->addMissing($entryId, $author['contributors']);
                }
            }
        } catch (DBALException $exception) {
            $this->logger?->error('The change history could not be written: {message}', ['message' => $exception->getMessage(), 'exception' => $exception]);
        }
    }

    private static function sequence(\DateTimeImmutable $now): int
    {
        static $last = 0;
        $last = max($last + 1, (int) $now->format('Uu'), (int) (microtime(true) * 1000000));

        return $last;
    }

    /**
     * @param Change $change
     * @param Author $author
     */
    private function merged(array $change, array $author, \DateTimeImmutable $now): ?string
    {
        $latest = $this->repository->findLatestToMerge($change['resourceIri']);
        if (null === $latest || ChangeHistoryRecorder::UPDATE !== $latest['kind'] || strtolower((string) ($change['resourceId'] ?? '')) !== strtolower((string) $latest['resourceId'])) {
            return null;
        }
        $isSamePerson = null === $author['userId'] ? null === $latest['user'] && $author['username'] === $latest['username'] : strtolower($author['userId']) === strtolower((string) $latest['user']);
        if (!$isSamePerson || $author['agentId'] !== $latest['agentId'] || $latest['modifiedAt'] < $now->modify(self::MERGE_WINDOW)) {
            return null;
        }

        return $this->repository->mergeInto($latest['id'], $latest['changeCount'], $latest['before'] + ($change['before'] ?? []), array_replace($latest['after'], $change['after'] ?? []), $now, self::sequence($now)) ? $latest['id'] : null;
    }
}
