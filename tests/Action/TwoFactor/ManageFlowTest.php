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
use Psr\Log\LoggerInterface;
use Silverback\ApiComponentsBundle\Action\TwoFactor\ConfirmTotpAction;
use Silverback\ApiComponentsBundle\Action\TwoFactor\DeletePasskeyAction;
use Silverback\ApiComponentsBundle\Action\TwoFactor\DisableAction;
use Silverback\ApiComponentsBundle\Action\TwoFactor\PasskeyCreationOptionsAction;
use Silverback\ApiComponentsBundle\Action\TwoFactor\RecoveryCodesAction;
use Silverback\ApiComponentsBundle\Action\TwoFactor\RegisterPasskeyAction;
use Silverback\ApiComponentsBundle\Action\TwoFactor\SkipSetupAction;
use Silverback\ApiComponentsBundle\Action\TwoFactor\StartTotpAction;
use Silverback\ApiComponentsBundle\Action\TwoFactor\StatusAction;
use Silverback\ApiComponentsBundle\Entity\User\AbstractUser;
use Silverback\ApiComponentsBundle\EventListener\TwoFactor\TwoFactorSessionListener;
use Silverback\ApiComponentsBundle\Helper\Sso\SsoProof;
use Silverback\ApiComponentsBundle\Helper\TwoFactor\StepUp;
use Silverback\ApiComponentsBundle\Helper\TwoFactor\TwoFactorCookies;
use Silverback\ApiComponentsBundle\Helper\TwoFactor\TwoFactorEnrolment;
use Silverback\ApiComponentsBundle\Helper\TwoFactor\TwoFactorManageResponses;
use Silverback\ApiComponentsBundle\Helper\TwoFactor\TwoFactorSessionResponder;
use Silverback\ApiComponentsBundle\Security\Http\ProblemResponses;
use Silverback\ApiComponentsBundle\Tests\Helper\TwoFactor\SoftwareAuthenticator;
use Silverback\ApiComponentsBundle\Tests\Helper\TwoFactor\TwoFactorHarnessTrait;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\Security\Http\Authenticator\Token\PostAuthenticationToken;

