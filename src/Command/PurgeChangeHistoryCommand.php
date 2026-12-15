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

use Silverback\ApiComponentsBundle\Helper\ChangeHistory\ChangeHistoryPurger;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

final class PurgeChangeHistoryCommand extends Command
{
    public const string NAME = 'silverback:api-components:purge-change-history';

    public function __construct(private readonly ChangeHistoryPurger $purger)
    {
        parent::__construct(self::NAME);
        $this->setDescription('Deletes change history entries older than change_history.max_age_days, then the oldest over change_history.max_entries, keeping the latest publish of each component.');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $deleted = $this->purger->purge();
        $output->writeln(\sprintf('Deleted %d expired entries and %d over the limit.', $deleted['expired'], $deleted['overCap']));

        return self::SUCCESS;
    }
}
