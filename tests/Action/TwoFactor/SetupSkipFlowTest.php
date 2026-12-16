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

use ApiPlatform\Metadata\IriConverterInterface;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\Tools\SchemaTool;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Silverback\ApiComponentsBundle\Action\TwoFactor\ConfirmTotpAction;
use Silverback\ApiComponentsBundle\Action\TwoFactor\DeletePasskeyAction;
use Silverback\ApiComponentsBundle\Action\TwoFactor\DisableAction;
use Silverback\ApiComponentsBundle\Action\TwoFactor\PasskeyCreationOptionsAction;
use Silverback\ApiComponentsBundle\Action\TwoFactor\RecoveryCodesAction;
use Silverback\ApiComponentsBundle\Action\TwoFactor\RegisterPasskeyAction;
use Silverback\ApiComponentsBundle\Action\TwoFactor\SkipSetupAction;
use Silverback\ApiComponentsBundle\Action\TwoFactor\StartTotpAction;
use Silverback\ApiComponentsBundle\Action\TwoFactor\StatusAction;
use Silverback\ApiComponentsBundle\Entity\Core\SiteConfigParameter;
use Silverback\ApiComponentsBundle\EventListener\TwoFactor\TwoFactorSessionListener;
use Silverback\ApiComponentsBundle\Helper\AuditLog\AuditLog;
use Silverback\ApiComponentsBundle\Helper\TwoFactor\TwoFactorCookies;
use Silverback\ApiComponentsBundle\Helper\TwoFactor\TwoFactorEnrolment;
use Silverback\ApiComponentsBundle\Helper\TwoFactor\TwoFactorManageResponses;
use Silverback\ApiComponentsBundle\Helper\TwoFactor\TwoFactorPolicy;
use Silverback\ApiComponentsBundle\Helper\TwoFactor\TwoFactorSessionResponder;
use Silverback\ApiComponentsBundle\Helper\TwoFactor\TwoFactorSetupSkip;
use Silverback\ApiComponentsBundle\Security\AdminRoles;
use Silverback\ApiComponentsBundle\Security\EventListener\SignInAuditListener;
use Silverback\ApiComponentsBundle\Security\Http\ProblemResponses;
use Silverback\ApiComponentsBundle\Security\TwoFactorAuthenticationSuccessHandler;
use Silverback\ApiComponentsBundle\Tests\Functional\TestBundle\Entity\User;
use Silverback\ApiComponentsBundle\Tests\Helper\Session\SessionTestDatabase;
use Silverback\ApiComponentsBundle\Tests\Helper\TwoFactor\TwoFactorHarnessTrait;
use Silverback\ApiComponentsBundle\Tests\Security\AttemptCounterDatabase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Exception\UnsupportedMediaTypeHttpException;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\Security\Core\Role\RoleHierarchy;
use Symfony\Component\Security\Http\Authentication\AuthenticationSuccessHandlerInterface;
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
#[CoversClass(TwoFactorSessionListener::class)]
#[CoversClass(TwoFactorAuthenticationSuccessHandler::class)]
final class SetupSkipFlowTest extends TestCase
{
    use TwoFactorHarnessTrait;

    private EntityManager $auditEntityManager;
    private AuditLog $auditLog;
    private TwoFactorSetupSkip $setupSkip;
    private AbstractLogger $logger;

    protected function setUp(): void
    {
        $this->setUpTwoFactor([AdminRoles::CMS_ADMIN]);
        (new SchemaTool($this->entityManager))->createSchema([$this->entityManager->getClassMetadata(SiteConfigParameter::class)]);
        $this->setupSkip = new TwoFactorSetupSkip(AttemptCounterDatabase::registry($this->entityManager), $this->clock, 7);
        $this->policy = new TwoFactorPolicy(new RoleHierarchy(AdminRoles::HIERARCHY), [AdminRoles::CMS_ADMIN], true, 30, false, true, $this->setupSkip);
        $this->auditEntityManager = SessionTestDatabase::entityManager();
        $iriConverter = $this->createStub(IriConverterInterface::class);
        $iriConverter->method('getIriFromResource')->willReturnCallback(SessionTestDatabase::userIri(...));
        $this->logger = new class extends AbstractLogger {
            /** @var list<array{string, array<array-key, mixed>}> */
            public array $records = [];

            public function log($level, \Stringable|string $message, array $context = []): void
            {
                $this->records[] = [(string) $message, $context];
            }
        };
        $this->auditLog = SessionTestDatabase::auditLog($this->auditEntityManager, $this->tokenStorage, new RequestStack(), $this->clock, $iriConverter);
    }

