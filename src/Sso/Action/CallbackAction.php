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
use Silverback\ApiComponentsBundle\Entity\User\AbstractUser;
use Silverback\ApiComponentsBundle\Helper\User\UserMailer;
use Silverback\ApiComponentsBundle\Sso\AuthorizationRequests;
use Silverback\ApiComponentsBundle\Sso\Entity\SsoAuthorizationRequest;
use Silverback\ApiComponentsBundle\Sso\PendingAuthorization;
use Silverback\ApiComponentsBundle\Sso\Provider\ProviderException;
use Silverback\ApiComponentsBundle\Sso\Provider\ProviderIdentity;
use Silverback\ApiComponentsBundle\Sso\Provider\SsoProviderInterface;
use Silverback\ApiComponentsBundle\Sso\SsoAccounts;
use Silverback\ApiComponentsBundle\Sso\SsoLandings;
use Silverback\ApiComponentsBundle\Sso\SsoProviders;
use Silverback\ApiComponentsBundle\Sso\SsoRateLimiter;
use Silverback\ApiComponentsBundle\Sso\SsoSessionStarter;
use Silverback\ApiComponentsBundle\Sso\SsoUrls;
use Silverback\ApiComponentsBundle\Sso\StateCookie;
use Silverback\ApiComponentsBundle\TwoFactor\TwoFactorRequests;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Security\Core\Exception\AccountStatusException;

final readonly class CallbackAction
{
    public function __construct(
        private SsoProviders $providers,
        private AuthorizationRequests $requests,
        private StateCookie $stateCookie,
        private SsoUrls $urls,
        private SsoRateLimiter $limiter,
        private SsoAccounts $accounts,
        private SsoSessionStarter $sessions,
        private TwoFactorRequests $twoFactorRequests,
        private EntityManagerInterface $entityManager,
        private UserMailer $mailer,
        private ?LoggerInterface $logger = null,
    ) {
    }

    public function __invoke(Request $request, string $provider): Response
    {
        $sso = $this->providers->get($provider) ?? throw new NotFoundHttpException('This sign-in provider is not available.');
        $response = $this->handle($request, $sso);
        $response->headers->setCookie($this->stateCookie->clear());

        return $response;
    }

    private function handle(Request $request, SsoProviderInterface $sso): RedirectResponse
    {
        if (null !== $this->limiter->retryAfter($request)) {
            return SsoLandings::redirect($this->urls->login([SsoLandings::ERROR => SsoLandings::TOO_MANY_REQUESTS]));
        }
        $state = $this->stateCookie->state($request);
        $pending = null === $state ? null : $this->requests->consume($state);
        if (null === $pending || $pending->provider !== $sso->id()) {
            return SsoLandings::redirect($this->urls->login([SsoLandings::ERROR => SsoLandings::INVALID_STATE]));
        }
        $error = $request->query->all()['error'] ?? null;
        if (null !== $error) {
            return $this->failed($pending, 'access_denied' === $error ? SsoLandings::CANCELLED : SsoLandings::PROVIDER_ERROR);
        }
        $code = $request->query->all()['code'] ?? null;
        if (!\is_string($code) || '' === $code) {
            return $this->failed($pending, SsoLandings::PROVIDER_ERROR);
        }
        try {
            $identity = $sso->identify($code, $pending->codeVerifier, $pending->nonce, $this->urls->callback($sso->id()));
        } catch (ProviderException $exception) {
            $this->logger?->warning('A {provider} sign-in failed: {message}', ['provider' => $sso->id(), 'message' => $exception->getMessage(), 'exception' => $exception]);

            return $this->failed($pending, SsoLandings::PROVIDER_ERROR);
        }

        return SsoAuthorizationRequest::LINK === $pending->purpose ? $this->link($pending, $identity) : $this->signIn($request, $pending, $identity);
    }

    private function link(PendingAuthorization $pending, ProviderIdentity $identity): RedirectResponse
    {
        $user = null === $pending->userId ? null : $this->twoFactorRequests->find($pending->userId);
        if (null === $user) {
            return $this->failed($pending, SsoLandings::INVALID_STATE);
        }
        $isNew = null === $this->accounts->identity($user, $pending->provider);
        $result = $this->accounts->link($user, $pending->provider, $identity);
        if (SsoAccounts::LINKED !== $result) {
            return $this->failed($pending, SsoLandings::ALREADY_LINKED);
        }
        $this->entityManager->flush();
        if ($isNew) {
            $this->linked($user, $pending->provider, $identity);
        }

        return SsoLandings::redirect($this->urls->land($pending->redirectPath, [SsoLandings::LINKED => $pending->provider]));
    }

    private function signIn(Request $request, PendingAuthorization $pending, ProviderIdentity $identity): RedirectResponse
    {
        $user = $this->accounts->userFor($pending->provider, $identity);
        $isAutoLinked = false;
        if (null === $user) {
            $user = $this->accounts->autoLinkCandidate($identity);
            if (null === $user) {
                return $this->failed($pending, SsoLandings::UNKNOWN_ACCOUNT);
            }
            if ($this->accounts->isAdmin($user)) {
                return $this->failed($pending, SsoLandings::LINK_REQUIRED);
            }
            if (!$user->isEnabled()) {
                return $this->failed($pending, SsoLandings::ACCOUNT_DISABLED);
            }
            if (SsoAccounts::LINKED !== $this->accounts->link($user, $pending->provider, $identity)) {
                return $this->failed($pending, SsoLandings::UNKNOWN_ACCOUNT);
            }
            $isAutoLinked = true;
        }
        $this->entityManager->flush();
        if ($isAutoLinked) {
            $this->linked($user, $pending->provider, $identity);
        }
        try {
            [$outcome, $cookies, $challenge] = $this->sessions->start($request, $user);
        } catch (AccountStatusException) {
            return $this->failed($pending, $user->isEnabled() ? SsoLandings::EMAIL_NOT_VERIFIED : SsoLandings::ACCOUNT_DISABLED);
        }
        $response = SsoLandings::redirect(match ($outcome) {
            SsoSessionStarter::TWO_FACTOR => $this->urls->login([SsoLandings::TWO_FACTOR => '1', ...$challenge, 'redirect' => $pending->redirectPath]),
            SsoSessionStarter::TWO_FACTOR_ENROLMENT => $this->urls->login([SsoLandings::TWO_FACTOR_ENROLMENT => '1', 'redirect' => $pending->redirectPath]),
            default => $this->urls->land($pending->redirectPath),
        });
        foreach ($cookies as $cookie) {
            $response->headers->setCookie($cookie);
        }

        return $response;
    }

    private function linked(AbstractUser $user, string $provider, ProviderIdentity $identity): void
    {
        $this->logger?->notice('A {provider} account was linked to {username}.', ['provider' => $provider, 'username' => $user->getUsername()]);
        $this->mailer->sendSsoAccountLinkedEmail($user, SsoProviders::name($provider), $identity->email);
    }

    private function failed(PendingAuthorization $pending, string $error): RedirectResponse
    {
        return SsoLandings::redirect(SsoAuthorizationRequest::LINK === $pending->purpose
            ? $this->urls->land($pending->redirectPath, [SsoLandings::ERROR => $error])
            : $this->urls->login([SsoLandings::ERROR => $error]));
    }
}
