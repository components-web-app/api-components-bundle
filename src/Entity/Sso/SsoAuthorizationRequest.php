<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Entity\Sso;

use Doctrine\ORM\Mapping as ORM;
use Silverback\ApiComponentsBundle\Repository\Sso\SsoAuthorizationRequestRepository;

/**
 * @internal
 */
#[ORM\Entity(repositoryClass: SsoAuthorizationRequestRepository::class)]
#[ORM\Table(name: 'sso_authorization_request')]
#[ORM\Index(name: 'sso_authorization_request_expires_at', columns: ['expires_at'])]
class SsoAuthorizationRequest implements SsoEntityInterface
{
    public const string SIGN_IN = 'sign_in';
    public const string LINK = 'link';
    public const string REAUTHENTICATE = 'reauthenticate';

    public function __construct(
        #[ORM\Id]
        #[ORM\Column(name: 'state_hash', length: 64)]
        public private(set) string $stateHash,
        #[ORM\Column(length: 32)]
        public private(set) string $provider,
        #[ORM\Column(length: 16)]
        public private(set) string $purpose,
        #[ORM\Column(name: 'code_verifier', type: 'text')]
        public private(set) string $codeVerifier,
        #[ORM\Column(length: 64)]
        public private(set) string $nonce,
        #[ORM\Column(name: 'redirect_path', type: 'text')]
        public private(set) string $redirectPath,
        #[ORM\Column(name: 'user_id', length: 36, nullable: true)]
        public private(set) ?string $userId,
        #[ORM\Column(name: 'expires_at', type: 'datetime_immutable')]
        public private(set) \DateTimeImmutable $expiresAt,
    ) {
    }
}
