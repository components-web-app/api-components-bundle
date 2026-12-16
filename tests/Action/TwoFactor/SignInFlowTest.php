<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Tests\Action\TwoFactor;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Silverback\ApiComponentsBundle\Action\TwoFactor\SignInAction;
use Silverback\ApiComponentsBundle\Helper\TwoFactor\SecondFactor;
use Silverback\ApiComponentsBundle\Helper\TwoFactor\SessionIssuer;
use Silverback\ApiComponentsBundle\Helper\TwoFactor\TotpAuthenticator;
use Silverback\ApiComponentsBundle\Helper\TwoFactor\TwoFactorCookies;
use Silverback\ApiComponentsBundle\Helper\TwoFactor\TwoFactorPolicy;
use Silverback\ApiComponentsBundle\Helper\TwoFactor\TwoFactorStore;
use Silverback\ApiComponentsBundle\Repository\TwoFactor\TwoFactorPasskeyRepository;
use Silverback\ApiComponentsBundle\Repository\TwoFactor\TwoFactorRecoveryCodeRepository;
use Silverback\ApiComponentsBundle\Security\Http\AccountRequests;
use Silverback\ApiComponentsBundle\Security\Http\ProblemResponses;
use Silverback\ApiComponentsBundle\Security\TwoFactorAuthenticationSuccessHandler;
use Silverback\ApiComponentsBundle\Tests\Helper\TwoFactor\TwoFactorHarnessTrait;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;
use Symfony\Component\HttpKernel\Exception\UnsupportedMediaTypeHttpException;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Http\Authentication\AuthenticationSuccessHandlerInterface;
use Symfony\Component\Security\Http\Authenticator\Token\PostAuthenticationToken;

#[CoversClass(TwoFactorAuthenticationSuccessHandler::class)]
#[CoversClass(SignInAction::class)]
#[CoversClass(SessionIssuer::class)]
#[CoversClass(TwoFactorCookies::class)]
#[CoversClass(SecondFactor::class)]
#[CoversClass(AccountRequests::class)]
#[CoversClass(TwoFactorStore::class)]
#[CoversClass(TwoFactorPasskeyRepository::class)]
#[CoversClass(TwoFactorRecoveryCodeRepository::class)]
#[CoversClass(ProblemResponses::class)]
final class SignInFlowTest extends TestCase
{
    use TwoFactorHarnessTrait;

    protected function setUp(): void
    {
        $this->setUpTwoFactor();
    }

    public function test_a_user_with_two_factor_gets_a_challenge_and_only_the_challenge_cookie(): void
    {
        [$user] = $this->enrolledUser();

        $response = $this->handler()->onAuthenticationSuccess(self::jsonRequest(), self::token($user));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(['twoFactor' => ['methods' => ['totp', 'recovery'], 'trustedDeviceDays' => 30]], self::body($response));
        self::assertSame([TwoFactorCookies::CHALLENGE], array_map(static fn (Cookie $cookie): string => $cookie->getName(), $response->headers->getCookies()));
        $cookie = self::cookie($response, TwoFactorCookies::CHALLENGE);
        self::assertSame('/_api/2fa', $cookie->getPath());
        self::assertSame('example.com', $cookie->getDomain());
        self::assertSame('none', $cookie->getSameSite());
        self::assertTrue($cookie->isSecure());
        self::assertTrue($cookie->isHttpOnly());
        self::assertSame($this->clock->now()->getTimestamp() + 300, $cookie->getExpiresTime());
        self::assertSame([], $this->issuedTokens);
    }

    public function test_a_user_without_two_factor_goes_to_the_inner_handler(): void
    {
        $user = $this->persistUser();
        $inner = $this->createMock(AuthenticationSuccessHandlerInterface::class);
        $inner->expects(self::once())->method('onAuthenticationSuccess')->willReturn(new Response('', 204));

        self::assertSame(204, $this->handler($inner)->onAuthenticationSuccess(self::jsonRequest(), self::token($user))->getStatusCode());
    }

