<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

use Ramsey\Uuid\Uuid;
use Silverback\ApiComponentsBundle\Helper\TwoFactor\FailedCodeLimiter;
use Silverback\ApiComponentsBundle\Security\AttemptCounter;
use Silverback\ApiComponentsBundle\Security\AttemptLimiter;
use Silverback\ApiComponentsBundle\Security\ClientIpAddressResolver;
use Silverback\ApiComponentsBundle\Tests\Functional\TestBundle\Entity\User;
use Silverback\ApiComponentsBundle\Tests\Security\AttemptCounterDatabase;
use Symfony\Component\Clock\NativeClock;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;

require dirname(__DIR__, 4) . '/vendor/autoload.php';

$entityManager = AttemptCounterDatabase::entityManager(json_decode((string) getenv('ATTEMPT_COUNTER_DATABASE'), true, flags: \JSON_THROW_ON_ERROR));
$limiter = new FailedCodeLimiter(new AttemptLimiter(new AttemptCounter(AttemptCounterDatabase::registry($entityManager), new NativeClock()), new NativeClock()), new ClientIpAddressResolver(), AttemptCounterDatabase::registry($entityManager));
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
