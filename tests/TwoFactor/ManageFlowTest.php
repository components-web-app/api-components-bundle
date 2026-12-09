<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Tests\TwoFactor;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Silverback\ApiComponentsBundle\Sso\SsoProof;
use Silverback\ApiComponentsBundle\TwoFactor\Action\ManageAction;
use Silverback\ApiComponentsBundle\TwoFactor\EventListener\TwoFactorSessionListener;
use Silverback\ApiComponentsBundle\TwoFactor\StepUp;
use Silverback\ApiComponentsBundle\TwoFactor\TwoFactorCookies;
use Silverback\ApiComponentsBundle\TwoFactor\TwoFactorResponses;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\Security\Http\Authenticator\Token\PostAuthenticationToken;

#[CoversClass(ManageAction::class)]
#[CoversClass(StepUp::class)]
#[CoversClass(TwoFactorSessionListener::class)]
final class ManageFlowTest extends TestCase
{
    use TwoFactorHarnessTrait;

    protected function setUp(): void
    {
        $this->setUpTwoFactor();
    }

    public function test_every_action_is_a_401_without_a_session(): void
    {
        $action = $this->action();
        $request = self::jsonRequest([]);

        foreach ([$action->status(), $action->startTotp($request), $action->confirmTotp($request), $action->disable($request), $action->recoveryCodes($request), $action->passkeyCreationOptions($request), $action->registerPasskey($request), $action->deletePasskey($request, 'x')] as $response) {
            self::assertSame(401, $response->getStatusCode());
        }
    }

    public function test_the_status_of_a_user_without_two_factor(): void
    {
        $this->signInWithSession($this->persistUser());

        $response = $this->action()->status();

        self::assertSame(['enabled' => false, 'methods' => [], 'required' => false, 'recoveryCodesRemaining' => 0, 'passkeysAvailable' => true, 'passkeys' => [], 'trustedDeviceDays' => 30], self::body($response));
        self::assertSame('no-store, private', $response->headers->get('Cache-Control'));
    }

    public function test_setting_up_needs_the_password_then_a_first_code_and_returns_the_recovery_codes_once(): void
    {
        $user = $this->persistUser();
        $this->signInWithSession($user, false);
        $action = $this->action();

        self::assertSame('password', self::body($action->startTotp(self::jsonRequest(['password' => 'wrong'])))['violations'][0]['propertyPath']);
        self::assertSame('Start setting up two-factor sign-in first.', self::body($action->confirmTotp(self::jsonRequest(['code' => '123456'])))['violations'][0]['message']);
        $uri = self::body($action->startTotp(self::jsonRequest(['password' => 'password'])))['otpauthUri'];
        self::assertStringStartsWith('otpauth://totp/New%20Website%3Auser?issuer=New%20Website&', $uri);
        parse_str((string) parse_url($uri, \PHP_URL_QUERY), $query);
        $secret = $query['secret'];

        self::assertSame('Enter the code from your authenticator app.', self::body($action->confirmTotp(self::jsonRequest([])))['violations'][0]['message']);
        self::assertSame('That code is not valid. Enter the code your authenticator app shows now.', self::body($action->confirmTotp(self::jsonRequest(['code' => '000000'])))['violations'][0]['message']);
        $confirmed = $action->confirmTotp(self::jsonRequest(['code' => $this->code($secret)]));

        self::assertSame(200, $confirmed->getStatusCode());
        self::assertCount(10, self::body($confirmed)['recoveryCodes']);
        self::assertSame(['user'], $this->expiredSessions);
        self::assertSame(['user+tfa'], $this->issuedTokens);
        self::assertNull(self::cookie($confirmed, TwoFactorCookies::ENROLMENT));
        self::assertSame(409, $action->startTotp(self::jsonRequest(['password' => 'password']))->getStatusCode());
        self::assertSame(409, $action->confirmTotp(self::jsonRequest(['code' => $this->code($secret)]))->getStatusCode());
    }

