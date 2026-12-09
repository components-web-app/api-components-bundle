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

use Silverback\ApiComponentsBundle\Mcp\SignIn\Connections;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

final class PurgeAssistantConnectionsCommand extends Command
{
    public const string NAME = 'silverback:api-components:purge-assistant-connections';

    public function __construct(private readonly Connections $connections)
    {
        parent::__construct(self::NAME);
        $this->setDescription('Deletes expired assistant sign-in requests, codes and tokens, and connections nothing can use any more.');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $output->writeln(\sprintf('Deleted %d expired rows.', $this->connections->purgeExpired()));

        return self::SUCCESS;
    }
}
