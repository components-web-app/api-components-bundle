<?php

/*
 * This file is part of the CWA API Bundle
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Cwa\ApiBundle\Command;

use Cwa\ApiBundle\Helper\ComponentBin\BinPurger;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

final class PurgeBinCommand extends Command
{
    public const string NAME = 'cwa:api:purge-bin';

    public function __construct(private readonly BinPurger $purger)
    {
        parent::__construct(self::NAME);
        $this->setDescription('Deletes for good every component placement that has been in the bin longer than bin.max_age_days, with whatever nothing else uses.');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $output->writeln(\sprintf('Deleted %d items from the bin.', $this->purger->purge()));

        return self::SUCCESS;
    }
}
