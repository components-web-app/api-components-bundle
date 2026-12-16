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
use Silverback\ApiComponentsBundle\DataProcessor\StateProcessor\ContentHealthScanStateProcessor;
use Silverback\ApiComponentsBundle\DataProvider\StateProvider\ContentHealthReportStateProvider;
use Silverback\ApiComponentsBundle\Entity\Report\ContentHealthReportRecord;
use Symfony\Component\Serializer\Attribute\Context;
use Symfony\Component\Serializer\Normalizer\DateTimeNormalizer;

#[ApiResource]
#[Get(
    uriTemplate: '/content_health',
    security: "is_granted('ROLE_CMS_ADMIN')",
    provider: ContentHealthReportStateProvider::class,
)]
#[Post(
    uriTemplate: '/content_health/scan',
    status: 202,
    read: true,
    input: false,
    output: false,
    security: "is_granted('ROLE_CMS_ADMIN')",
    processor: ContentHealthScanStateProcessor::class,
)]
final readonly class ContentHealthReport
{
    /**
     * @param list<string> $componentGroups
     * @param list<string> $componentPositions
     * @param list<string> $components
     */
    public function __construct(
        #[Context([DateTimeNormalizer::FORMAT_KEY => ContentHealthReportRecord::GENERATED_AT_FORMAT])]
        public \DateTimeImmutable $generatedAt,
        public array $componentGroups = [],
        public array $componentPositions = [],
        public array $components = [],
    ) {
    }
}
