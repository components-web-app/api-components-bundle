<?php

/*
 * This file is part of the CWA API Bundle
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Cwa\ApiBundle\Helper\Idempotency;

/**
 * @property array<string, list<string>>|null $responseHeaders
 */
final readonly class StoredIdempotencyKey
{
    public const string IN_PROGRESS = 'in_progress';
    public const string COMPLETED = 'completed';

    public function __construct(
        public string $key,
        public string $owner,
        public string $fingerprint,
        public string $method,
        public string $path,
        public ?string $resourceClass,
        public string $status,
        public ?string $leaseToken,
        public ?\DateTimeImmutable $leaseExpiresAt,
        public ?int $responseStatus,
        public ?string $resource,
        public ?int $version,
        public \DateTimeImmutable $createdAt,
        public ?array $responseHeaders = null,
        public ?string $responseBody = null,
        public ?\DateTimeImmutable $respondedAt = null,
    ) {
    }

    public function isCompleted(): bool
    {
        return self::COMPLETED === $this->status;
    }

    public function isResponded(): bool
    {
        return null !== $this->respondedAt;
    }
}
