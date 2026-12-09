<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Mcp\SignIn\Entity;

use Doctrine\ORM\Mapping as ORM;

/**
 * @internal
 */
#[ORM\Entity]
#[ORM\Table(name: 'assistant_credential')]
#[ORM\Index(name: 'assistant_credential_expires_at', columns: ['expires_at'])]
class AssistantCredential implements SignInEntityInterface
{
    #[ORM\Id]
    #[ORM\Column(length: 64)]
    public private(set) string $hash;

    #[ORM\Column(name: 'used_at', type: 'datetime_immutable', nullable: true)]
    public private(set) ?\DateTimeImmutable $usedAt = null;

    public function __construct(
        #[\SensitiveParameter]
        string $identifier,
        #[ORM\Column(length: 16)]
        public private(set) CredentialType $type,
        #[ORM\ManyToOne(targetEntity: AssistantConnection::class)]
        #[ORM\JoinColumn(name: 'connection_id', nullable: false, onDelete: 'CASCADE')]
        public private(set) AssistantConnection $connection,
        #[ORM\Column(name: 'expires_at', type: 'datetime_immutable')]
        public private(set) \DateTimeImmutable $expiresAt,
    ) {
        $this->hash = self::hash($identifier);
    }

    public static function hash(#[\SensitiveParameter] string $identifier): string
    {
        return hash('sha256', $identifier);
    }
}
