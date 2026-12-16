<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Cwa\ApiBundle\EventListener\Doctrine;

use Cwa\ApiBundle\EventListener\Console\FixtureLoadListener;
use Cwa\ApiBundle\HttpCache\PublicContentPurger;
use Doctrine\ORM\Event\OnFlushEventArgs;
use Doctrine\ORM\Event\PostFlushEventArgs;

/**
 * @author Daniel West <daniel@silverback.is>
 */
final readonly class PublicContentPurgeListener
{
    public const int POST_FLUSH_PRIORITY = 10;

    public function __construct(
        private PublicContentPurger $publicContentPurger,
        private FixtureLoadListener $fixtureLoad,
    ) {
    }

    public function onFlush(OnFlushEventArgs $eventArgs): void
    {
        if ($this->fixtureLoad->isLoadingFixtures()) {
            return;
        }

        $this->publicContentPurger->beforeFlush($eventArgs->getObjectManager());
    }

    public function postFlush(PostFlushEventArgs $eventArgs): void
    {
        if ($this->fixtureLoad->isLoadingFixtures()) {
            return;
        }

        $this->publicContentPurger->afterFlush($eventArgs->getObjectManager());
    }
}
