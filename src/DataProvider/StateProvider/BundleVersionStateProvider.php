<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\DataProvider\StateProvider;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProviderInterface;
use Composer\InstalledVersions;
use Silverback\ApiComponentsBundle\ApiResource\BundleVersion;

/**
 * @implements ProviderInterface<BundleVersion>
 */
final readonly class BundleVersionStateProvider implements ProviderInterface
{
    public const string PACKAGE = 'components-web-app/api-components-bundle';

    public function __construct(private string $package = self::PACKAGE)
    {
    }

    public function provide(Operation $operation, array $uriVariables = [], array $context = []): BundleVersion
    {
        return new BundleVersion(
            InstalledVersions::getPrettyVersion($this->package) ?? InstalledVersions::getVersionRanges($this->package),
            InstalledVersions::getReference($this->package) ?: null,
        );
    }
}
