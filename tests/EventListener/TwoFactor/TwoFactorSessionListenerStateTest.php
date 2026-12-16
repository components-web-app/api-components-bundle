<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Tests\EventListener\TwoFactor;

use Doctrine\ORM\Tools\SchemaTool;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Silverback\ApiComponentsBundle\Entity\Core\SiteConfigParameter;
use Silverback\ApiComponentsBundle\EventListener\TwoFactor\TwoFactorSessionListener;
use Silverback\ApiComponentsBundle\Helper\Session\CurrentSessionEnd;
use Silverback\ApiComponentsBundle\Helper\Session\SessionMaxAge;
use Silverback\ApiComponentsBundle\Helper\TwoFactor\TwoFactorPolicy;
use Silverback\ApiComponentsBundle\Helper\TwoFactor\TwoFactorSetupSkip;
use Silverback\ApiComponentsBundle\RefreshToken\Storage\LiveSession;
use Silverback\ApiComponentsBundle\RefreshToken\Storage\LiveSessionUser;
use Silverback\ApiComponentsBundle\RefreshToken\Storage\RefreshTokenStorageInterface;
use Silverback\ApiComponentsBundle\Security\AdminRoles;
use Silverback\ApiComponentsBundle\Security\Http\ProblemResponses;
use Silverback\ApiComponentsBundle\Tests\Helper\TwoFactor\TwoFactorHarnessTrait;
use Silverback\ApiComponentsBundle\Tests\Security\AttemptCounterDatabase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\Security\Core\Role\RoleHierarchy;

#[CoversClass(TwoFactorSessionListener::class)]
#[CoversClass(CurrentSessionEnd::class)]
#[CoversClass(TwoFactorPolicy::class)]
#[CoversClass(TwoFactorSetupSkip::class)]
final class TwoFactorSessionListenerStateTest extends TestCase
{
    use TwoFactorHarnessTrait;

    private CurrentSessionEnd $remembered;

    protected function setUp(): void
    {
        $this->setUpTwoFactor([AdminRoles::CMS_ADMIN]);
        (new SchemaTool($this->entityManager))->createSchema([$this->entityManager->getClassMetadata(SiteConfigParameter::class)]);
        $this->policy = new TwoFactorPolicy(new RoleHierarchy(AdminRoles::HIERARCHY), [AdminRoles::CMS_ADMIN], true, 30, false, true, new TwoFactorSetupSkip(AttemptCounterDatabase::registry($this->entityManager), $this->clock, 7));
        $this->remembered = new CurrentSessionEnd($this->tokenStorage, $this->createStub(RefreshTokenStorageInterface::class), new SessionMaxAge());
        $this->signInWithSession($this->persistUser('admin')->setRoles([AdminRoles::CMS_ADMIN]), false);
    }

    public function test_the_user_read_with_the_session_decides_without_loading_the_user(): void
    {
        $this->remember(new LiveSessionUser(true, true));

        self::assertSame(401, $this->respond('api_me')?->getStatusCode());
    }

    public function test_a_disabled_user_read_with_the_session_is_sent_to_set_up_whatever_the_skip(): void
    {
        $this->remember(new LiveSessionUser(false, false, $this->clock->now()));

        self::assertSame(ProblemResponses::ENROLMENT_REQUIRED, self::body($this->respond('api_me'))['reason']);
        self::assertNull($this->respond('api_components_two_factor_status'));
    }

    public function test_a_skip_in_force_read_with_the_session_lets_the_request_through(): void
    {
        $this->remember(new LiveSessionUser(true, false, $this->clock->now()->modify('-6 days')));

        self::assertNull($this->respond('api_me'));
    }

    public function test_a_skip_that_has_ended_read_with_the_session_is_sent_to_set_up(): void
    {
        $this->remember(new LiveSessionUser(true, false, $this->clock->now()->modify('-8 days')));

        self::assertSame(ProblemResponses::ENROLMENT_REQUIRED, self::body($this->respond('api_me'))['reason']);
    }

    public function test_the_roles_read_with_the_session_decide_whether_it_is_required(): void
    {
        $this->remember(new LiveSessionUser(true, false), ['ROLE_USER']);

        self::assertNull($this->respond('api_me'));
    }

    public function test_a_session_read_without_its_user_falls_back_to_the_stored_user(): void
    {
        $this->remembered->remember('session-1', new LiveSession(null, null, null, null, new LiveSessionUser(true, true)));

        self::assertSame(ProblemResponses::ENROLMENT_REQUIRED, self::body($this->respond('api_me'))['reason']);
    }

    public function test_another_session_remembered_falls_back_to_the_stored_user(): void
    {
        $this->remembered->remember('session-2', new LiveSession(null, [AdminRoles::CMS_ADMIN], null, null, new LiveSessionUser(true, true)));

        self::assertSame(ProblemResponses::ENROLMENT_REQUIRED, self::body($this->respond('api_me'))['reason']);
        self::assertNull($this->remembered->remembered('session-3'));
    }

    /**
     * @param list<string> $roles
     */
    private function remember(LiveSessionUser $user, array $roles = [AdminRoles::CMS_ADMIN]): void
    {
        $this->remembered->remember('session-1', new LiveSession(null, $roles, null, null, $user));
    }

    private function respond(string $route): ?\Symfony\Component\HttpFoundation\Response
    {
        $request = new Request();
        $request->attributes->set('_route', $route);
        $event = new RequestEvent($this->createStub(HttpKernelInterface::class), $request, HttpKernelInterface::MAIN_REQUEST);
        (new TwoFactorSessionListener($this->tokenStorage, $this->policy, $this->requests, $this->remembered))->onKernelRequest($event);

        return $event->getResponse();
    }
}
