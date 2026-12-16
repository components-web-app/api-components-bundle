<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Fixture\Asset;

final class FixtureAssetPruner
{
    public static function plan(FixtureAssetStore $store, string $manifestPath): FixtureAssetPrunePlan
    {
        if (!$store->isLocal()) {
            return new FixtureAssetPrunePlan($store, [], [], null);
        }

        $previous = [];
        $others = [];
        $invalidManifest = null;
        if (is_file($manifestPath)) {
            try {
                $previous = FixtureAssetManifest::fromFile($manifestPath)->hashes();
            } catch (\RuntimeException) {
                $invalidManifest = 'The previous asset manifest is not valid';
            }
        }
        foreach (glob(FixtureAssetManifest::pathFor(\dirname($manifestPath), '*')) ?: [] as $otherManifestPath) {
            if ($otherManifestPath === $manifestPath) {
                continue;
            }
            try {
                $others = [...$others, ...FixtureAssetManifest::fromFile($otherManifestPath)->hashes()];
            } catch (\RuntimeException) {
                $invalidManifest ??= \sprintf('The fixture asset manifest %s is not valid', $otherManifestPath);
            }
        }

        return new FixtureAssetPrunePlan($store, $previous, $others, $invalidManifest);
    }
}
