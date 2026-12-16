<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Cwa\ApiBundle\Tests\Functional\TestBundle\DataFixtures;

use Cwa\ApiBundle\Fixture\AbstractCwaScaffold;
use Cwa\ApiBundle\Fixture\Builder\PageBuilder;
use Cwa\ApiBundle\Fixture\CwaFixtureBuilder;
use Cwa\ApiBundle\Tests\Functional\TestBundle\Entity\DummyComponent;
use Doctrine\Bundle\FixturesBundle\FixtureGroupInterface;

class AppendScaffold extends AbstractCwaScaffold implements FixtureGroupInterface
{
    public static function getGroups(): array
    {
        return ['cwa_append'];
    }

    public function build(CwaFixtureBuilder $cwa): void
    {
        $cwa->layout('append-main', 'Primary');
        $cwa->page('append-home', 'Primary', layout: 'append-main', route: '/append-home', routeName: 'append-home', configure: static function (PageBuilder $page): void {
            $page->group('primary')->add(new DummyComponent());
        });
    }
}
