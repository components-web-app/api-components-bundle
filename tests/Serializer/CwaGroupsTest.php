<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Tests\Serializer;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Silverback\ApiComponentsBundle\Entity\Core\ComponentPosition;
use Silverback\ApiComponentsBundle\Entity\Core\Page;
use Silverback\ApiComponentsBundle\Serializer\CwaGroups;
use Silverback\ApiComponentsBundle\Tests\Functional\TestBundle\Entity\DummyComponent;
use Silverback\ApiComponentsBundle\Tests\Functional\TestBundle\Entity\PageDataWithComponent;

#[CoversClass(CwaGroups::class)]
final class CwaGroupsTest extends TestCase
{
    public function test_a_component_has_a_group_per_class_in_its_hierarchy_then_one_per_role_on_its_own_class(): void
    {
        self::assertSame([
            'DummyComponent:cwa_resource:read',
            'AbstractComponent:cwa_resource:read',
            'DummyComponent:cwa_resource:read:role_cms_admin',
            'DummyComponent:cwa_resource:read:role_user',
        ], CwaGroups::for(DummyComponent::class, true, ['ROLE_CMS_ADMIN', 'ROLE_USER']));
    }

    public function test_page_data_writes_have_the_write_groups(): void
    {
        self::assertSame([
            'PageDataWithComponent:cwa_resource:write',
            'AbstractPageData:cwa_resource:write',
            'AbstractPage:cwa_resource:write',
        ], CwaGroups::for(PageDataWithComponent::class, false, []));
    }

    public function test_a_component_position_has_its_own_groups(): void
    {
        self::assertSame(['ComponentPosition:write', 'ComponentPosition:write:role_admin'], CwaGroups::for(ComponentPosition::class, false, ['ROLE_ADMIN']));
        self::assertSame(['ComponentPosition:read'], CwaGroups::for(ComponentPosition::class, true, []));
    }

    public function test_any_other_class_has_none(): void
    {
        self::assertSame([], CwaGroups::for(Page::class, true, ['ROLE_ADMIN']));
    }

    public function test_the_resource_group_names_a_class_and_a_direction(): void
    {
        self::assertSame(['Html:cwa_resource:read', 'Html:cwa_resource:write'], [CwaGroups::resource('Html', true), CwaGroups::resource('Html', false)]);
    }
}