#[CoversClass(ConfirmTotpAction::class)]
#[CoversClass(DeletePasskeyAction::class)]
#[CoversClass(DisableAction::class)]
#[CoversClass(PasskeyCreationOptionsAction::class)]
#[CoversClass(RecoveryCodesAction::class)]
#[CoversClass(RegisterPasskeyAction::class)]
#[CoversClass(SkipSetupAction::class)]
#[CoversClass(StartTotpAction::class)]
#[CoversClass(StatusAction::class)]
#[CoversClass(TwoFactorEnrolment::class)]
#[CoversClass(TwoFactorSessionResponder::class)]
#[CoversClass(TwoFactorManageResponses::class)]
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

        foreach ([$action->status($request), $action->startTotp($request), $action->confirmTotp($request), $action->disable($request), $action->recoveryCodes($request), $action->passkeyCreationOptions($request), $action->registerPasskey($request), $action->deletePasskey($request, 'x')] as $response) {
            self::assertSame(401, $response->getStatusCode());
        }
    }

    public function test_the_status_of_a_user_without_two_factor(): void
    {
        $this->signInWithSession($this->persistUser());

        $response = $this->action()->status(self::jsonRequest());

        self::assertSame(['enabled' => false, 'methods' => [], 'enrolMethods' => ['totp', 'passkey'], 'required' => false, 'recoveryCodesRemaining' => 0, 'passkeysAvailable' => true, 'passkeys' => [], 'trustedDeviceDays' => 30, 'setupSkipDays' => 0, 'setupSkip' => null, 'canSkipSetup' => false, 'setupSkipDeadlineEnforced' => false], self::body($response));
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
        self::assertSame(['propertyPath' => 'code', 'message' => 'Confirm with a code from your authenticator app or a recovery code.', 'code' => ProblemResponses::CODE_REQUIRED, 'hint' => 'totp,recovery', 'payload' => ['methods' => ['totp', 'recovery']]], self::body($noCode)['violations'][0]);
        self::assertSame('password', self::body($this->action()->disable(self::jsonRequest(['code' => $this->code($secret)])))['violations'][0]['propertyPath']);
        self::assertStringStartsWith('That code is not valid.', self::body($this->action()->disable(self::jsonRequest(['password' => 'password', 'code' => '000000'])))['violations'][0]['message']);

        $this->setUpTwoFactor(['ROLE_USER']);
        [$required] = $this->enrolledUser('required');
        $this->signInWithSession($required);
        self::assertSame(ProblemResponses::REQUIRED, self::body($this->action()->disable(self::jsonRequest(['password' => 'password'])))['reason']);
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

        self::assertSame([403, SsoProof::REAUTHENTICATION_REQUIRED], [$withPassword->getStatusCode(), self::body($withPassword)['reason']]);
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

    public function test_recovery_codes_need_two_factor_on(): void
    {
        $this->signInWithSession($this->persistUser());

        self::assertSame(409, $this->action()->recoveryCodes(self::jsonRequest([]))->getStatusCode());
    }

    public function test_a_first_passkey_needs_the_password_and_turns_two_factor_on_with_recovery_codes(): void
    {
        $user = $this->persistUser();
        $this->signInWithSession($user, false);
        $action = $this->action();

        self::assertSame('password', self::body($action->passkeyCreationOptions(self::jsonRequest([])))['violations'][0]['propertyPath']);
        self::assertSame('password', self::body($action->passkeyCreationOptions(self::jsonRequest(['password' => 'wrong'])))['violations'][0]['propertyPath']);
        $options = self::body($action->passkeyCreationOptions(self::jsonRequest(['password' => 'password'])));
        $registered = $action->registerPasskey(self::jsonRequest(['credential' => (new SoftwareAuthenticator())->register($options, self::FRONT_END)]));

        self::assertSame(200, $registered->getStatusCode());
        self::assertSame(['recoveryCodes'], array_keys(self::body($registered)));
        self::assertCount(10, self::body($registered)['recoveryCodes']);
        self::assertSame('no-store, private', $registered->headers->get('Cache-Control'));
        self::assertSame(['user'], $this->expiredSessions);
        self::assertSame(['user+tfa'], $this->issuedTokens);
        self::assertNull(self::cookie($registered, TwoFactorCookies::ENROLMENT));
        $status = self::body($action->status(self::jsonRequest()));
        self::assertTrue($status['enabled']);
        self::assertSame(['passkey', 'recovery'], $status['methods']);
        self::assertSame(['totp', 'passkey'], $status['enrolMethods']);
        self::assertSame(10, $status['recoveryCodesRemaining']);
    }

    public function test_the_enrolment_cookie_stands_for_the_password_for_a_first_passkey_and_binds_its_options(): void
    {
        $user = $this->persistUser();
        $enrolment = $this->cookies->enrolment($user);
        $action = $this->action();

        $status = self::body($action->status(self::jsonRequest(null, [$enrolment])));
        self::assertSame(['totp', 'passkey'], $status['enrolMethods']);
        $options = self::body($action->passkeyCreationOptions(self::jsonRequest([], [$enrolment])));
        $credential = (new SoftwareAuthenticator())->register($options, self::FRONT_END);
        $this->signInWithSession($user, false);
        self::assertSame('credential', self::body($action->registerPasskey(self::jsonRequest(['credential' => $credential])))['violations'][0]['propertyPath']);
        $registered = $action->registerPasskey(self::jsonRequest(['credential' => $credential], [$enrolment]));

        self::assertSame(200, $registered->getStatusCode());
        self::assertCount(10, self::body($registered)['recoveryCodes']);
        self::assertSame(['user+tfa'], $this->issuedTokens);
        self::assertSame(1, self::cookie($registered, TwoFactorCookies::ENROLMENT)->getExpiresTime());
    }

    public function test_the_enrolment_cookie_is_used_before_a_session_of_another_user(): void
    {
        [$signedIn] = $this->enrolledUser('signed_in');
        $this->signInWithSession($signedIn);
        $enrolling = $this->persistUser('enrolling');
        $enrolment = $this->cookies->enrolment($enrolling);
        $action = $this->action();

        self::assertFalse(self::body($action->status(self::jsonRequest(null, [$enrolment])))['enabled']);
        self::assertStringContainsString('enrolling', self::body($action->startTotp(self::jsonRequest([], [$enrolment])))['otpauthUri']);
        $options = self::body($action->passkeyCreationOptions(self::jsonRequest([], [$enrolment])));
        self::assertSame('enrolling', $options['user']['name']);
        $registered = $action->registerPasskey(self::jsonRequest(['credential' => (new SoftwareAuthenticator())->register($options, self::FRONT_END)], [$enrolment]));

        self::assertSame(200, $registered->getStatusCode());
        self::assertSame(['enrolling+tfa'], $this->issuedTokens);
    }

    public function test_registration_options_are_bound_to_one_enrolment_cookie(): void
    {
        $user = $this->persistUser();
        $first = $this->cookies->enrolment($user);
        $second = $this->cookies->enrolment($user);
        $options = self::body($this->action()->passkeyCreationOptions(self::jsonRequest([], [$first])));

        $registered = $this->action()->registerPasskey(self::jsonRequest(['credential' => (new SoftwareAuthenticator())->register($options, self::FRONT_END)], [$second]));

        self::assertSame('credential', self::body($registered)['violations'][0]['propertyPath']);
    }

    public function test_turning_on_and_adding_an_authenticator_app_are_logged_and_a_name_is_trimmed(): void
    {
        $logger = new class extends AbstractLogger {
            /** @var list<array{string, array<array-key, mixed>}> */
            public array $records = [];

            public function log($level, \Stringable|string $message, array $context = []): void
            {
                $this->records[] = [(string) $message, $context];
            }
        };
        $user = $this->persistUser();
        $this->signInWithSession($user, false);
        $options = self::body($this->action($logger)->passkeyCreationOptions(self::jsonRequest(['password' => 'password'])));
        $codes = self::body($this->action($logger)->registerPasskey(self::jsonRequest(['name' => ' Laptop ', 'credential' => (new SoftwareAuthenticator())->register($options, self::FRONT_END)])))['recoveryCodes'];
        $this->signInWithSession($user);
        $uri = self::body($this->action($logger)->startTotp(self::jsonRequest(['password' => 'password', 'code' => $codes[0]])))['otpauthUri'];
        parse_str((string) parse_url($uri, \PHP_URL_QUERY), $query);
        $this->action($logger)->confirmTotp(self::jsonRequest(['code' => $this->code($query['secret'])]));

        self::assertSame([
            ['A passkey was added by {username}.', ['username' => 'user']],
            ['Two-factor sign-in was turned on by {username}.', ['username' => 'user']],
            ['An authenticator app was added by {username}.', ['username' => 'user']],
        ], $logger->records);
        self::assertSame(['Laptop'], array_column(self::body($this->action()->status(self::jsonRequest()))['passkeys'], 'name'));
    }

    public function test_registration_options_end_with_a_two_factor_stamp_change(): void
    {
        $user = $this->persistUser();
        $this->signInWithSession($user, false);
        $options = self::body($this->action()->passkeyCreationOptions(self::jsonRequest(['password' => 'password'])));
        $this->store->bumpStamp($user);

        $registered = $this->action()->registerPasskey(self::jsonRequest(['credential' => (new SoftwareAuthenticator())->register($options, self::FRONT_END)]));

        self::assertSame('credential', self::body($registered)['violations'][0]['propertyPath']);
        self::assertFalse($this->entityManager->find($user::class, $user->getId())->isTwoFactorEnabled());
    }

    public function test_an_authenticator_app_is_added_beside_a_passkey_without_new_recovery_codes(): void
    {
        [$user, $codes] = $this->passkeyFirstUser();
        $action = $this->action();

        self::assertSame('code', self::body($action->startTotp(self::jsonRequest(['password' => 'password'])))['violations'][0]['propertyPath']);
        self::assertSame('password', self::body($action->startTotp(self::jsonRequest(['code' => $codes[0]])))['violations'][0]['propertyPath']);
        $uri = self::body($action->startTotp(self::jsonRequest(['password' => 'password', 'code' => $codes[1]])))['otpauthUri'];
        parse_str((string) parse_url($uri, \PHP_URL_QUERY), $query);
        $secret = $query['secret'];
        self::assertSame(['passkey', 'recovery'], self::body($action->status(self::jsonRequest()))['methods']);
        self::assertNull($this->secondFactor->verify($user, $this->code($secret), 'b', new Request()));
        $stamp = $this->entityManager->find($user::class, $user->getId())->getTwoFactorStamp();

        $confirmed = $action->confirmTotp(self::jsonRequest(['code' => $this->code($secret, 1)]));

        self::assertSame(204, $confirmed->getStatusCode());
        self::assertSame('no-store, private', $confirmed->headers->get('Cache-Control'));
        self::assertSame(['user'], $this->expiredSessions);
        self::assertSame(['user+tfa'], $this->issuedTokens);
        self::assertSame($stamp + 1, $this->entityManager->find($user::class, $user->getId())->getTwoFactorStamp());
        $status = self::body($action->status(self::jsonRequest()));
        self::assertSame(['totp', 'passkey', 'recovery'], $status['methods']);
        self::assertSame(['passkey'], $status['enrolMethods']);
        self::assertSame(9, $status['recoveryCodesRemaining']);
        self::assertSame(409, $action->startTotp(self::jsonRequest(['password' => 'password', 'code' => $codes[2]]))->getStatusCode());
        self::assertSame(409, $action->confirmTotp(self::jsonRequest(['code' => $this->code($secret, 2)]))->getStatusCode());
    }

    public function test_the_only_passkey_is_kept_until_another_factor_is_added(): void
    {
        [$user, $codes] = $this->passkeyFirstUser();
        $action = $this->action();
        $first = self::body($action->status(self::jsonRequest()))['passkeys'][0]['id'];

        $refused = $action->deletePasskey(self::jsonRequest(['password' => 'password', 'code' => $codes[0]]), $first);

        self::assertSame(409, $refused->getStatusCode());
        self::assertSame(ProblemResponses::LAST_FACTOR, self::body($refused)['reason']);
        self::assertSame('no-store, private', $refused->headers->get('Cache-Control'));
        self::assertSame(10, $this->store->recoveryCodeCount($user));
        $options = self::body($action->passkeyCreationOptions(self::jsonRequest(['password' => 'password', 'code' => $codes[1]])));
        self::assertSame(201, $action->registerPasskey(self::jsonRequest(['name' => 'Phone', 'credential' => (new SoftwareAuthenticator())->register($options, self::FRONT_END)]))->getStatusCode());
        self::assertSame(204, $action->deletePasskey(self::jsonRequest(['password' => 'password', 'code' => $codes[2]]), $first)->getStatusCode());
        self::assertSame(['Phone'], array_column(self::body($action->status(self::jsonRequest()))['passkeys'], 'name'));
    }

    public function test_the_methods_to_enrol_follow_what_is_set_up_and_what_the_site_offers(): void
    {
        $off = $this->persistUser('off');
        $this->store->startEnrolment($off);
        $this->store->claimTotpStep($off, 1);
        [$enrolled] = $this->enrolledUser();

        self::assertSame(['totp', 'passkey'], $this->secondFactor->enrolMethods($off));
        self::assertSame(['passkey'], $this->secondFactor->enrolMethods($enrolled));
        $this->setUpTwoFactor(rpId: null);
        self::assertSame(['totp'], $this->secondFactor->enrolMethods($this->persistUser()));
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
        self::assertSame(['totp', 'passkey', 'recovery'], self::body($this->action()->status(self::jsonRequest()))['methods']);
    }

    public function test_removing_an_unknown_or_another_users_passkey_is_a_404(): void
    {
        [$user] = $this->enrolledUser();
        $this->signInWithSession($user);

        self::assertSame(404, $this->action()->deletePasskey(self::jsonRequest([]), 'not-an-id')->getStatusCode());
    }

    public function test_a_step_up_is_skipped_without_two_factor_and_spends_the_code_it_accepts(): void
    {
        [$user, $secret] = $this->enrolledUser();
        $plain = $this->persistUser('plain');
        $this->signInWithSession($user);
        $stepUp = new StepUp($this->secondFactor, $this->requests, new RequestStack());
        $code = $this->code($secret);

        self::assertNull($stepUp->refusal($plain, null));
        self::assertSame(['methods' => ['totp', 'recovery'], 'wasSent' => false], $stepUp->refusal($user, ''));
        self::assertSame(['methods' => ['totp', 'recovery'], 'wasSent' => true], $stepUp->refusal($user, '000000'));
        self::assertNull($stepUp->missingFactor($plain, null));
        self::assertSame(['totp', 'recovery'], $stepUp->missingFactor($user, ''));
        self::assertNull($stepUp->missingFactor($user, '000000'));
        self::assertNull($stepUp->refusal($user, $code));
        self::assertSame(['methods' => ['totp', 'recovery'], 'wasSent' => true], $stepUp->refusal($user, $code));
        self::assertSame('twoFactorCode', self::body($stepUp->refuse($user, null))['violations'][0]['propertyPath']);
        self::assertSame($user->getId()->toString(), $stepUp->actingUser()?->getId()->toString());
    }

    public function test_a_required_user_without_the_proof_is_sent_to_enrolment_or_to_sign_in_again(): void
    {
        $this->setUpTwoFactor(['ROLE_USER']);
        $user = $this->persistUser();
        $this->signInWithSession($user, false);
        $listener = new TwoFactorSessionListener($this->tokenStorage, $this->policy, $this->requests);

        $elsewhere = $this->event('api_me');
        $listener->onKernelRequest($elsewhere);
        self::assertSame(ProblemResponses::ENROLMENT_REQUIRED, self::body($elsewhere->getResponse())['reason']);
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

    /**
     * @return array{AbstractUser, list<string>}
     */
    private function passkeyFirstUser(): array
    {
        $user = $this->persistUser();
        $this->signInWithSession($user, false);
        $options = self::body($this->action()->passkeyCreationOptions(self::jsonRequest(['password' => 'password'])));
        $codes = self::body($this->action()->registerPasskey(self::jsonRequest(['name' => 'Laptop', 'credential' => (new SoftwareAuthenticator())->register($options, self::FRONT_END)])))['recoveryCodes'];
        $this->signInWithSession($user);

        return [$user, $codes];
    }

    private function action(?LoggerInterface $logger = null): TwoFactorManageActions
    {
        return new TwoFactorManageActions($this->requests, $this->cookies, $this->store, $this->secondFactor, $this->passkeys, $this->sessions, $this->policy, 'New Website', $logger);
    }
}