    public function test_a_token_whose_user_is_not_a_bundle_user_goes_to_the_inner_handler(): void
    {
        $token = $this->createStub(TokenInterface::class);
        $inner = $this->createMock(AuthenticationSuccessHandlerInterface::class);
        $inner->expects(self::once())->method('onAuthenticationSuccess')->willReturn(new Response('', 204));

        self::assertSame(204, $this->handler($inner)->onAuthenticationSuccess(self::jsonRequest(), $token)->getStatusCode());
    }

    public function test_an_unenrolled_required_user_gets_a_403_and_an_enrolment_cookie(): void
    {
        $this->setUpTwoFactor(['ROLE_CMS_ADMIN']);
        $user = $this->persistUser()->setRoles(['ROLE_ADMIN']);

        $response = $this->handler()->onAuthenticationSuccess(self::jsonRequest(), self::token($user));

        self::assertSame(403, $response->getStatusCode());
        self::assertSame(ProblemResponses::ENROLMENT_REQUIRED, self::body($response)['reason']);
        self::assertSame([TwoFactorCookies::ENROLMENT], array_map(static fn (Cookie $cookie): string => $cookie->getName(), $response->headers->getCookies()));
        self::assertSame([], $this->issuedTokens);
    }

    public function test_a_trusted_device_signs_in_with_the_proof(): void
    {
        [$user] = $this->enrolledUser();
        $request = self::jsonRequest(cookies: [$this->cookies->trustedDevices($user, 3600)[0]]);

        $response = $this->handler()->onAuthenticationSuccess($request, self::token($user));

        self::assertSame(['user+tfa'], $this->issuedTokens);
        self::assertSame('no-store, private', $response->headers->get('Cache-Control'));
        self::assertFalse($this->proof->isProven($user));
    }

    public function test_a_trusted_device_is_ignored_when_the_policy_refuses_it(): void
    {
        $this->setUpTwoFactor(trustedDevices: false);
        [$user] = $this->enrolledUser();

        $response = $this->handler()->onAuthenticationSuccess(self::jsonRequest(cookies: [$this->cookies->trustedDevices($user, 3600)[0]]), self::token($user));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame([], $this->issuedTokens);
    }

    public function test_a_trusted_device_cookie_from_before_a_stamp_change_is_ignored(): void
    {
        [$user] = $this->enrolledUser();
        $cookie = $this->cookies->trustedDevices($user, 3600)[0];
        $this->store->bumpStamp($user);

        self::assertSame(200, $this->handler()->onAuthenticationSuccess(self::jsonRequest(cookies: [$cookie]), self::token($user))->getStatusCode());
    }

    public function test_a_valid_code_issues_the_session_clears_the_challenge_and_can_trust_the_device(): void
    {
        [$user, $secret] = $this->enrolledUser();
        $challenge = $this->cookies->challenge($user);

        $response = $this->action()->verify(self::jsonRequest(['code' => $this->code($secret), 'trustDevice' => true], [$challenge]));

        self::assertSame(204, $response->getStatusCode());
        self::assertSame(['user+tfa'], $this->issuedTokens);
        self::assertNotNull(self::cookie($response, 'api_components'));
        self::assertSame(1, self::cookie($response, TwoFactorCookies::CHALLENGE)->getExpiresTime());
        $trusted = array_values(array_filter($response->headers->getCookies(), static fn (Cookie $cookie): bool => TwoFactorCookies::TRUSTED_DEVICE === $cookie->getName()));
        self::assertSame(['/_api/login', '/_api/sso/'], array_map(static fn (Cookie $cookie): string => $cookie->getPath(), $trusted));
        self::assertSame($trusted[0]->getValue(), $trusted[1]->getValue());
        self::assertSame([$this->clock->now()->getTimestamp() + 30 * 86400, $this->clock->now()->getTimestamp() + 30 * 86400], array_map(static fn (Cookie $cookie): int => $cookie->getExpiresTime(), $trusted));
        self::assertNull($this->tokenStorage->getToken());
    }

    public function test_a_device_is_trusted_only_when_asked_and_allowed(): void
    {
        [$user, $secret] = $this->enrolledUser();

        $response = $this->action()->verify(self::jsonRequest(['code' => $this->code($secret), 'trustDevice' => 'yes'], [$this->cookies->challenge($user)]));

        self::assertSame(204, $response->getStatusCode());
        self::assertNull(self::cookie($response, TwoFactorCookies::TRUSTED_DEVICE));
    }

