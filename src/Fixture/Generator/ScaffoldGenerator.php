<?php

/*
 * This file is part of the CWA API Bundle
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Cwa\ApiBundle\Fixture\Generator;

use ApiPlatform\Metadata\IriConverterInterface;
use Cwa\ApiBundle\AttributeReader\PublishableAttributeReader;
use Cwa\ApiBundle\AttributeReader\TimestampedAttributeReader;
use Cwa\ApiBundle\AttributeReader\UploadableAttributeReaderInterface;
use Cwa\ApiBundle\Fixture\Asset\FixtureAssetManifest;
use Cwa\ApiBundle\Fixture\Asset\FixtureAssetStore;
use Cwa\ApiBundle\Fixture\Generator\Code\ImportCollector;
use Cwa\ApiBundle\Fixture\Generator\Code\PhpValueExporter;
use Cwa\ApiBundle\Fixture\Generator\Code\ScaffoldRenderer;
use Cwa\ApiBundle\Fixture\Generator\Plan\ScaffoldPlanner;
use Cwa\ApiBundle\Fixture\Generator\Site\EntityStateReader;
use Cwa\ApiBundle\Fixture\Generator\Site\SiteReader;
use Cwa\ApiBundle\Flysystem\FilesystemProvider;
use Doctrine\Persistence\ManagerRegistry;

final readonly class ScaffoldGenerator
{
    private SiteReader $siteReader;

    public function __construct(
        private ManagerRegistry $registry,
        private IriConverterInterface $iriConverter,
        private UploadableAttributeReaderInterface $uploadableAttributeReader,
        private PublishableAttributeReader $publishableAttributeReader,
        private TimestampedAttributeReader $timestampedAttributeReader,
        private FilesystemProvider $filesystemProvider,
    ) {
        $this->siteReader = new SiteReader($registry);
    }

    public function generate(string $namespace, string $className, string $assetsDirectory, bool $keepTimestamps = false, ?\DateTimeImmutable $now = null, ?FixtureAssetStore $assetStore = null): GeneratedScaffold
    {
        $imports = new ImportCollector($className);
        $manifest = null;
        $storedFiles = new StoredFileExporter($this->filesystemProvider, $assetsDirectory);
        if (null !== $assetStore) {
            $manifest = new FixtureAssetManifest();
            $storedFiles = new ContentAddressedFileExporter($this->filesystemProvider, $assetStore, $manifest, new PhpValueExporter());
        }
        $planner = new ScaffoldPlanner(
            $this->registry,
            $this->iriConverter,
            new EntityStateReader($this->registry, $this->uploadableAttributeReader, $this->publishableAttributeReader, $this->timestampedAttributeReader),
            $storedFiles,
            $imports,
            new PhpValueExporter(),
            $now ?? new \DateTimeImmutable(),
            $keepTimestamps,
        );
        $plan = $planner->plan($this->siteReader->read());

        $binned = $this->siteReader->countBinned();
        $notReproduced = 0 === $binned ? $plan->notReproduced : [...$plan->notReproduced, \sprintf('What is in the bin is left out (%d %s).', $binned, 1 === $binned ? 'position' : 'positions')];

        return new GeneratedScaffold((new ScaffoldRenderer())->render($plan, $namespace, $className), $notReproduced, $storedFiles->count(), $manifest);
    }
}
