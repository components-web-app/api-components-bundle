<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Mcp\SignIn\Security;

use Silverback\ApiComponentsBundle\Entity\User\AbstractUser;
use Silverback\ApiComponentsBundle\Helper\TwoFactor\TwoFactorPolicy;
use Silverback\ApiComponentsBundle\Mcp\SignIn\Connections;
use Silverback\ApiComponentsBundle\Mcp\SignIn\SignInUrls;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Exception\AuthenticationCredentialsNotFoundException;
use Symfony\Component\Security\Core\Exception\AuthenticationException;
use Symfony\Component\Security\Core\Exception\BadCredentialsException;
use Symfony\Component\Security\Http\Authenticator\AuthenticatorInterface;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\UserBadge;
use Symfony\Component\Security\Http\Authenticator\Passport\Passport;
use Symfony\Component\Security\Http\Authenticator\Passport\SelfValidatingPassport;

final readonly class AssistantAuthenticator implements AuthenticatorInterface
{
    public function __construct(
        private Connections $connections,
        private SignInChallenge $challenge,
        private ?TwoFactorPolicy $twoFactorPolicy = null,
    ) {
    }

    public function supports(Request $request): bool
    {
        return true;
    }

    public function authenticate(Request $request): Passport
    {
        if (1 !== preg_match('/\ABearer (.*)\z/is', (string) $request->headers->get('Authorization'), $matches)) {
            throw new AuthenticationCredentialsNotFoundException();
        }
        $connection = 1 === preg_match('/\A[0-9a-f]+\z/', $matches[1]) && SignInUrls::ENDPOINT_ROUTE === $request->attributes->get('_route') ? $this->connections->findByAccessToken($matches[1]) : null;
        if (null === $connection || (!$connection->user->isTwoFactorEnabled() && true === $this->twoFactorPolicy?->isRequiredNow($connection->user))) {
            throw new BadCredentialsException();
        }
        $this->connections->markUsed($connection);

        $passport = new SelfValidatingPassport(new UserBadge($connection->user->getUserIdentifier(), static fn (): AbstractUser => $connection->user));
        $passport->setAttribute(AssistantToken::CONNECTION, (string) $connection->getId());
        $passport->setAttribute(AssistantToken::CLIENT_NAME, $connection->clientName);
        $passport->setAttribute(AssistantToken::LIVE_CHANGES, $connection->liveChanges);

        return $passport;
    }

    public function createToken(Passport $passport, string $firewallName): TokenInterface
    {
        $token = new AssistantToken($passport->getUser(), $firewallName, $passport->getUser()->getRoles());
        foreach ([AssistantToken::CONNECTION, AssistantToken::CLIENT_NAME, AssistantToken::LIVE_CHANGES] as $attribute) {
            $token->setAttribute($attribute, $passport->getAttribute($attribute));
        }

        return $token;
    }

    public function onAuthenticationSuccess(Request $request, TokenInterface $token, string $firewallName): ?Response
    {
        return null;
    }

    public function onAuthenticationFailure(Request $request, AuthenticationException $exception): Response
    {
        return $this->challenge->create($request);
    }
}