    public function test_the_enrolment_cookie_stands_for_the_password_and_is_cleared_on_confirming(): void
    {
        $user = $this->persistUser();
        $enrolment = $this->cookies->enrolment($user);
        $action = $this->action();

        $uri = self::body($action->startTotp(self::jsonRequest([], [$enrolment])))['otpauthUri'];
        parse_str((string) parse_url($uri, \PHP_URL_QUERY), $query);
        $confirmed = $action->confirmTotp(self::jsonRequest(['code' => $this->code($query['secret'])], [$enrolment]));

        self::assertSame(200, $confirmed->getStatusCode());
        self::assertSame(1, self::cookie($confirmed, TwoFactorCookies::ENROLMENT)->getExpiresTime());
    }

    public function test_an_enrolment_cookie_from_before_a_stamp_change_is_ignored(): void
    {
        $user = $this->persistUser();
        $enrolment = $this->cookies->enrolment($user);
        $this->store->bumpStamp($user);

        self::assertSame(401, $this->action()->startTotp(self::jsonRequest([], [$enrolment]))->getStatusCode());
    }

    public function test_turning_it_off_needs_the_password_and_a_code_and_is_refused_to_a_required_user(): void
    {
        [$user, $secret] = $this->enrolledUser();
        $this->signInWithSession($user);

        $noCode = $this->action()->disable(self::jsonRequest(['password' => 'password']));
        self::assertSame(['propertyPath' => 'code', 'message' => 'Confirm with a code from your authenticator app or a recovery code.', 'code' => TwoFactorResponses::CODE_REQUIRED, 'hint' => 'totp,recovery', 'payload' => ['methods' => ['totp', 'recovery']]], self::body($noCode)['violations'][0]);
        self::assertSame('password', self::body($this->action()->disable(self::jsonRequest(['code' => $this->code($secret)])))['violations'][0]['propertyPath']);
        self::assertStringStartsWith('That code is not valid.', self::body($this->action()->disable(self::jsonRequest(['password' => 'password', 'code' => '000000'])))['violations'][0]['message']);

        $this->setUpTwoFactor(['ROLE_USER']);
        [$required] = $this->enrolledUser('required');
        $this->signInWithSession($required);
        self::assertSame(TwoFactorResponses::REQUIRED, self::body($this->action()->disable(self::jsonRequest(['password' => 'password'])))['reason']);
    }

    public function test_an_sso_only_user_confirms_with_a_recent_sign_in_at_their_provider_and_still_needs_a_code(): void
    {
        [$user, $secret] = $this->enrolledUser();
        $user->setSsoOnly(true);
        $this->entityManager->flush();
        $this->signInWithSession($user);

        $withPassword = $this->action()->disable(self::jsonRequest(['password' => 'password', 'code' => $this->code($secret)]));
        $request = self::jsonRequest();
        $request->cookies->set(SsoProof::COOKIE, $this->ssoProof->issue($user, 'google')->getValue());
        $this->requestStack->push($request);
        $noCode = $this->action()->disable(self::jsonRequest([]));
        $disabled = $this->action()->disable(self::jsonRequest(['code' => $this->code($secret)]));

        self::assertSame(['propertyPath' => 'password', 'message' => SsoProof::MESSAGE, 'code' => SsoProof::REQUIRED_CODE], self::body($withPassword)['violations'][0]);
        self::assertSame('code', self::body($noCode)['violations'][0]['propertyPath']);
        self::assertSame(204, $disabled->getStatusCode());
    }

    public function test_turning_it_off_expires_every_session_and_issues_one_without_the_proof(): void
    {
        [$user, $secret] = $this->enrolledUser();
        $this->signInWithSession($user);

        $response = $this->action()->disable(self::jsonRequest(['password' => 'password', 'code' => $this->code($secret)]));

        self::assertSame(204, $response->getStatusCode());
        self::assertFalse($this->entityManager->find($user::class, $user->getId())->isTwoFactorEnabled());
        self::assertSame(['user'], $this->expiredSessions);
        self::assertSame(['user'], $this->issuedTokens);
        self::assertSame(204, $this->action()->disable(self::jsonRequest([]))->getStatusCode());
    }

