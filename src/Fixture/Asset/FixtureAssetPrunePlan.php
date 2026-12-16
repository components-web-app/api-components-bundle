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

use League\Flysystem\FilesystemException;

final readonly class FixtureAssetPrunePlan
{
    /**
     * @param list<string> $previous
     * @param list<string> $others
     */
    public function __construct(
        private FixtureAssetStore $store,
        private array $previous,
        private array $others,
        public ?string $invalidManifest,
    ) {
    }

    public function prunes(): bool
    {
        return $this->store->isLocal() && null === $this->invalidManifest;
    }

    /**
     * @throws FilesystemException
     *
     * @return list<string>
     */
    public function prune(FixtureAssetManifest $manifest): array
    {
        if (!$this->prunes()) {
            return [];
        }

        return $this->store->pruneDropped($this->previous, [...$manifest->hashes(), ...$this->others]);
    }
}
