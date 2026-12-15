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
use Silverback\ApiComponentsBundle\Entity\Sso\SsoAuthorizationRequest;
use Silverback\ApiComponentsBundle\Entity\User\AbstractUser;
use Silverback\ApiComponentsBundle\Exception\ProviderException;
use Silverback\ApiComponentsBundle\Helper\AuditLog\AuditLog;
use Silverback\ApiComponentsBundle\Helper\Sso\AuthorizationRequests;
use Silverback\ApiComponentsBundle\Helper\Sso\PendingAuthorization;
use Silverback\ApiComponentsBundle\Helper\Sso\Provider\ProviderIdentity;
use Silverback\ApiComponentsBundle\Helper\Sso\Provider\SsoProviderInterface;
use Silverback\ApiComponentsBundle\Helper\Sso\SsoAccounts;
use Silverback\ApiComponentsBundle\Helper\Sso\SsoLandings;
use Silverback\ApiComponentsBundle\Helper\Sso\SsoProof;
use Silverback\ApiComponentsBundle\Helper\Sso\SsoProviders;
use Silverback\ApiComponentsBundle\Helper\Sso\SsoRateLimiter;
use Silverback\ApiComponentsBundle\Helper\Sso\SsoSessionStarter;
use Silverback\ApiComponentsBundle\Helper\Sso\SsoUrls;
use Silverback\ApiComponentsBundle\Helper\Sso\StateCookie;
use Silverback\ApiComponentsBundle\Helper\User\UserMailer;
use Silverback\ApiComponentsBundle\Security\Http\AccountRequests;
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
        private AccountRequests $twoFactorRequests,
        private EntityManagerInterface $entityManager,
        private UserMailer $mailer,
        private SsoProof $proof,
        private ?LoggerInterface $logger = null,
        private ?AuditLog $auditLog = null,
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
        $isLimited = null !== $this->limiter->retryAfter($request);
        $state = $this->stateCookie->state($request);
        $pending = null === $state ? null : $this->requests->consume($state);
        if (null === $pending) {
            return SsoLandings::redirect($this->urls->login([SsoLandings::ERROR => $isLimited ? SsoLandings::TOO_MANY_REQUESTS : SsoLandings::INVALID_STATE]));
        }
        if ($isLimited) {
            return $this->failed($pending, SsoLandings::TOO_MANY_REQUESTS);
        }
        if (!$pending->isUsable || $pending->provider !== $sso->id()) {
            return $this->failed($pending, SsoLandings::INVALID_STATE);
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

        return match ($pending->purpose) {
            SsoAuthorizationRequest::LINK => $this->link($pending, $identity),
            SsoAuthorizationRequest::REAUTHENTICATE => $this->reauthenticate($sso, $pending, $identity),
            default => $this->signIn($request, $pending, $identity),
        };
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

    private function reauthenticate(SsoProviderInterface $sso, PendingAuthorization $pending, ProviderIdentity $identity): RedirectResponse
    {
        $user = null === $pending->userId ? null : $this->twoFactorRequests->find($pending->userId);
        if (null === $user) {
            return $this->failed($pending, SsoLandings::INVALID_STATE);
        }
        $link = $this->accounts->identity($user, $pending->provider);
        if (null === $link || $link->subject !== $identity->subject) {
            return $this->failed($pending, SsoLandings::WRONG_ACCOUNT);
        }
        if ($link->autoLinked && $this->accounts->isAdmin($user)) {
            return $this->failed($pending, SsoLandings::LINK_REQUIRED);
        }
        if ($sso->reportsAuthenticationTime() && !$this->proof->isRecent($identity->authenticatedAt)) {
            return $this->failed($pending, SsoLandings::REAUTHENTICATION_REQUIRED);
        }
        $this->accounts->linkFor($pending->provider, $identity);
        $this->entityManager->flush();
        $response = SsoLandings::redirect($this->urls->land($pending->redirectPath, [SsoLandings::REAUTHENTICATED => $pending->provider]));
        $response->headers->setCookie($this->proof->issue($user, $pending->provider));

        return $response;
    }

    private function signIn(Request $request, PendingAuthorization $pending, ProviderIdentity $identity): RedirectResponse
    {
        $link = $this->accounts->linkFor($pending->provider, $identity);
        $user = $link?->user;
        $isAutoLinked = false;
        if (null !== $link && $link->autoLinked && $this->accounts->isAdmin($link->user)) {
            return $this->refused($pending, $link->user, SsoLandings::LINK_REQUIRED);
        }
        if (null === $user) {
            $user = $this->accounts->autoLinkCandidate($identity);
            if (null === $user) {
                return $this->failed($pending, SsoLandings::UNKNOWN_ACCOUNT);
            }
            if ($this->accounts->isAdmin($user)) {
                return $this->refused($pending, $user, SsoLandings::LINK_REQUIRED);
            }
            if (!$user->isEnabled()) {
                return $this->refused($pending, $user, SsoLandings::ACCOUNT_DISABLED);
            }
            if (SsoAccounts::LINKED !== $this->accounts->link($user, $pending->provider, $identity, true)) {
                return $this->failed($pending, SsoLandings::UNKNOWN_ACCOUNT);
            }
            $isAutoLinked = true;
        }
        $this->entityManager->flush();
        if ($isAutoLinked) {
            $this->linked($user, $pending->provider, $identity);
        }
        try {
            [$outcome, $cookies, $challenge] = $this->sessions->start($request, $user, $pending->provider);
        } catch (AccountStatusException) {
            return $this->refused($pending, $user, $user->isEnabled() ? SsoLandings::EMAIL_NOT_VERIFIED : SsoLandings::ACCOUNT_DISABLED);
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
        $this->auditLog?->record(AuditLog::SSO_LINKED, $user, reason: $provider, actor: $user);
        $this->mailer->sendSsoAccountLinkedEmail($user, $this->providers->label($provider), $identity->email);
    }

    private function refused(PendingAuthorization $pending, AbstractUser $user, string $error): RedirectResponse
    {
        $this->auditLog?->record(AuditLog::SIGN_IN, $user, AuditLog::FAILURE, $error);

        return $this->failed($pending, $error);
    }

    private function failed(PendingAuthorization $pending, string $error): RedirectResponse
    {
        return SsoLandings::redirect(SsoAuthorizationRequest::SIGN_IN !== $pending->purpose
            ? $this->urls->land($pending->redirectPath, [SsoLandings::ERROR => $error])
            : $this->urls->login([SsoLandings::ERROR => $error]));
    }
}
