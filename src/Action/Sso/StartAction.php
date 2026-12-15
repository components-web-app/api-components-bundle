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

use Silverback\ApiComponentsBundle\Entity\Sso\SsoAuthorizationRequest;
use Silverback\ApiComponentsBundle\Entity\User\AbstractUser;
use Silverback\ApiComponentsBundle\Exception\AttemptLimitException;
use Silverback\ApiComponentsBundle\Exception\ProviderException;
use Silverback\ApiComponentsBundle\Helper\Sso\AuthorizationRequests;
use Silverback\ApiComponentsBundle\Helper\Sso\Provider\SsoProviderInterface;
use Silverback\ApiComponentsBundle\Helper\Sso\SsoAccounts;
use Silverback\ApiComponentsBundle\Helper\Sso\SsoLandings;
use Silverback\ApiComponentsBundle\Helper\Sso\SsoProviders;
use Silverback\ApiComponentsBundle\Helper\Sso\SsoRateLimiter;
use Silverback\ApiComponentsBundle\Helper\Sso\SsoRequests;
use Silverback\ApiComponentsBundle\Helper\Sso\SsoUrls;
use Silverback\ApiComponentsBundle\Helper\Sso\StateCookie;
use Silverback\ApiComponentsBundle\Helper\TwoFactor\StepUp;
use Silverback\ApiComponentsBundle\Security\Http\AccountRequests;
use Silverback\ApiComponentsBundle\Security\Http\ProblemResponses;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

final readonly class StartAction
{
    public function __construct(
        private SsoProviders $providers,
        private AuthorizationRequests $requests,
        private StateCookie $stateCookie,
        private SsoUrls $urls,
        private SsoRateLimiter $limiter,
        private AccountRequests $twoFactorRequests,
        private StepUp $stepUp,
        private SsoAccounts $accounts,
    ) {
    }

    public function __invoke(Request $request, string $provider): Response
    {
        $sso = $this->providers->get($provider) ?? throw new NotFoundHttpException('This sign-in provider is not available.');
        if (null !== $this->limiter->retryAfter($request)) {
            return SsoLandings::redirect($this->urls->login(['sso_error' => SsoLandings::TOO_MANY_REQUESTS]));
        }
        try {
            [$url, $state] = $this->authorize($sso, SsoAuthorizationRequest::SIGN_IN, $this->urls->redirectPath($request->query->all()['redirect'] ?? null));
        } catch (ProviderException) {
            return SsoLandings::redirect($this->urls->login([SsoLandings::ERROR => SsoLandings::PROVIDER_ERROR]));
        }
        $response = SsoLandings::redirect($url);
        $response->headers->setCookie($this->stateCookie->create($state));

        return $response;
    }

    public function link(Request $request, string $provider): Response
    {
        [$sso, $user, $refusal] = $this->signedInStart($request, $provider, 'Sign in to link an account.');
        if (null !== $refusal) {
            return $refusal;
        }
        $body = AccountRequests::json($request);
        if (false === $this->accounts->identity($user, $sso->id())?->autoLinked) {
            return ProblemResponses::violation('provider', \sprintf('A %s account is already linked. Remove it before linking another.', $sso->label()));
        }
        $password = $body['password'] ?? null;
        if (!$this->twoFactorRequests->isPasswordValid($user, $password)) {
            return AccountRequests::passwordViolation($user, $password);
        }
        $refusal = $this->stepUp->refuse($user, $body[ProblemResponses::CODE_PROPERTY] ?? null);
        if (null !== $refusal) {
            return $refusal;
        }

        return $this->started($sso, SsoAuthorizationRequest::LINK, $body, $user);
    }

    public function reauthenticate(Request $request, string $provider): Response
    {
        [$sso, $user, $refusal] = $this->signedInStart($request, $provider, 'Sign in to confirm it is you.');
        if (null !== $refusal) {
            return $refusal;
        }
        $body = AccountRequests::json($request);
        if (null === $this->accounts->identity($user, $sso->id())) {
            return ProblemResponses::violation('provider', \sprintf('No %s account is linked.', $sso->label()));
        }

        return $this->started($sso, SsoAuthorizationRequest::REAUTHENTICATE, $body, $user);
    }

    /**
     * @return array{SsoProviderInterface, AbstractUser, null}|array{null, null, JsonResponse}
     */
    private function signedInStart(Request $request, string $provider, string $signIn): array
    {
        $refusal = SsoRequests::refusal($request);
        if (null !== $refusal) {
            return [null, null, $refusal];
        }
        $sso = $this->providers->get($provider);
        if (null === $sso) {
            return [null, null, ProblemResponses::private(new JsonResponse(['title' => 'An error occurred', 'status' => 404, 'detail' => 'This sign-in provider is not available.'], 404, ['Content-Type' => 'application/problem+json']))];
        }
        $user = $this->twoFactorRequests->signedInUser();
        if (null === $user) {
            return [null, null, ProblemResponses::unauthorized($signIn)];
        }
        $retryAfter = $this->limiter->retryAfter($request);
        if (null !== $retryAfter) {
            throw new AttemptLimitException(AttemptLimitException::TOO_MANY_REQUESTS, $retryAfter, 'Too many requests. Try again shortly.');
        }

        return [$sso, $user, null];
    }

    /**
     * @param array<array-key, mixed> $body
     */
    private function started(SsoProviderInterface $sso, string $purpose, array $body, AbstractUser $user): JsonResponse
    {
        try {
            [$url, $state] = $this->authorize($sso, $purpose, $this->urls->redirectPath($body['redirect'] ?? null), $user);
        } catch (ProviderException) {
            return ProblemResponses::private(new JsonResponse(['title' => 'An error occurred', 'status' => 502, 'detail' => \sprintf('%s is not available. Try again later.', $sso->label()), 'reason' => SsoLandings::PROVIDER_ERROR], 502, ['Content-Type' => 'application/problem+json']));
        }
        $response = ProblemResponses::private(new JsonResponse(['authorizationUrl' => $url]));
        $response->headers->setCookie($this->stateCookie->create($state));

        return $response;
    }

    /**
     * @return array{string, string}
     */
    private function authorize(SsoProviderInterface $sso, string $purpose, string $redirectPath, ?AbstractUser $user = null): array
    {
        $started = $this->requests->start($sso->id(), $purpose, $redirectPath, $user);

        return [$sso->authorizationUrl($this->urls->callback($sso->id()), $started['state'], $started['codeChallenge'], $started['nonce'], SsoAuthorizationRequest::REAUTHENTICATE === $purpose), $started['state']];
    }
}
