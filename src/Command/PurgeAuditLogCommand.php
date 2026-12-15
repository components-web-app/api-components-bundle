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

use Silverback\ApiComponentsBundle\Helper\AuditLog\AuditLogPurger;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

final class PurgeAuditLogCommand extends Command
{
    public const string NAME = 'silverback:api-components:purge-audit-log';

    public function __construct(private readonly AuditLogPurger $purger)
    {
        parent::__construct(self::NAME);
        $this->setDescription('Deletes audit log entries older than audit_log.max_age_days and clears client addresses older than audit_log.client_address_max_age_days.');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $result = $this->purger->purge();
        $output->writeln(\sprintf('Deleted %d expired entries and cleared %d client addresses.', $result['expired'], $result['clientAddressesCleared']));

        return self::SUCCESS;
    }
}
