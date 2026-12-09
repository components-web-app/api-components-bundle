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
#[ORM\Table(name: 'assistant_authorization_request')]
#[ORM\Index(name: 'assistant_request_expires_at', columns: ['expires_at'])]
class AssistantAuthorizationRequest implements SignInEntityInterface
{
    #[ORM\Column(name: 'is_refused')]
    public private(set) bool $isRefused = false;

    #[ORM\Column(name: 'decided_at', type: 'datetime_immutable', nullable: true)]
    public private(set) ?\DateTimeImmutable $decidedAt = null;

    public function __construct(
        #[ORM\Id]
        #[ORM\Column(length: 43)]
        public private(set) string $id,
        #[ORM\Column(name: 'secret_hash', length: 64)]
        public private(set) string $secretHash,
        #[ORM\Column(name: 'client_id', length: 255)]
        public private(set) string $clientId,
        #[ORM\Column(name: 'client_name', length: 100)]
        public private(set) string $clientName,
        #[ORM\Column(name: 'client_host', length: 255)]
        public private(set) string $clientHost,
        #[ORM\Column(name: 'redirect_uri', length: 1000)]
        public private(set) string $redirectUri,
        #[ORM\Column(name: 'redirect_host', length: 255)]
        public private(set) string $redirectHost,
        #[ORM\Column(name: 'code_challenge', length: 43)]
        public private(set) string $codeChallenge,
        #[ORM\Column(type: 'text', nullable: true)]
        public private(set) ?string $state,
        #[ORM\Column(length: 255)]
        public private(set) string $resource,
        #[ORM\Column(name: 'expires_at', type: 'datetime_immutable')]
        public private(set) \DateTimeImmutable $expiresAt,
    ) {
    }
}
