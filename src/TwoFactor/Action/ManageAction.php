<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\TwoFactor\Action;

use Psr\Log\LoggerInterface;
use Silverback\ApiComponentsBundle\AuditLog\AuditLog;
use Silverback\ApiComponentsBundle\AuditLog\EventListener\SignInAuditListener;
use Silverback\ApiComponentsBundle\Entity\User\AbstractUser;
use Silverback\ApiComponentsBundle\TwoFactor\Entity\TwoFactorPasskey;
use Silverback\ApiComponentsBundle\TwoFactor\Passkeys;
use Silverback\ApiComponentsBundle\TwoFactor\SecondFactor;
use Silverback\ApiComponentsBundle\TwoFactor\SessionIssuer;
use Silverback\ApiComponentsBundle\TwoFactor\TotpAuthenticator;
use Silverback\ApiComponentsBundle\TwoFactor\TwoFactorCookies;
use Silverback\ApiComponentsBundle\TwoFactor\TwoFactorPolicy;
use Silverback\ApiComponentsBundle\TwoFactor\TwoFactorRequests;
use Silverback\ApiComponentsBundle\TwoFactor\TwoFactorResponses;
use Silverback\ApiComponentsBundle\TwoFactor\TwoFactorStore;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

final readonly class ManageAction
{
    public function __construct(
        private TwoFactorRequests $requests,
        private TwoFactorCookies $cookies,
        private TwoFactorStore $store,
        private SecondFactor $secondFactor,
        private Passkeys $passkeys,
        private SessionIssuer $sessions,
        private TwoFactorPolicy $policy,
        private string $issuer,
        private ?LoggerInterface $logger = null,
        private ?AuditLog $auditLog = null,
    ) {
    }

    public function status(Request $request): Response
    {
        $user = $this->enrolling($request) ?? $this->requests->signedInUser();
        if (null === $user) {
            return self::signIn();
        }

        return TwoFactorResponses::private(new JsonResponse([
            'enabled' => $user->isTwoFactorEnabled(),
            'methods' => $this->secondFactor->methods($user),
            'enrolMethods' => $this->secondFactor->enrolMethods($user),
            'required' => $this->policy->isRequired($user),
            'recoveryCodesRemaining' => $user->isTwoFactorEnabled() ? $this->store->recoveryCodeCount($user) : 0,
            'passkeysAvailable' => $this->passkeys->isEnabled(),
            'passkeys' => array_map(self::passkey(...), $this->store->passkeys($user)),
            'trustedDeviceDays' => null === ($lifetime = $this->policy->trustedDeviceLifetime($user)) ? null : intdiv($lifetime, 86400),
            'setupSkipDays' => $this->policy->setupSkipDays(),
            'setupSkip' => $this->policy->setupSkip($user),
            'canSkipSetup' => $this->policy->canSkipSetup($user),
            'setupSkipDeadlineEnforced' => $this->policy->isSetupSkipDeadlineEnforced(),
        ]));
    }

    public function skip(Request $request): Response
    {
        TwoFactorRequests::json($request);
        $user = $this->enrolling($request);
        if (null === $user) {
            return self::signIn();
        }
        if (!$this->policy->canSkipSetup($user)) {
            return TwoFactorResponses::forbidden(TwoFactorResponses::SETUP_SKIP_NOT_ALLOWED, 'Two-factor sign-in must be set up now.');
        }
        $this->store->skipSetup($user);
        $this->auditLog?->record(AuditLog::TWO_FACTOR_SETUP_SKIPPED, $user, actor: $user);
        $this->logger?->notice('Setting up two-factor sign-in was skipped by {username}.', ['username' => $user->getUsername()]);
        $response = $this->withSession($request, new JsonResponse(null, 204), $user, false, true);
        $response->headers->setCookie($this->cookies->clearEnrolment());

        return $response;
    }

    public function startTotp(Request $request): Response
    {
        $user = $this->enrolling($request) ?? $this->requests->signedInUser();
        if (null === $user) {
            return self::signIn();
        }
        if (self::isTotpOn($user)) {
            return self::alreadyOn();
        }
        $refusal = $this->refuseToEnrol($user, $request);
        if (null !== $refusal) {
            return $refusal;
        }
        $secret = $this->store->startEnrolment($user);

        return TwoFactorResponses::private(new JsonResponse(['otpauthUri' => TotpAuthenticator::provisioningUri($secret, $user->getUsername(), $this->issuer)]));
    }

    public function confirmTotp(Request $request): Response
    {
        $body = TwoFactorRequests::json($request);
        $enrolling = $this->enrolling($request);
        $user = $enrolling ?? $this->requests->signedInUser();
        if (null === $user) {
            return self::signIn();
        }
        if (self::isTotpOn($user)) {
            return self::alreadyOn();
        }
        $secret = $this->store->secret($user);
        if (null === $secret) {
            return TwoFactorResponses::violation('code', 'Start setting up two-factor sign-in first.');
        }
        $code = $body['code'] ?? null;
        if (null === $code || '' === $code) {
            return TwoFactorResponses::violation('code', 'Enter the code from your authenticator app.');
        }
        if (!$this->secondFactor->verifyTotpSecret($user, $secret, $code, $request)) {
            return TwoFactorResponses::violation('code', 'That code is not valid. Enter the code your authenticator app shows now.');
        }
        if ($user->isTwoFactorEnabled()) {
            $this->store->bumpStamp($user);
            $this->logger?->notice('An authenticator app was added by {username}.', ['username' => $user->getUsername()]);

            return TwoFactorResponses::private(new JsonResponse(null, 204));
        }

        return $this->turnOn($request, $user, null !== $enrolling);
    }

    public function disable(Request $request): Response
    {
        $user = $this->requests->signedInUser();
        if (null === $user) {
            return self::signIn();
        }
        if (!$user->isTwoFactorEnabled()) {
            return TwoFactorResponses::private(new JsonResponse(null, 204));
        }
        if ($this->policy->isRequiredNow($user)) {
            return TwoFactorResponses::forbidden(TwoFactorResponses::REQUIRED, 'Two-factor sign-in is required for your account, so it cannot be turned off.');
        }
        $refusal = $this->refuse($user, TwoFactorRequests::json($request), $request);
        if (null !== $refusal) {
            return $refusal;
        }
        $this->store->disable($user);
        $this->sessions->expireAll($user);
        $this->logger?->notice('Two-factor sign-in was turned off by {username}.', ['username' => $user->getUsername()]);

        return $this->withSession($request, new JsonResponse(null, 204), $user, false, false);
    }

    public function recoveryCodes(Request $request): Response
    {
        $user = $this->requests->signedInUser();
        if (null === $user) {
            return self::signIn();
        }
        if (!$user->isTwoFactorEnabled()) {
            return self::off();
        }
        $refusal = $this->refuse($user, TwoFactorRequests::json($request), $request);
        if (null !== $refusal) {
            return $refusal;
        }

        return TwoFactorResponses::private(new JsonResponse(['recoveryCodes' => $this->store->replaceRecoveryCodes($user)]));
    }

    public function passkeyCreationOptions(Request $request): Response
    {
        $user = $this->enrolling($request) ?? $this->requests->signedInUser();
        if (null === $user) {
            return self::signIn();
        }
        if (!$this->passkeys->isEnabled()) {
            return self::noPasskeys();
        }
        $refusal = $this->refuseToEnrol($user, $request);
        if (null !== $refusal) {
            return $refusal;
        }

        return TwoFactorResponses::private(new JsonResponse($this->passkeys->creationOptions($user, $this->registrationBinding($request, $user))));
    }

    public function registerPasskey(Request $request): Response
    {
        $enrolling = $this->enrolling($request);
        $user = $enrolling ?? $this->requests->signedInUser();
        if (null === $user) {
            return self::signIn();
        }
        if (!$this->passkeys->isEnabled()) {
            return self::noPasskeys();
        }
        $body = TwoFactorRequests::json($request);
        $name = $body['name'] ?? 'Passkey';
        if (!\is_string($name) || '' === trim($name) || mb_strlen($name) > TwoFactorPasskey::NAME_MAX_LENGTH) {
            return TwoFactorResponses::violation('name', \sprintf('Name the passkey in 1 to %d characters.', TwoFactorPasskey::NAME_MAX_LENGTH));
        }
        $passkey = $this->passkeys->register($user, $body['credential'] ?? null, $this->registrationBinding($request, $user), trim($name));
        if (null === $passkey) {
            return TwoFactorResponses::violation('credential', 'The passkey could not be added. Ask for new options and try again.');
        }
        $this->logger?->notice('A passkey was added by {username}.', ['username' => $user->getUsername()]);
        if (!$user->isTwoFactorEnabled()) {
            return $this->turnOn($request, $user, null !== $enrolling);
        }
        $this->store->bumpStamp($user);

        return TwoFactorResponses::private(new JsonResponse(self::passkey($passkey), 201));
    }

    public function deletePasskey(Request $request, string $id): Response
    {
        $user = $this->requests->signedInUser();
        if (null === $user) {
            return self::signIn();
        }
        $passkey = $this->store->passkey($user, $id);
        if (null === $passkey) {
            return TwoFactorResponses::private(new JsonResponse(['title' => 'An error occurred', 'status' => 404, 'detail' => 'Not Found'], 404, ['Content-Type' => 'application/problem+json']));
        }
        if (!TwoFactorStore::hasTotp($user) && \count($this->store->passkeys($user)) < 2) {
            return TwoFactorResponses::conflict(TwoFactorResponses::LAST_FACTOR, 'This passkey is your only second factor. Add an authenticator app first, or turn two-factor sign-in off.');
        }
        $refusal = $this->refuse($user, TwoFactorRequests::json($request), $request);
        if (null !== $refusal) {
            return $refusal;
        }
        $this->store->removePasskey($passkey);
        $this->store->bumpStamp($user);
        $this->logger?->notice('A passkey was removed by {username}.', ['username' => $user->getUsername()]);

        return TwoFactorResponses::private(new JsonResponse(null, 204));
    }

    /**
     * @param array<array-key, mixed> $body
     */
    private function refuse(AbstractUser $user, array $body, Request $request): ?JsonResponse
    {
        if (!$this->requests->isPasswordValid($user, $body['password'] ?? null)) {
            return TwoFactorRequests::passwordViolation($user, $body['password'] ?? null);
        }
        $factor = $body['code'] ?? null;
        $methods = $this->secondFactor->methods($user);
        if (null === $factor || '' === $factor) {
            return TwoFactorResponses::codeViolation($methods, false, 'code');
        }

        return null === $this->secondFactor->verify($user, $factor, $this->requests->sessionBinding(), $request) ? TwoFactorResponses::codeViolation($methods, true, 'code') : null;
    }

    private function refuseToEnrol(AbstractUser $user, Request $request): ?JsonResponse
    {
        if (null !== $this->enrolling($request)) {
            return null;
        }
        $body = TwoFactorRequests::json($request);
        if ($user->isTwoFactorEnabled()) {
            return $this->refuse($user, $body, $request);
        }

        return $this->requests->isPasswordValid($user, $body['password'] ?? null) ? null : TwoFactorRequests::passwordViolation($user, $body['password'] ?? null);
    }

    private function turnOn(Request $request, AbstractUser $user, bool $isEnrolling): JsonResponse
    {
        $codes = $this->store->enable($user);
        $this->sessions->expireAll($user);
        $this->logger?->notice('Two-factor sign-in was turned on by {username}.', ['username' => $user->getUsername()]);
        $response = $this->withSession($request, new JsonResponse(['recoveryCodes' => $codes]), $user, true, $isEnrolling);
        if ($isEnrolling) {
            $response->headers->setCookie($this->cookies->clearEnrolment());
        }

        return $response;
    }

    private function registrationBinding(Request $request, AbstractUser $user): string
    {
        $token = $this->enrolmentToken($request);

        return (null === $token ? $this->requests->sessionBinding() : 'enrolment:' . $token['n']) . '|stamp:' . $user->getTwoFactorStamp();
    }

    private function enrolling(Request $request): ?AbstractUser
    {
        $token = $this->enrolmentToken($request);

        return null === $token ? null : $this->requests->find($token['sub']);
    }

    /**
     * @return array{sub: string, iat: int, exp: int, n: string, c: array<string, scalar>}|null
     */
    private function enrolmentToken(Request $request): ?array
    {
        $token = $this->cookies->readEnrolment($request);
        if (null === $token) {
            return null;
        }
        $user = $this->requests->find($token['sub']);

        return null !== $user && TwoFactorCookies::isCurrentFor($token, $user) ? $token : null;
    }

    private static function isTotpOn(AbstractUser $user): bool
    {
        return $user->isTwoFactorEnabled() && TwoFactorStore::hasTotp($user);
    }

    private function withSession(Request $request, JsonResponse $response, AbstractUser $user, bool $isTwoFactorVerified, bool $isSignIn): JsonResponse
    {
        $provider = $isSignIn ? TwoFactorCookies::ssoProvider($this->cookies->readEnrolment($request) ?? ['c' => []]) : null;
        if (null !== $provider) {
            $request->attributes->set(SignInAuditListener::SSO_PROVIDER_ATTRIBUTE, $provider);
        }
        $session = $isSignIn ? $this->sessions->issue($user, $isTwoFactorVerified) : $this->sessions->reissue($request, $user, $isTwoFactorVerified);
        foreach ($session->headers->getCookies() as $cookie) {
            $response->headers->setCookie($cookie);
        }

        return TwoFactorResponses::private($response);
    }

    /**
     * @return array<string, mixed>
     */
    private static function passkey(TwoFactorPasskey $passkey): array
    {
        return [
            'id' => (string) $passkey->getId(),
            'name' => $passkey->name,
            'createdAt' => $passkey->createdAt->format(\DATE_ATOM),
            'lastUsedAt' => $passkey->lastUsedAt?->format(\DATE_ATOM),
        ];
    }

    private static function signIn(): JsonResponse
    {
        return TwoFactorResponses::unauthorized('Sign in to manage two-factor sign-in.');
    }

    private static function alreadyOn(): JsonResponse
    {
        return TwoFactorResponses::private(new JsonResponse(['title' => 'An error occurred', 'status' => 409, 'detail' => 'Two-factor sign-in is already on.'], 409, ['Content-Type' => 'application/problem+json']));
    }

    private static function off(): JsonResponse
    {
        return TwoFactorResponses::private(new JsonResponse(['title' => 'An error occurred', 'status' => 409, 'detail' => 'Two-factor sign-in is off.'], 409, ['Content-Type' => 'application/problem+json']));
    }

    private static function noPasskeys(): JsonResponse
    {
        return TwoFactorResponses::private(new JsonResponse(['title' => 'An error occurred', 'status' => 404, 'detail' => 'Passkeys are not set up for this site.'], 404, ['Content-Type' => 'application/problem+json']));
    }
}
