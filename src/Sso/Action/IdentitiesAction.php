<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Sso\Action;

use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Silverback\ApiComponentsBundle\Helper\User\UserMailer;
use Silverback\ApiComponentsBundle\Sso\Entity\SsoIdentity;
use Silverback\ApiComponentsBundle\Sso\SsoAccounts;
use Silverback\ApiComponentsBundle\Sso\SsoProviders;
use Silverback\ApiComponentsBundle\TwoFactor\TwoFactorRequests;
use Silverback\ApiComponentsBundle\TwoFactor\TwoFactorResponses;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;

final readonly class IdentitiesAction
{
    public const string LAST_WAY_CODE = '8e3b6a2c-4d1f-4c7e-9b5a-2f0e6d7c1a94';

    public function __construct(
        private TwoFactorRequests $requests,
        private SsoAccounts $accounts,
        private EntityManagerInterface $entityManager,
        private UserMailer $mailer,
        private ?LoggerInterface $logger = null,
    ) {
    }

    public function list(): Response
    {
        $user = $this->requests->signedInUser();
        if (null === $user) {
            return TwoFactorResponses::unauthorized('Sign in to see your linked accounts.');
        }

        return TwoFactorResponses::private(new JsonResponse(['identities' => array_map(static fn (SsoIdentity $identity): array => [
            'provider' => $identity->provider,
            'name' => SsoProviders::name($identity->provider),
            'email' => $identity->emailAddress,
            'linkedAt' => $identity->createdAt->format(\DATE_ATOM),
            'lastUsedAt' => $identity->lastUsedAt?->format(\DATE_ATOM),
        ], $this->accounts->identities($user))]));
    }

    public function unlink(string $provider): Response
    {
        $user = $this->requests->signedInUser();
        if (null === $user) {
            return TwoFactorResponses::unauthorized('Sign in to remove a linked account.');
        }
        $identity = $this->accounts->identity($user, $provider);
        if (null === $identity) {
            return TwoFactorResponses::private(new JsonResponse(['title' => 'An error occurred', 'status' => 404, 'detail' => 'Not Found'], 404, ['Content-Type' => 'application/problem+json']));
        }
        if (!$this->accounts->hasOtherWayToSignIn($user, $provider)) {
            return TwoFactorResponses::violation('provider', 'This is the only way left to sign in to your account, so it cannot be removed.', self::LAST_WAY_CODE);
        }
        $email = $identity->emailAddress;
        $this->accounts->unlink($identity);
        $this->entityManager->flush();
        $this->logger?->notice('A {provider} account was unlinked from {username}.', ['provider' => $provider, 'username' => $user->getUsername()]);
        $this->mailer->sendSsoAccountUnlinkedEmail($user, SsoProviders::name($provider), $email);

        return TwoFactorResponses::private(new JsonResponse(null, 204));
    }
}
