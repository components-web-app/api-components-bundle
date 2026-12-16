<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Tests\Functional\Security;

use Doctrine\Persistence\ManagerRegistry;
use Silverback\ApiComponentsBundle\Entity\Security\AttemptCount;
use Silverback\ApiComponentsBundle\Mcp\SignIn\SignInRouteLoader;
use Silverback\ApiComponentsBundle\Repository\Security\AttemptCountRepository;
use Silverback\ApiComponentsBundle\Security\AttemptCounter;
use Silverback\ApiComponentsBundle\Tests\Functional\FunctionalTestCase;
use Symfony\Component\Clock\NativeClock;

final class AttemptCounterMappingTest extends FunctionalTestCase
{
    public function test_the_attempt_counter_works_with_the_assistant_sign_in_off(): void
    {
        static::bootKernel();
        $registry = static::getContainer()->get('doctrine');
        \assert($registry instanceof ManagerRegistry);
        $counter = new AttemptCounter(new AttemptCountRepository($registry), new NativeClock());

        self::assertFalse(static::getContainer()->hasParameter(SignInRouteLoader::ENABLED_PARAMETER) && static::getContainer()->getParameter(SignInRouteLoader::ENABLED_PARAMETER));
        self::assertSame([true, false], [$counter->consume('editor', 1, 900)->isAccepted(), $counter->consume('editor', 1, 900)->isAccepted()]);
        self::assertSame('_acb_attempt_counter', static::getEntityManager()->getClassMetadata(AttemptCount::class)->getTableName());
    }
}
