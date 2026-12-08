<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Tests\DataProvider\StateProvider;

use ApiPlatform\Metadata\Get;
use Composer\InstalledVersions;
use PHPUnit\Framework\TestCase;
use Silverback\ApiComponentsBundle\ApiResource\BundleVersion;
use Silverback\ApiComponentsBundle\DataProvider\StateProvider\BundleVersionStateProvider;

final class BundleVersionStateProviderTest extends TestCase
{
    public function test_the_version_and_reference_are_those_composer_installed(): void
    {
        self::assertEquals(
            new BundleVersion((string) InstalledVersions::getPrettyVersion('api-platform/core'), InstalledVersions::getReference('api-platform/core')),
            (new BundleVersionStateProvider('api-platform/core'))->provide(new Get()),
        );
    }

    public function test_the_package_is_the_bundle_by_default(): void
    {
        self::assertSame(InstalledVersions::getPrettyVersion('components-web-app/api-components-bundle'), (new BundleVersionStateProvider())->provide(new Get())->version);
    }

    public function test_a_package_another_one_replaces_has_the_version_it_is_replaced_at_and_no_reference(): void
    {
        self::assertNull(InstalledVersions::getPrettyVersion('api-platform/metadata'));
        self::assertEquals(
            new BundleVersion(InstalledVersions::getVersionRanges('api-platform/metadata'), null),
            (new BundleVersionStateProvider('api-platform/metadata'))->provide(new Get()),
        );
    }
}