    public function test_new_recovery_codes_replace_the_old_ones(): void
    {
        [$user, $secret, $old] = $this->enrolledUser();
        $this->signInWithSession($user);

        $codes = self::body($this->action()->recoveryCodes(self::jsonRequest(['password' => 'password', 'code' => $this->code($secret)])))['recoveryCodes'];

        self::assertCount(10, $codes);
        self::assertNull($this->secondFactor->verify($user, $old[0], 'b', new Request()));
        self::assertSame('recovery', $this->secondFactor->verify($user, $codes[0], 'b', new Request()));
    }

    public function test_recovery_codes_and_passkeys_need_two_factor_on(): void
    {
        $this->signInWithSession($this->persistUser());

        self::assertSame(409, $this->action()->recoveryCodes(self::jsonRequest([]))->getStatusCode());
        self::assertSame(409, $this->action()->passkeyCreationOptions(self::jsonRequest([]))->getStatusCode());
        self::assertSame(409, $this->action()->registerPasskey(self::jsonRequest([]))->getStatusCode());
    }

    public function test_passkey_routes_are_a_404_when_passkeys_are_not_set_up(): void
    {
        $this->setUpTwoFactor(rpId: null);
        [$user] = $this->enrolledUser();
        $this->signInWithSession($user);

        self::assertSame(404, $this->action()->passkeyCreationOptions(self::jsonRequest([]))->getStatusCode());
        self::assertSame(404, $this->action()->registerPasskey(self::jsonRequest([]))->getStatusCode());
        self::assertSame(404, $this->action()->deletePasskey(self::jsonRequest([]), '0198c1f0-0000-7000-8000-000000000000')->getStatusCode());
    }

    public function test_a_passkey_is_named_and_registered_from_options_bound_to_the_session(): void
    {
        [$user, $secret] = $this->enrolledUser();
        $this->signInWithSession($user);
        $authenticator = new SoftwareAuthenticator();
        $options = self::body($this->action()->passkeyCreationOptions(self::jsonRequest(['password' => 'password', 'code' => $this->code($secret)])));
        $credential = $authenticator->register($options, self::FRONT_END);

        self::assertSame('Name the passkey in 1 to 64 characters.', self::body($this->action()->registerPasskey(self::jsonRequest(['name' => ' ', 'credential' => $credential])))['violations'][0]['message']);
        self::assertSame('name', self::body($this->action()->registerPasskey(self::jsonRequest(['name' => str_repeat('a', 65), 'credential' => $credential])))['violations'][0]['propertyPath']);
        $this->signInWithSession($user, sessionId: 'session-2');
        self::assertSame('credential', self::body($this->action()->registerPasskey(self::jsonRequest(['credential' => $credential])))['violations'][0]['propertyPath']);
        $this->signInWithSession($user);
        $stamp = $this->entityManager->find($user::class, $user->getId())->getTwoFactorStamp();
        $created = $this->action()->registerPasskey(self::jsonRequest(['credential' => $credential]));

        self::assertSame(201, $created->getStatusCode());
        self::assertSame('Passkey', self::body($created)['name']);
        self::assertNull(self::body($created)['lastUsedAt']);
        self::assertSame($stamp + 1, $this->entityManager->find($user::class, $user->getId())->getTwoFactorStamp());
        self::assertSame(['totp', 'passkey', 'recovery'], self::body($this->action()->status())['methods']);
    }

    public function test_removing_an_unknown_or_another_users_passkey_is_a_404(): void
    {
        [$user] = $this->enrolledUser();
        $this->signInWithSession($user);

        self::assertSame(404, $this->action()->deletePasskey(self::jsonRequest([]), 'not-an-id')->getStatusCode());
    }

