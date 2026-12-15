<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Action\Sso;

use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Silverback\ApiComponentsBundle\Entity\Sso\SsoIdentity;
use Silverback\ApiComponentsBundle\Helper\AuditLog\AuditLog;
use Silverback\ApiComponentsBundle\Helper\Sso\SsoAccounts;
use Silverback\ApiComponentsBundle\Helper\Sso\SsoProviders;
use Silverback\ApiComponentsBundle\Helper\Sso\SsoRequests;
use Silverback\ApiComponentsBundle\Helper\TwoFactor\StepUp;
use Silverback\ApiComponentsBundle\Helper\User\UserMailer;
use Silverback\ApiComponentsBundle\Security\Http\AccountRequests;
use Silverback\ApiComponentsBundle\Security\Http\ProblemResponses;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

final readonly class IdentitiesAction
{
    public const string LAST_WAY_CODE = '8e3b6a2c-4d1f-4c7e-9b5a-2f0e6d7c1a94';

    public function __construct(
        private AccountRequests $requests,
        private SsoAccounts $accounts,
        private EntityManagerInterface $entityManager,
        private UserMailer $mailer,
        private StepUp $stepUp,
        private SsoProviders $providers,
        private ?LoggerInterface $logger = null,
        private ?AuditLog $auditLog = null,
    ) {
    }

    public function list(): Response
    {
        $user = $this->requests->signedInUser();
        if (null === $user) {
            return ProblemResponses::unauthorized('Sign in to see your linked accounts.');
        }

        $isAdmin = $this->accounts->isAdmin($user);

        return ProblemResponses::private(new JsonResponse(['identities' => array_map(fn (SsoIdentity $identity): array => [
            'provider' => $identity->provider,
            'name' => $this->providers->label($identity->provider),
            'email' => $identity->emailAddress,
            'linkedAt' => $identity->createdAt->format(\DATE_ATOM),
            'lastUsedAt' => $identity->lastUsedAt?->format(\DATE_ATOM),
            'needsRelink' => $identity->autoLinked && $isAdmin,
        ], $this->accounts->identities($user))]));
    }

    public function unlink(Request $request, string $provider): Response
    {
        $refusal = SsoRequests::refusal($request);
        if (null !== $refusal) {
            return $refusal;
        }
        $user = $this->requests->signedInUser();
        if (null === $user) {
            return ProblemResponses::unauthorized('Sign in to remove a linked account.');
        }
        $identity = $this->accounts->identity($user, $provider);
        if (null === $identity) {
            return ProblemResponses::private(new JsonResponse(['title' => 'An error occurred', 'status' => 404, 'detail' => 'Not Found'], 404, ['Content-Type' => 'application/problem+json']));
        }
        $body = AccountRequests::json($request);
        $password = $body['password'] ?? null;
        if (!$this->requests->isPasswordValid($user, $password)) {
            return AccountRequests::passwordViolation($user, $password);
        }
        $refusal = $this->stepUp->refuse($user, $body[ProblemResponses::CODE_PROPERTY] ?? null);
        if (null !== $refusal) {
            return $refusal;
        }
        $email = $identity->emailAddress;
        $isUnlinked = $this->entityManager->wrapInTransaction(function () use ($user, $provider, $identity): bool {
            if (!$this->accounts->lockAndHasOtherWayToSignIn($user, $provider)) {
                return false;
            }
            $this->accounts->unlink($identity);

            return true;
        });
        if (!$isUnlinked) {
            return ProblemResponses::violation('provider', 'This is the only way left to sign in to your account, so it cannot be removed.', self::LAST_WAY_CODE);
        }
        $this->logger?->notice('A {provider} account was unlinked from {username}.', ['provider' => $provider, 'username' => $user->getUsername()]);
        $this->auditLog?->record(AuditLog::SSO_UNLINKED, $user, reason: $provider, actor: $user);
        $this->mailer->sendSsoAccountUnlinkedEmail($user, $this->providers->label($provider), $email);

        return ProblemResponses::private(new JsonResponse(null, 204));
    }
}
