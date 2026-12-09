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
use Silverback\ApiComponentsBundle\Mcp\SignIn\Connections;
use Silverback\ApiComponentsBundle\Mcp\SignIn\SignInUrls;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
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
    ) {
    }

    public function supports(Request $request): bool
    {
        return true;
    }

    public function authenticate(Request $request): Passport
    {
        $isBearer = 1 === preg_match('/\ABearer ([0-9a-f]+)\z/i', (string) $request->headers->get('Authorization'), $matches);
        $connection = $isBearer && SignInUrls::ENDPOINT_ROUTE === $request->attributes->get('_route') ? $this->connections->findByAccessToken($matches[1]) : null;
        if (null === $connection) {
            throw new BadCredentialsException();
        }
        $this->connections->markUsed($connection);

        return new SelfValidatingPassport(new UserBadge($connection->user->getUserIdentifier(), static fn (): AbstractUser => $connection->user));
    }

    public function createToken(Passport $passport, string $firewallName): TokenInterface
    {
        return new AssistantToken($passport->getUser(), $firewallName, $passport->getUser()->getRoles());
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
