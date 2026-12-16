<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

use Cwa\ApiBundle\Helper\TwoFactor\FailedCodeLimiter;
use Cwa\ApiBundle\Security\AttemptCounter;
use Cwa\ApiBundle\Security\AttemptLimiter;
use Cwa\ApiBundle\Security\ClientIpAddressResolver;
use Cwa\ApiBundle\Tests\Functional\TestBundle\Entity\User;
use Cwa\ApiBundle\Tests\Security\AttemptCounterDatabase;
use Ramsey\Uuid\Uuid;
use Symfony\Component\Clock\NativeClock;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;

require dirname(__DIR__, 4) . '/vendor/autoload.php';

$entityManager = AttemptCounterDatabase::entityManager(json_decode((string) getenv('ATTEMPT_COUNTER_DATABASE'), true, flags: \JSON_THROW_ON_ERROR));
$limiter = new FailedCodeLimiter(new AttemptLimiter(new AttemptCounter(AttemptCounterDatabase::store($entityManager), new NativeClock()), new NativeClock()), new ClientIpAddressResolver(), AttemptCounterDatabase::store($entityManager));
$user = (new User())->setUsername('editor');
(new ReflectionProperty($user, 'id'))->setValue($user, Uuid::fromString($argv[1]));
$entityManager->getConnection()->executeQuery('SELECT 1');
if ((float) $argv[3] > microtime(true)) {
    time_sleep_until((float) $argv[3]);
}
try {
    $limiter->verify($user, new Request(server: ['REMOTE_ADDR' => $argv[2]]), static fn (): bool => false);
    echo 'checked';
} catch (TooManyRequestsHttpException) {
    echo 'refused';
}
