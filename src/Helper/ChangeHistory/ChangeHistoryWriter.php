<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Helper\ChangeHistory;

use Doctrine\DBAL\Exception as DBALException;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Ramsey\Uuid\Uuid;
use Silverback\ApiComponentsBundle\Repository\ChangeHistory\ChangeHistoryEntryRepository;

/**
 * @phpstan-import-type Change from ChangeHistoryRecorder
 */
final readonly class ChangeHistoryWriter
{
    public const string MERGE_WINDOW = '-15 minutes';

    public function __construct(
        private ChangeHistoryEntryRepository $repository,
        private ClockInterface $clock,
        private ?LoggerInterface $logger = null,
    ) {
    }

    /**
     * @param list<Change>                                                                    $changes
     * @param array{userId: ?string, username: ?string, agentId: ?string, agentName: ?string} $author
     */
    public function write(array $changes, array $author, bool $merge): void
    {
        $now = $this->clock->now();
        try {
            foreach ($changes as $change) {
                if ($merge && ChangeHistoryRecorder::UPDATE === $change['kind'] && $this->merged($change, $author, $now)) {
                    continue;
                }
                $this->repository->insert(Uuid::uuid4()->toString(), $change, $author, self::sequence($now), $now);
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
     * @param Change                                                                          $change
     * @param array{userId: ?string, username: ?string, agentId: ?string, agentName: ?string} $author
     */
    private function merged(array $change, array $author, \DateTimeImmutable $now): bool
    {
        $latest = $this->repository->findLatestToMerge($change['resourceIri']);
        if (null === $latest || ChangeHistoryRecorder::UPDATE !== $latest['kind'] || strtolower((string) ($change['resourceId'] ?? '')) !== strtolower((string) $latest['resourceId'])) {
            return false;
        }
        $isSamePerson = null === $author['userId'] ? null === $latest['user'] && $author['username'] === $latest['username'] : strtolower($author['userId']) === strtolower((string) $latest['user']);
        if (!$isSamePerson || $author['agentId'] !== $latest['agentId'] || $latest['modifiedAt'] < $now->modify(self::MERGE_WINDOW)) {
            return false;
        }

        return $this->repository->mergeInto($latest['id'], $latest['changeCount'], $latest['before'] + ($change['before'] ?? []), array_replace($latest['after'], $change['after'] ?? []), $now, self::sequence($now));
    }
}