    public function test_skipping_sets_the_time_records_it_and_issues_a_session_without_the_proof(): void
    {
        $user = $this->admin();
        $enrolment = $this->cookies->enrolment($user);

        $response = $this->action()->skip(self::jsonRequest(null, [$enrolment]));

        self::assertSame(204, $response->getStatusCode());
        self::assertSame('no-store, private', $response->headers->get('Cache-Control'));
        self::assertSame(['admin'], $this->issuedTokens);
        self::assertNotNull(self::cookie($response, 'api_components'));
        $cleared = self::cookie($response, TwoFactorCookies::ENROLMENT);
        self::assertNotNull($cleared);
        self::assertLessThan($this->clock->now()->getTimestamp(), $cleared->getExpiresTime());
        self::assertEquals($this->clock->now()->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s'), $this->reload($user)->getTwoFactorSetupSkippedAt()?->format('Y-m-d H:i:s'));
        self::assertSame([['event' => AuditLog::TWO_FACTOR_SETUP_SKIPPED, 'outcome' => AuditLog::SUCCESS, 'reason' => null, 'target_iri' => '/users/' . $user->getId()]], SessionTestDatabase::auditRows($this->auditEntityManager));
        self::assertSame([['Setting up two-factor sign-in was skipped by {username}.', ['username' => 'admin']]], $this->logger->records);
    }

    public function test_a_provider_named_in_the_enrolment_cookie_is_kept_for_the_sign_in(): void
    {
        $user = $this->admin();
        $request = self::jsonRequest(null, [$this->cookies->enrolment($user, 'google')]);

        $this->action()->skip($request);

        self::assertSame('google', $request->attributes->get(SignInAuditListener::SSO_PROVIDER_ATTRIBUTE));
    }

    public function test_a_body_that_is_not_json_is_refused_before_anything_is_written(): void
    {
        $user = $this->admin();
        $enrolment = $this->cookies->enrolment($user);
        $request = Request::create('https://example.com/_api/2fa/skip', 'POST', [], [$enrolment->getName() => $enrolment->getValue()], [], ['CONTENT_TYPE' => 'text/plain'], 'skip');

        try {
            $this->action()->skip($request);
            self::fail();
        } catch (UnsupportedMediaTypeHttpException) {
        }
        self::assertNull($this->reload($user)->getTwoFactorSetupSkippedAt());
    }

    public function test_skipping_needs_an_enrolment_cookie(): void
    {
        $user = $this->admin();
        $this->signInWithSession($user, false);

        self::assertSame(401, $this->action()->skip(self::jsonRequest())->getStatusCode());
        self::assertNull($this->reload($user)->getTwoFactorSetupSkippedAt());
    }

    public function test_skipping_is_refused_when_not_required_when_enrolled_or_when_no_skip_is_allowed(): void
    {
        $plain = $this->persistUser('plain');
        [$enrolled] = $this->enrolledUser('enrolled', ['ROLE_ADMIN']);
        $admin = $this->admin();
        $refusals = [];
        foreach ([$plain, $enrolled] as $user) {
            $refusals[] = $this->action()->skip(self::jsonRequest(null, [$this->cookies->enrolment($user)]));
        }
        $this->entityManager->persist((new SiteConfigParameter())->setKey(TwoFactorSetupSkip::SITE_CONFIG_KEY)->setValue('0'));
        $this->entityManager->flush();
        $this->setupSkip->reset();
        $refusals[] = $this->action()->skip(self::jsonRequest(null, [$this->cookies->enrolment($admin)]));

        foreach ([$plain, $enrolled, $admin] as $index => $user) {
            $response = $refusals[$index];
            self::assertSame(403, $response->getStatusCode());
            self::assertSame(['title' => 'An error occurred', 'status' => 403, 'detail' => 'Two-factor sign-in must be set up now.', 'reason' => ProblemResponses::SETUP_SKIP_NOT_ALLOWED], self::body($response));
            self::assertNull($this->reload($user)->getTwoFactorSetupSkippedAt());
        }
        self::assertSame([], $this->issuedTokens);
        self::assertSame([], SessionTestDatabase::auditRows($this->auditEntityManager));
    }

    public function test_the_status_says_whether_a_skip_is_allowed_and_until_when_one_is_in_force(): void
    {
        $user = $this->admin();
        $enrolment = $this->cookies->enrolment($user);
        $status = fn (): array => array_intersect_key(self::body($this->action()->status(self::jsonRequest(null, [$enrolment]))), array_flip(['required', 'setupSkipDays', 'setupSkip', 'canSkipSetup', 'setupSkipDeadlineEnforced']));

        self::assertSame(['required' => true, 'setupSkipDays' => 7, 'setupSkip' => null, 'canSkipSetup' => true, 'setupSkipDeadlineEnforced' => false], $status());
        $this->action()->skip(self::jsonRequest(null, [$enrolment]));
        $until = $this->clock->now()->setTimezone(new \DateTimeZone('UTC'))->modify('+7 days')->format(\DATE_ATOM);
        $this->signInWithSession($user, false);

        self::assertSame(['required' => true, 'setupSkipDays' => 7, 'setupSkip' => ['until' => $until], 'canSkipSetup' => true, 'setupSkipDeadlineEnforced' => false], array_intersect_key(self::body($this->action()->status(self::jsonRequest())), array_flip(['required', 'setupSkipDays', 'setupSkip', 'canSkipSetup', 'setupSkipDeadlineEnforced'])));
    }

    public function test_a_skipping_user_signs_in_with_the_password_alone_until_the_skip_ends(): void
    {
        $user = $this->admin();
        $this->store->skipSetup($user);
        $inner = $this->createStub(AuthenticationSuccessHandlerInterface::class);
        $inner->method('onAuthenticationSuccess')->willReturn(new Response('', 204));
        $handler = new TwoFactorAuthenticationSuccessHandler($inner, $this->policy, $this->secondFactor, $this->cookies, $this->sessions);
        $token = new PostAuthenticationToken($user, 'login', $user->getRoles());

        self::assertSame(204, $handler->onAuthenticationSuccess(self::jsonRequest(), $token)->getStatusCode());
        $this->clock->sleep(7 * 86400);
        $this->setupSkip->reset();
        self::assertSame(ProblemResponses::ENROLMENT_REQUIRED, self::body($handler->onAuthenticationSuccess(self::jsonRequest(), $token))['reason']);
    }

    public function test_a_session_without_the_proof_is_left_alone_while_its_user_skips_and_sent_to_enrolment_after(): void
    {
        $user = $this->admin();
        $this->store->skipSetup($user);
        $this->signInWithSession($user, false);
        $listener = new TwoFactorSessionListener($this->tokenStorage, $this->policy, $this->requests);

        $listener->onKernelRequest($during = $this->event('api_me'));
        $this->clock->sleep(7 * 86400);
        $listener->onKernelRequest($after = $this->event('api_me'));
        $listener->onKernelRequest($skipRoute = $this->event('api_components_two_factor_skip'));

        self::assertNull($during->getResponse());
        self::assertSame(ProblemResponses::ENROLMENT_REQUIRED, self::body($after->getResponse())['reason']);
        self::assertNull($skipRoute->getResponse());
    }

    public function test_a_session_listener_follows_the_stored_roles(): void
    {
        $user = $this->admin();
        $this->signInWithSession($user, false);
        $user->setRoles(['ROLE_USER']);
        $this->entityManager->flush();
        $this->entityManager->clear();

        (new TwoFactorSessionListener($this->tokenStorage, $this->policy, $this->requests))->onKernelRequest($event = $this->event('api_me'));

        self::assertNull($event->getResponse());
    }

    public function test_turning_two_factor_on_or_resetting_it_ends_a_skip(): void
    {
        $user = $this->admin();
        $this->store->skipSetup($user);
        $this->store->enable($user);
        self::assertNull($this->reload($user)->getTwoFactorSetupSkippedAt());

        $other = $this->admin('other');
        $this->store->skipSetup($other);
        $this->store->disable($other);
        self::assertNull($this->reload($other)->getTwoFactorSetupSkippedAt());
    }

    private function admin(string $username = 'admin'): User
    {
        $user = $this->persistUser($username)->setRoles(['ROLE_ADMIN']);
        $this->entityManager->flush();

        return $user;
    }

    private function reload(User $user): User
    {
        $this->entityManager->clear();

        return $this->entityManager->find(User::class, $user->getId());
    }

    private function event(string $route): RequestEvent
    {
        $request = new Request();
        $request->attributes->set('_route', $route);

        return new RequestEvent($this->createStub(HttpKernelInterface::class), $request, HttpKernelInterface::MAIN_REQUEST);
    }

    private function action(): TwoFactorManageActions
    {
        return new TwoFactorManageActions($this->requests, $this->cookies, $this->store, $this->secondFactor, $this->passkeys, $this->sessions, $this->policy, 'New Website', $this->logger, $this->auditLog);
    }
}
