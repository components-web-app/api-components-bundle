<?php

/*
 * This file is part of the CWA API Bundle
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Cwa\ApiBundle\Entity\Security;

use Cwa\ApiBundle\Helper\Idempotency\IdempotencyKeys;
use Cwa\ApiBundle\Repository\Security\IdempotencyKeyRepository;
use Doctrine\ORM\Mapping as ORM;

/**
 * @internal
 */
#[ORM\Entity(repositoryClass: IdempotencyKeyRepository::class)]
#[ORM\Table(name: 'idempotency_key')]
#[ORM\Index(name: 'idempotency_key_created_at', columns: ['created_at'])]
class IdempotencyKey
{
    #[ORM\Id]
    #[ORM\Column(name: 'idempotency_key', length: 36)]
    public private(set) string $key;
    #[ORM\Column(length: 64)]
    public private(set) string $owner;
    #[ORM\Column(length: 64)]
    public private(set) string $fingerprint;
    #[ORM\Column(length: 10)]
    public private(set) string $method;
    #[ORM\Column(type: 'text')]
    public private(set) string $path;
    #[ORM\Column(name: 'resource_class', nullable: true)]
    public private(set) ?string $resourceClass;
    #[ORM\Column(length: 16)]
    public private(set) string $status;
    #[ORM\Column(name: 'lease_token', length: 32, nullable: true)]
    public private(set) ?string $leaseToken;
    #[ORM\Column(name: 'lease_expires_at', type: 'datetime_immutable', nullable: true)]
    public private(set) ?\DateTimeImmutable $leaseExpiresAt;
    #[ORM\Column(name: 'response_status', type: 'integer', nullable: true)]
    public private(set) ?int $responseStatus;
    #[ORM\Column(type: 'text', nullable: true)]
    public private(set) ?string $resource;
    #[ORM\Column(type: 'integer', nullable: true)]
    public private(set) ?int $version;
    #[ORM\Column(name: 'created_at', type: 'datetime_immutable')]
    public private(set) \DateTimeImmutable $createdAt;
    /** @var array<string, list<string>>|null */
    #[ORM\Column(name: 'response_headers', type: 'json', nullable: true)]
    public private(set) ?array $responseHeaders;
    #[ORM\Column(name: 'response_body', type: 'text', length: IdempotencyKeys::MAX_RESPONSE_BODY_BYTES, nullable: true)]
    public private(set) ?string $responseBody;
    #[ORM\Column(name: 'responded_at', type: 'datetime_immutable', nullable: true)]
    public private(set) ?\DateTimeImmutable $respondedAt;
}
