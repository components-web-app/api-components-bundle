<?php

/*
 * This file is part of the CWA API Bundle
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Cwa\ApiBundle\ApiResource;

use ApiPlatform\Metadata\ApiProperty;
use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Get;
use Cwa\ApiBundle\DataProvider\StateProvider\IdempotencyKeyOutcomeStateProvider;
use Symfony\Component\Serializer\Normalizer\AbstractObjectNormalizer;

#[ApiResource(shortName: 'IdempotencyKey')]
#[Get(
    uriTemplate: '/idempotency_keys/{key}',
    normalizationContext: [AbstractObjectNormalizer::SKIP_NULL_VALUES => false],
    security: "is_granted('IS_AUTHENTICATED_FULLY')",
    provider: IdempotencyKeyOutcomeStateProvider::class,
)]
final readonly class IdempotencyKeyOutcome
{
    public function __construct(
        #[ApiProperty(identifier: true)]
        public string $key,
        public string $status,
        public string $method,
        public string $path,
        public ?int $responseStatus,
        public ?string $resource,
        public ?int $version,
        public \DateTimeImmutable $createdAt,
        public ?\DateTimeImmutable $leaseExpiresAt,
    ) {
    }
}
