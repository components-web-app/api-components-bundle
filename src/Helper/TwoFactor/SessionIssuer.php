<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Helper\TwoFactor;

use Lexik\Bundle\JWTAuthenticationBundle\Security\Http\Authentication\AuthenticationSuccessHandler;
use Silverback\ApiComponentsBundle\Entity\User\AbstractUser;
use Silverback\ApiComponentsBundle\RefreshToken\Storage\RefreshTokenStorageInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Http\Authenticator\Token\PostAuthenticationToken;

final readonly class SessionIssuer
{
    public const string FIREWALL = 'two_factor';
    public const string REISSUE_ATTRIBUTE = '_cwa_session_reissue';

    public function __construct(
        private AuthenticationSuccessHandler $handler,
        private TwoFactorProof $proof,
        private RefreshTokenStorageInterface $refreshTokens,
        private TokenStorageInterface $tokenStorage,
    ) {
    }

    public function issue(AbstractUser $user, bool $isTwoFactorVerified): Response
    {
        $previous = $this->tokenStorage->getToken();
        $this->tokenStorage->setToken(new PostAuthenticationToken($user, self::FIREWALL, $user->getRoles()));
        if ($isTwoFactorVerified) {
            $this->proof->prove($user);
        }
        try {
            $response = $this->handler->handleAuthenticationSuccess($user);
        } finally {
            $this->proof->reset();
            $this->tokenStorage->setToken($previous);
        }
        $response->headers->set('Cache-Control', 'private, no-store');

        return $response;
    }

    public function reissue(Request $request, AbstractUser $user, bool $isTwoFactorVerified): Response
    {
        $request->attributes->set(self::REISSUE_ATTRIBUTE, true);
        try {
            return $this->issue($user, $isTwoFactorVerified);
        } finally {
            $request->attributes->remove(self::REISSUE_ATTRIBUTE);
        }
    }

    public function expireAll(AbstractUser $user): void
    {
        $this->refreshTokens->expireAll($user);
    }
}