    public function test_a_missing_or_wrong_code_is_a_violation_on_code_naming_the_methods(): void
    {
        [$user] = $this->enrolledUser();
        $challenge = $this->cookies->challenge($user);

        $missing = $this->action()->verify(self::jsonRequest([], [$challenge]));
        $wrong = $this->action()->verify(self::jsonRequest(['code' => '000000'], [$challenge]));

        self::assertSame(422, $missing->getStatusCode());
        self::assertSame(['propertyPath' => 'code', 'message' => 'Confirm with a code from your authenticator app or a recovery code.', 'code' => ProblemResponses::CODE_REQUIRED, 'hint' => 'totp,recovery', 'payload' => ['methods' => ['totp', 'recovery']]], self::body($missing)['violations'][0]);
        self::assertSame('That code is not valid. Confirm with a code from your authenticator app or a recovery code.', self::body($wrong)['violations'][0]['message']);
        self::assertSame([], $this->issuedTokens);
    }

    public function test_a_challenge_that_is_missing_expired_for_a_disabled_user_or_from_before_a_stamp_change_is_a_401(): void
    {
        [$user, $secret] = $this->enrolledUser();
        $challenge = $this->cookies->challenge($user);
        $body = ['code' => $this->code($secret)];

        self::assertSame(401, $this->action()->verify(self::jsonRequest($body))->getStatusCode());
        $this->store->bumpStamp($user);
        self::assertSame(401, $this->action()->verify(self::jsonRequest($body, [$challenge]))->getStatusCode());
        $fresh = $this->cookies->challenge($user);
        $this->clock->sleep(300);
        self::assertSame(401, $this->action()->verify(self::jsonRequest($body, [$fresh]))->getStatusCode());
        $user->setEnabled(false);
        $this->entityManager->flush();
        self::assertSame(401, $this->action()->verify(self::jsonRequest($body, [$this->cookies->challenge($user)]))->getStatusCode());
        self::assertSame('The sign-in has expired. Sign in again.', self::body($this->action()->verify(self::jsonRequest($body)))['detail']);
    }

    public function test_a_challenge_for_a_user_whose_two_factor_was_turned_off_is_a_401(): void
    {
        [$user, $secret] = $this->enrolledUser();
        $challenge = $this->cookies->challenge($user);
        $user->setTwoFactorEnabled(false);
        $this->entityManager->flush();

        self::assertSame(401, $this->action()->verify(self::jsonRequest(['code' => $this->code($secret)], [$challenge]))->getStatusCode());
    }

    public function test_a_recovery_code_signs_in_once_and_is_logged(): void
    {
        $logger = new class extends AbstractLogger {
            /** @var list<array{mixed, string}> */
            public array $records = [];

            public function log($level, \Stringable|string $message, array $context = []): void
            {
                $this->records[] = [$level, (string) $message];
            }
        };
        [$user, , $codes] = $this->enrolledUser();
        $secondFactor = new SecondFactor($this->store, new TotpAuthenticator($this->clock), $this->passkeys, $this->codeLimiter, $logger);

        self::assertSame(TwoFactorStore::RECOVERY, $secondFactor->verify($user, strtolower(substr($codes[0], 0, 5) . '-' . substr($codes[0], 5)), 'b', new Request()));
        self::assertNull($secondFactor->verify($user, $codes[0], 'b', new Request()));
        self::assertSame([['notice', 'A two-factor recovery code was used by {username}.']], $logger->records);
        self::assertSame(9, $this->store->recoveryCodeCount($user));
    }

    public function test_a_code_is_refused_for_a_user_without_two_factor_or_of_the_wrong_type(): void
    {
        [$user, $secret] = $this->enrolledUser();
        $other = $this->persistUser('other');

        self::assertNull($this->secondFactor->verify($other, $this->code($secret), 'b', new Request()));
        self::assertNull($this->secondFactor->verify($user, 123456, 'b', new Request()));
        self::assertNull($this->secondFactor->verify($user, ['not' => 'a passkey'], 'b', new Request()));
        self::assertSame(TwoFactorStore::TOTP, $this->secondFactor->verify($user, substr($this->code($secret), 0, 3) . ' ' . substr($this->code($secret), 3), 'b', new Request()));
        self::assertSame([], $this->secondFactor->methods($other));
    }

