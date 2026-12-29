<?php

/*
 * This file is part of the CWA API Bundle
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Cwa\ApiBundle\Tests\Command;

use Cwa\ApiBundle\Command\PurgeIdempotencyKeysCommand;
use Cwa\ApiBundle\Tests\Helper\Idempotency\InMemoryIdempotencyKeys;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Security\Core\User\InMemoryUser;

final class PurgeIdempotencyKeysCommandTest extends TestCase
{
    public function test_it_deletes_the_keys_first_used_more_than_a_day_ago_and_says_how_many(): void
    {
        [$keys, , $clock] = InMemoryIdempotencyKeys::create();
        $keys->reserve('6f1c2d3e-4b5a-4c6d-8e7f-9a0b1c2d3e4f', new InMemoryUser('alice', null), Request::create('/x', 'PATCH'), null);
        $clock->modify('+86401 seconds');
        $command = new PurgeIdempotencyKeysCommand($keys);
        $tester = new CommandTester($command);

        $status = $tester->execute([]);

        self::assertSame([Command::SUCCESS, "Deleted 1 expired idempotency keys.\n", 'cwa:api:purge-idempotency-keys', 'Deletes idempotency keys first used more than a day ago.'], [$status, $tester->getDisplay(), $command->getName(), $command->getDescription()]);
        self::assertNull($keys->find('6f1c2d3e-4b5a-4c6d-8e7f-9a0b1c2d3e4f'));
    }
}
