<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Tests\Security;

use PHPUnit\Framework\TestCase;
use Silverback\ApiComponentsBundle\Annotation\Publishable;
use Silverback\ApiComponentsBundle\Security\PublishablePermissions;

final class PublishablePermissionsTest extends TestCase
{
    private const string DRAFT = "is_granted('ROLE_CMS_EDITOR')";
    private const string PUBLISH = "is_granted('ROLE_CMS_ADMIN')";

    public function test_with_no_class_configuration_publishing_needs_the_publish_permission(): void
    {
        self::assertSame(self::PUBLISH, (new PublishablePermissions(self::DRAFT, self::PUBLISH))->publish(null));
    }

    public function test_with_no_class_configuration_editing_drafts_needs_either_permission(): void
    {
        self::assertSame("(is_granted('ROLE_CMS_EDITOR')) or (is_granted('ROLE_CMS_ADMIN'))", (new PublishablePermissions(self::DRAFT, self::PUBLISH))->draft(null));
    }

    public function test_one_permission_for_both_is_not_repeated(): void
    {
        $permissions = new PublishablePermissions(self::PUBLISH, self::PUBLISH);

        self::assertSame(self::PUBLISH, $permissions->draft(null));
        self::assertSame(self::PUBLISH, $permissions->publish(null));
    }

    public function test_a_class_without_its_own_permissions_uses_the_configured_ones(): void
    {
        $permissions = new PublishablePermissions(self::DRAFT, self::PUBLISH);

        self::assertSame(self::PUBLISH, $permissions->publish(new Publishable()));
        self::assertSame("(is_granted('ROLE_CMS_EDITOR')) or (is_granted('ROLE_CMS_ADMIN'))", $permissions->draft(new Publishable()));
    }

    public function test_a_class_is_granted_is_its_publish_permission_and_its_draft_permission_when_it_sets_no_other(): void
    {
        $permissions = new PublishablePermissions(self::DRAFT, self::PUBLISH);
        $configuration = new Publishable(isGranted: "is_granted('ROLE_USER')");

        self::assertSame("is_granted('ROLE_USER')", $permissions->publish($configuration));
        self::assertSame("is_granted('ROLE_USER')", $permissions->draft($configuration));
    }

    public function test_a_class_draft_granted_is_its_draft_permission_beside_its_publish_permission(): void
    {
        $permissions = new PublishablePermissions(self::DRAFT, self::PUBLISH);

        self::assertSame("(is_granted('ROLE_WRITER')) or (is_granted('ROLE_USER'))", $permissions->draft(new Publishable(isGranted: "is_granted('ROLE_USER')", draftGranted: "is_granted('ROLE_WRITER')")));
        self::assertSame("(is_granted('ROLE_WRITER')) or (is_granted('ROLE_CMS_ADMIN'))", $permissions->draft(new Publishable(draftGranted: "is_granted('ROLE_WRITER')")));
    }
}
