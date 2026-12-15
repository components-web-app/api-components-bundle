<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Fixture\Load;

use Psr\Log\LoggerInterface;
use Silverback\ApiComponentsBundle\Fixture\CwaFixtureSummary;

/**
 * @internal
 */
final readonly class FixtureLoadLog
{
    public CwaFixtureSummary $summary;

    public function __construct(private ?LoggerInterface $logger)
    {
        $this->summary = new CwaFixtureSummary();
    }

    public function note(string $outcome, string $type, string $label, string $reason = ''): void
    {
        $this->summary->record($outcome, $type, $reason);
        $message = \sprintf('%s %s `%s`%s', $outcome, $type, $label, '' === $reason ? '' : ' (' . $reason . ')');
        if (CwaFixtureSummary::CREATED === $outcome) {
            $this->logger?->debug($message);

            return;
        }
        $this->logger?->notice($message);
    }

    public function skippedPositions(int $count, string $groupName, string $owner): void
    {
        $this->summary->record(CwaFixtureSummary::SKIPPED, CwaFixtureSummary::POSITION, 'group kept', $count);
        $this->logger?->notice(\sprintf('The group `%s` of %s already exists, so its %d scaffold positions were not created.', $groupName, $owner, $count));
    }

    public function debug(string $message): void
    {
        $this->logger?->debug($message);
    }

    public function notice(string $message): void
    {
        $this->logger?->notice($message);
    }

    public function info(string $message): void
    {
        $this->logger?->info($message);
    }
}
