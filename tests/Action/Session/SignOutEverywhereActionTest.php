<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Tests\Action\Session;

use ApiPlatform\Metadata\IriConverterInterface;
use Doctrine\ORM\EntityManager;
use Lexik\Bundle\JWTAuthenticationBundle\Security\Http\Cookie\JWTCookieProvider;
use PHPUnit\Framework\TestCase;
use Silverback\ApiComponentsBundle\Action\Session\SignOutEverywhereAction;
use Silverback\ApiComponentsBundle\Helper\AuditLog\AuditLog;
use Silverback\ApiComponentsBundle\Helper\Session\SignOutEverywhere;
use Silverback\ApiComponentsBundle\Helper\Sso\SsoProof;
use Silverback\ApiComponentsBundle\Helper\TwoFactor\TwoFactorCookies;
use Silverback\ApiComponentsBundle\Mercure\MercureAuthorization;
use Silverback\ApiComponentsBundle\RefreshToken\Storage\RefreshTokenStorageInterface;
use Silverback\ApiComponentsBundle\Security\AdminRoles;
use Silverback\ApiComponentsBundle\Security\Voter\UserManagementVoter;
use Silverback\ApiComponentsBundle\Tests\Functional\TestBundle\Entity\User;
use Silverback\ApiComponentsBundle\Tests\Helper\Session\SessionTestDatabase;
use Silverback\ApiComponentsBundle\Tests\Helper\TwoFactor\TwoFactorHarnessTrait;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;

final class SignOutEverywhereActionTest extends TestCase
{
    use TwoFactorHarnessTrait;

    private EntityManager $auditEntityManager;
    /** @var list<string> */
    private array $signedOut = [];
    private bool $isUserAdmin = true;
    private bool $canManage = true;

    protected function setUp(): void
    {
        $this->setUpTwoFactor();
        $this->auditEntityManager = SessionTestDatabase::entityManager();
    }

    public function test_signing_yourself_out_everywhere_ends_everything_and_clears_every_cookie(): void
    {
        $user = $this->persistUser('editor');
        $this->signInWithSession($user);

        $response = $this->action()->self();

        self::assertSame([204, 'no-store, private'], [$response->getStatusCode(), $response->headers->get('Cache-Control')]);
        self::assertSame(['editor'], $this->signedOut);
        self::assertSame([AuditLog::SIGN_OUT_EVERYWHERE], array_column(SessionTestDatabase::auditRows($this->auditEntityManager), 'event'));
        self::assertSame(
            ['api_components' => true, 'mercure' => true, TwoFactorCookies::CHALLENGE => true, TwoFactorCookies::ENROLMENT => true, SsoProof::COOKIE => true],
            self::clearedCookies($response),
        );
    }

    public function test_signing_out_everywhere_with_no_mercure_cookie_or_sso_proof_clears_the_rest(): void
    {
        $user = $this->persistUser('editor');
        $this->signInWithSession($user);

        $response = $this->action(false, false)->self();

        self::assertSame(204, $response->getStatusCode());
        self::assertSame(['api_components' => true, TwoFactorCookies::CHALLENGE => true, TwoFactorCookies::ENROLMENT => true], self::clearedCookies($response));
    }

    public function test_signing_yourself_out_everywhere_needs_a_session(): void
    {
        $response = $this->action()->self();

        self::assertSame(401, $response->getStatusCode());
        self::assertSame('Sign in to sign out everywhere.', self::body($response)['detail']);
        self::assertSame([], $this->signedOut);
    }

    public function test_a_user_admin_signs_a_user_out_everywhere(): void
    {
        $this->signInWithSession($this->persistUser('admin'));
        $user = $this->persistUser('editor');

        $response = $this->action()->user((string) $user->getId());

        self::assertSame([204, 'no-store, private', []], [$response->getStatusCode(), $response->headers->get('Cache-Control'), $response->headers->getCookies()]);
        self::assertSame(['editor'], $this->signedOut);
    }

