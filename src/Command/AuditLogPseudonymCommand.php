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

use Ramsey\Uuid\Uuid;
use Silverback\ApiComponentsBundle\Helper\Privacy\UserErasure;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

final class AuditLogPseudonymCommand extends Command
{
    public const string NAME = 'silverback:api-components:audit-log:pseudonym';

    public function __construct(private readonly UserErasure $erasure)
    {
        parent::__construct(self::NAME);
        $this->setDescription('Prints the label a deleted user is given in the audit log and the change history, to find their entries. Reads nothing else and changes nothing.');
        $this->addArgument('id', InputArgument::REQUIRED, 'The user\'s id (a UUID)');
        $this->addOption('entries', null, InputOption::VALUE_NONE, 'Also count the audit log entries (as actor, target or impersonator) and change history entries carrying the label');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $id = trim((string) $input->getArgument('id'));
        if (!Uuid::isValid($id)) {
            $output->writeln(\sprintf('<error>`%s` is not a user id.</error>', $id));

            return self::INVALID;
        }
        $label = $this->erasure->pseudonym($id);
        $output->writeln($label);
        if ($input->getOption('entries')) {
            $output->writeln('Audit log entries: ' . $this->erasure->auditEntriesLabelled($label));
            $output->writeln('Change history entries: ' . ($this->erasure->changeHistoryEntriesLabelled($label) ?? 'off'));
        }

        return self::SUCCESS;
    }
}