    public function test_the_network_limit_counts_every_attempt_by_address(): void
    {
        $request = self::jsonRequest();
        for ($user = 0; $user < 6; ++$user) {
            [$enrolled] = $this->enrolledUser('user' . $user);
            for ($attempt = 0; $attempt < 5; ++$attempt) {
                self::assertNull($this->secondFactor->verify($enrolled, '123456', 'b', $request));
            }
        }

        $this->expectException(TooManyRequestsHttpException::class);
        $this->secondFactor->verify($this->persistUser('fresh'), '123456', 'b', $request);
    }

    public function test_confirming_a_secret_claims_its_step(): void
    {
        $user = $this->persistUser();
        $secret = $this->store->startEnrolment($user);

        self::assertFalse($this->secondFactor->verifyTotpSecret($user, $secret, 123456, new Request()));
        self::assertFalse($this->secondFactor->verifyTotpSecret($user, $secret, '12345a', new Request()));
        self::assertTrue($this->secondFactor->verifyTotpSecret($user, $secret, ' ' . $this->code($secret), new Request()));
        self::assertFalse($this->secondFactor->verifyTotpSecret($user, $secret, $this->code($secret), new Request()));
    }

    public function test_passkey_sign_in_options_come_from_the_challenge_or_the_session(): void
    {
        [$user] = $this->enrolledUser();

        $fromChallenge = $this->action()->passkeyOptions(self::jsonRequest(cookies: [$this->cookies->challenge($user)]));
        self::assertSame(200, $fromChallenge->getStatusCode());
        self::assertSame('example.com', self::body($fromChallenge)['rpId']);
        self::assertSame('no-store, private', $fromChallenge->headers->get('Cache-Control'));

        self::assertSame(401, $this->action()->passkeyOptions(self::jsonRequest())->getStatusCode());
        $this->signInWithSession($user);
        self::assertSame(200, $this->action()->passkeyOptions(self::jsonRequest())->getStatusCode());
        $this->signInWithSession($this->persistUser('plain'));
        self::assertSame(401, $this->action()->passkeyOptions(self::jsonRequest())->getStatusCode());
    }

    public function test_passkey_options_are_a_404_when_passkeys_are_not_set_up(): void
    {
        $this->setUpTwoFactor(rpId: null);
        [$user] = $this->enrolledUser();

        self::assertSame(404, $this->action()->passkeyOptions(self::jsonRequest(cookies: [$this->cookies->challenge($user)]))->getStatusCode());
    }

    public function test_a_body_must_be_a_json_object(): void
    {
        self::assertSame([], AccountRequests::json(new Request()));
        self::assertSame(['a' => 1], AccountRequests::json(Request::create('/', 'POST', server: ['CONTENT_TYPE' => 'application/ld+json; charset=utf-8'], content: '{"a":1}')));
        try {
            AccountRequests::json(Request::create('/', 'POST', server: ['CONTENT_TYPE' => 'text/plain'], content: '{}'));
            self::fail('A text body was read.');
        } catch (UnsupportedMediaTypeHttpException) {
        }
        $this->expectException(UnprocessableEntityHttpException::class);
        AccountRequests::json(Request::create('/', 'POST', server: ['CONTENT_TYPE' => 'application/json'], content: '"text"'));
    }

    private function handler(?AuthenticationSuccessHandlerInterface $inner = null): TwoFactorAuthenticationSuccessHandler
    {
        return new TwoFactorAuthenticationSuccessHandler($inner ?? $this->createStub(AuthenticationSuccessHandlerInterface::class), $this->policy, $this->secondFactor, $this->cookies, $this->sessions);
    }

    private function action(?TwoFactorPolicy $policy = null): SignInAction
    {
        return new SignInAction($this->cookies, $this->requests, $this->secondFactor, $this->passkeys, $this->sessions, $policy ?? $this->policy);
    }

    private static function token(\Silverback\ApiComponentsBundle\Entity\User\AbstractUser $user): PostAuthenticationToken
    {
        return new PostAuthenticationToken($user, 'login', $user->getRoles());
    }
}
