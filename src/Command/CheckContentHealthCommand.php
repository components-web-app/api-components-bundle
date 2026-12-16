<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Command;

use Silverback\ApiComponentsBundle\Helper\HealthCheck\Content\ContentOrphanNotificationResult;
use Silverback\ApiComponentsBundle\Helper\HealthCheck\Content\ContentOrphanNotifier;
use Silverback\ApiComponentsBundle\MessageHandler\CheckContentHealthHandler;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: self::NAME, aliases: self::ALIASES)]
final class CheckContentHealthCommand extends Command
{
    public const string NAME = 'silverback:api-components:check-content-health';
    public const array ALIASES = ['silverback:api-components:scan-orphaned', 'silverback:api-components:clean-orphaned'];

    public function __construct(
        private readonly CheckContentHealthHandler $scanner,
        private readonly ContentOrphanNotifier $notifier,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->setDescription('Scans for orphaned component groups, empty component positions and unused components, and stores the report the admin API returns. It never deletes anything.')
            ->setHelp('Prints the number of orphans of each kind; add -v to list their IRIs. When the result differs from the orphans at the last alert, the recipients configured under silverback_api_components.health_check.content.notify are emailed; --no-notify skips that. Orphans are deleted through the API: DELETE per IRI, or POST /_/content_health/delete.')
            ->addOption('notify', null, InputOption::VALUE_NEGATABLE, 'Email the configured recipients when the orphans have changed since the last alert', true);
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $change = $this->scanner->scanAndCompare();
        $report = $change->report;
        $kinds = [
            'Component groups' => $report->componentGroups,
            'Component positions' => $report->componentPositions,
            'Components' => $report->components,
        ];
        foreach ($kinds as $heading => $iris) {
            $output->writeln(\sprintf('%s: %d', $heading, \count($iris)));
            if ($output->isVerbose()) {
                foreach ($iris as $iri) {
                    $output->writeln('  ' . $iri);
                }
            }
        }

        if ($input->getOption('notify')) {
            $result = $this->notifier->notify($change);
            $this->scanner->recordNotification($change, $result);
            $message = match ($result) {
                ContentOrphanNotificationResult::Sent => 'The report has changed: a notification was sent.',
                ContentOrphanNotificationResult::Unchanged => 'The report has not changed: no notification was sent.',
                ContentOrphanNotificationResult::Failed => 'The report has changed, but the notification could not be sent. The error has been logged.',
                ContentOrphanNotificationResult::NoRecipients => null,
            };
            if (null !== $message) {
                $output->writeln($message);
            }
        }

        return Command::SUCCESS;
    }
}