    public function test_a_disabled_user_is_still_signed_out_everywhere(): void
    {
        $this->signInWithSession($this->persistUser('admin'));
        $user = $this->persistUser('editor')->setEnabled(false);
        $this->entityManager->flush();

        self::assertSame(204, $this->action()->user((string) $user->getId())->getStatusCode());
        self::assertSame(['editor'], $this->signedOut);
    }

    public function test_signing_a_user_out_everywhere_needs_a_session(): void
    {
        $user = $this->persistUser('editor');

        $response = $this->action()->user((string) $user->getId());

        self::assertSame([401, 'Sign in to sign a user out everywhere.'], [$response->getStatusCode(), self::body($response)['detail']]);
        self::assertSame([], $this->signedOut);
    }

    public function test_signing_a_user_out_everywhere_needs_a_user_admin(): void
    {
        $this->signInWithSession($this->persistUser('admin'));
        $user = $this->persistUser('editor');
        $this->isUserAdmin = false;

        $response = $this->action()->user((string) $user->getId());

        self::assertSame([403, 'user_admin_required'], [$response->getStatusCode(), self::body($response)['reason']]);
        self::assertSame([], $this->signedOut);
    }

    public function test_an_unknown_user_is_not_found(): void
    {
        $this->signInWithSession($this->persistUser('admin'));

        $response = $this->action()->user('0b9f4f4e-3a8b-4bb7-9b0a-4a5d3c2e1f00');

        self::assertSame([404, 'no-store, private', 'application/problem+json', 'Not Found'], [$response->getStatusCode(), $response->headers->get('Cache-Control'), $response->headers->get('Content-Type'), self::body($response)['detail']]);
    }

    public function test_a_user_the_admin_cannot_manage_is_refused(): void
    {
        $this->signInWithSession($this->persistUser('admin'));
        $user = $this->persistUser('editor');
        $this->canManage = false;

        $response = $this->action()->user((string) $user->getId());

        self::assertSame([403, 'cannot_manage_user'], [$response->getStatusCode(), self::body($response)['reason']]);
        self::assertSame([], $this->signedOut);
    }

    private function action(bool $mercureCookie = true, bool $ssoProof = true): SignOutEverywhereAction
    {
        $storage = $this->createStub(RefreshTokenStorageInterface::class);
        $storage->method('expireAll')->willReturnCallback(function (User $user, ?string $exceptSessionId = null): void {
            $this->signedOut[] = $user->getUsername() . (null === $exceptSessionId ? '' : ' except ' . $exceptSessionId);
        });
        $iriConverter = $this->createStub(IriConverterInterface::class);
        $iriConverter->method('getIriFromResource')->willReturnCallback(SessionTestDatabase::userIri(...));
        $auditLog = SessionTestDatabase::auditLog($this->auditEntityManager, $this->tokenStorage, $this->requestStack, $this->clock, $iriConverter);
        $checker = $this->createStub(AuthorizationCheckerInterface::class);
        $checker->method('isGranted')->willReturnCallback(fn (mixed $attribute, mixed $subject = null): bool => match ($attribute) {
            AdminRoles::USER_ADMIN => $this->isUserAdmin,
            UserManagementVoter::MANAGE_USER => $subject instanceof User && 'editor' === $subject->getUsername() && $this->canManage,
            default => false,
        });
        $mercure = $this->createStub(MercureAuthorization::class);
        $mercure->method('getClearAuthorizationCookie')->willReturn($mercureCookie ? Cookie::create('mercure', '', 1) : null);

        return new SignOutEverywhereAction(
            $this->requests,
            $checker,
            new SignOutEverywhere($storage, $this->store, $auditLog),
            new JWTCookieProvider('api_components'),
            $mercure,
            $this->cookies,
            $ssoProof ? $this->ssoProof : null,
        );
    }

    /**
     * @return array<string, bool>
     */
    private static function clearedCookies(Response $response): array
    {
        $cookies = [];
        foreach ($response->headers->getCookies() as $cookie) {
            $cookies[$cookie->getName()] = $cookie->getExpiresTime() < time();
        }

        return $cookies;
    }
}