    public function test_a_step_up_is_skipped_without_two_factor_and_remembered_once_accepted(): void
    {
        [$user, $secret] = $this->enrolledUser();
        $plain = $this->persistUser('plain');
        $this->signInWithSession($user);
        $stepUp = new StepUp($this->secondFactor, $this->requests, new RequestStack());
        $code = $this->code($secret);

        self::assertNull($stepUp->refusal($plain, null));
        self::assertSame(['methods' => ['totp', 'recovery'], 'wasSent' => false], $stepUp->refusal($user, ''));
        self::assertSame(['methods' => ['totp', 'recovery'], 'wasSent' => true], $stepUp->refusal($user, '000000'));
        self::assertNull($stepUp->refusal($user, $code));
        self::assertNull($stepUp->refusal($user, $code));
        self::assertSame('twoFactorCode', self::body($stepUp->refuse($user, null))['violations'][0]['propertyPath']);
        self::assertSame($user->getId()->toString(), $stepUp->actingUser()?->getId()->toString());
        $stepUp->reset();
        self::assertSame(['methods' => ['totp', 'recovery'], 'wasSent' => true], $stepUp->refusal($user, $code));
    }

    public function test_a_required_user_without_the_proof_is_sent_to_enrolment_or_to_sign_in_again(): void
    {
        $this->setUpTwoFactor(['ROLE_USER']);
        $user = $this->persistUser();
        $this->signInWithSession($user, false);
        $listener = new TwoFactorSessionListener($this->tokenStorage, $this->policy, $this->requests);

        $elsewhere = $this->event('api_me');
        $listener->onKernelRequest($elsewhere);
        self::assertSame(TwoFactorResponses::ENROLMENT_REQUIRED, self::body($elsewhere->getResponse())['reason']);
        foreach (TwoFactorSessionListener::ENROLMENT_ROUTES as $route) {
            $enrolment = $this->event($route);
            $listener->onKernelRequest($enrolment);
            self::assertNull($enrolment->getResponse());
        }

        $this->store->startEnrolment($user);
        $this->store->enable($user);
        $enrolled = $this->event('api_components_two_factor_status');
        $listener->onKernelRequest($enrolled);
        self::assertSame(401, $enrolled->getResponse()->getStatusCode());
    }

    public function test_the_session_listener_leaves_everyone_else_alone(): void
    {
        $this->setUpTwoFactor(['ROLE_CMS_ADMIN']);
        $listener = new TwoFactorSessionListener($this->tokenStorage, $this->policy, $this->requests);
        $admin = $this->persistUser('admin')->setRoles(['ROLE_CMS_ADMIN']);

        $this->signInWithSession($this->persistUser(), false);
        $listener->onKernelRequest($plainUser = $this->event('api_me'));
        $this->signInWithSession($admin, true);
        $listener->onKernelRequest($proven = $this->event('api_me'));
        $this->tokenStorage->setToken(new PostAuthenticationToken($admin, 'main', $admin->getRoles()));
        $listener->onKernelRequest($noSession = $this->event('api_me'));
        $this->signInWithSession($admin, false);
        $listener->onKernelRequest($subRequest = new RequestEvent($this->createStub(HttpKernelInterface::class), new Request(), HttpKernelInterface::SUB_REQUEST));
        $this->tokenStorage->setToken(null);
        $listener->onKernelRequest($anonymous = $this->event('api_me'));

        foreach ([$plainUser, $proven, $noSession, $subRequest, $anonymous] as $event) {
            self::assertNull($event->getResponse());
        }
    }

    private function event(string $route): RequestEvent
    {
        $request = new Request();
        $request->attributes->set('_route', $route);

        return new RequestEvent($this->createStub(HttpKernelInterface::class), $request, HttpKernelInterface::MAIN_REQUEST);
    }

    private function action(): ManageAction
    {
        return new ManageAction($this->requests, $this->cookies, $this->store, $this->secondFactor, $this->passkeys, $this->sessions, $this->policy, 'New Website');
    }
}
