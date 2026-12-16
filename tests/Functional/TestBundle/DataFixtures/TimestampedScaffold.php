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
use Cwa\ApiBundle\Fixture\CwaFixtureBuilder;
use Cwa\ApiBundle\Tests\Functional\TestBundle\Entity\DummyTimestamped;
use Cwa\ApiBundle\Tests\Functional\TestBundle\Entity\DummyTimestampedComponent;
use Cwa\ApiBundle\Tests\Functional\TestBundle\Entity\PageDataWithParentTypedComponent;
use Doctrine\Bundle\FixturesBundle\FixtureGroupInterface;

class TimestampedScaffold extends AbstractCwaScaffold implements FixtureGroupInterface
{
    public static function getGroups(): array
    {
        return ['cwa_timestamped'];
    }

    public function build(CwaFixtureBuilder $cwa): void
    {
        $cwa->persist(new DummyTimestamped());

        $pageData = new PageDataWithParentTypedComponent();
        $pageData->component = new DummyTimestampedComponent();
        $cwa->layout('timestamped-main', 'Primary');
        $cwa->page('timestamped-template', 'Primary', layout: 'timestamped-main', isTemplate: true);
        $cwa->pageData($pageData, template: 'timestamped-template', route: '/timestamped-page-data');
    }
}
