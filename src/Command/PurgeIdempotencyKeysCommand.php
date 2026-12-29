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

use Cwa\ApiBundle\Helper\Idempotency\IdempotencyKeys;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

final class PurgeIdempotencyKeysCommand extends Command
{
    public const string NAME = 'cwa:api:purge-idempotency-keys';

    public function __construct(private readonly IdempotencyKeys $keys)
    {
        parent::__construct(self::NAME);
        $this->setDescription('Deletes idempotency keys first used more than a day ago.');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $output->writeln(\sprintf('Deleted %d expired idempotency keys.', $this->keys->purge()));

        return self::SUCCESS;
    }
}
