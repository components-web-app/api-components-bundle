<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\ApiResource;

use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\Post;
use Silverback\ApiComponentsBundle\DataProcessor\StateProcessor\UploadableHealthScanStateProcessor;
use Silverback\ApiComponentsBundle\DataProvider\StateProvider\UploadableHealthReportStateProvider;
use Silverback\ApiComponentsBundle\Entity\Report\UploadableHealthReportRecord;
use Symfony\Component\Serializer\Attribute\Context;
use Symfony\Component\Serializer\Normalizer\DateTimeNormalizer;

#[ApiResource]
#[Get(
    uriTemplate: '/uploadable_health',
    security: "is_granted('ROLE_CMS_ADMIN')",
    provider: UploadableHealthReportStateProvider::class,
)]
#[Post(
    uriTemplate: '/uploadable_health/scan',
    status: 202,
    read: true,
    input: false,
    output: false,
    security: "is_granted('ROLE_CMS_ADMIN')",
    processor: UploadableHealthScanStateProcessor::class,
)]
final readonly class UploadableHealthReport
{
    /**
     * @param list<array{adapter: string, path: string}>                                                            $orphanedFiles
     * @param list<array{resource: string, adapter: string, path: string}>                                          $missingFiles
     * @param list<array{adapter: string, path: string}>                                                            $unknownFiles
     * @param list<array{resource: string, field: string, adapter: string, path: string, violations: list<string>}> $invalidFiles
     */
    public function __construct(
        #[Context([DateTimeNormalizer::FORMAT_KEY => UploadableHealthReportRecord::GENERATED_AT_FORMAT])]
        public \DateTimeImmutable $generatedAt,
        public array $orphanedFiles = [],
        public array $missingFiles = [],
        public array $unknownFiles = [],
        public array $invalidFiles = [],
    ) {
    }
}
