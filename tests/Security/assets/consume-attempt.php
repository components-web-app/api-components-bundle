<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

use Silverback\ApiComponentsBundle\Security\AttemptCounter;
use Silverback\ApiComponentsBundle\Tests\Security\AttemptCounterDatabase;
use Symfony\Component\Clock\NativeClock;

require dirname(__DIR__, 3) . '/vendor/autoload.php';

$entityManager = AttemptCounterDatabase::entityManager(json_decode((string) getenv('ATTEMPT_COUNTER_DATABASE'), true, flags: \JSON_THROW_ON_ERROR));
$counter = new AttemptCounter(AttemptCounterDatabase::registry($entityManager), new NativeClock());
$entityManager->getConnection()->executeQuery('SELECT 1');
if ((float) $argv[3] > microtime(true)) {
    time_sleep_until((float) $argv[3]);
}
echo $counter->consume($argv[1], (int) $argv[2], 900)->isAccepted() ? '1' : '0';
