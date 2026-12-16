<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Cwa\ApiBundle\Entity\Core;

use Cwa\ApiBundle\Entity\Utility\IdTrait;
use Cwa\ApiBundle\RefreshToken\RefreshToken;
use Cwa\ApiBundle\Repository\Core\RefreshTokenRepository;
use Doctrine\ORM\Mapping as ORM;

/**
 * @author Vincent Chalamon <vincent@les-tilleuls.coop>
 */
#[ORM\MappedSuperclass(repositoryClass: RefreshTokenRepository::class)]
abstract class AbstractRefreshToken extends RefreshToken
{
    use IdTrait;

    #[ORM\Column(name: 'created_at', type: 'datetime_immutable')]
    protected ?\DateTimeInterface $createdAt = null;

    #[ORM\Column(name: 'expired_at', type: 'datetime_immutable')]
    protected ?\DateTimeImmutable $expiresAt = null;

    #[ORM\Version]
    #[ORM\Column(type: 'integer')]
    protected ?int $version = null;

    #[ORM\Column(name: 'session_id', length: 32, unique: true, nullable: true)]
    protected ?string $sessionId = null;

    #[ORM\Column(name: 'last_activity_at', type: 'datetime_immutable', nullable: true)]
    protected ?\DateTimeImmutable $lastActivityAt = null;
}
