<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Tests\Action\Privacy;

use Lexik\Bundle\JWTAuthenticationBundle\Security\Http\Cookie\JWTCookieProvider;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Silverback\ApiComponentsBundle\Action\Privacy\UserDeletionAction;
use Silverback\ApiComponentsBundle\DataProcessor\StateProcessor\LastSuperAdminStateProcessor;
use Silverback\ApiComponentsBundle\Helper\AuditLog\AuditLog;
use Silverback\ApiComponentsBundle\Helper\AuditLog\AuditLogRecord;
use Silverback\ApiComponentsBundle\Helper\Privacy\PrivacyStepUp;
use Silverback\ApiComponentsBundle\Helper\Sso\SsoProof;
use Silverback\ApiComponentsBundle\Helper\TwoFactor\StepUp;
use Silverback\ApiComponentsBundle\Helper\TwoFactor\TwoFactorCookies;
use Silverback\ApiComponentsBundle\Security\AdminRoles;
use Silverback\ApiComponentsBundle\Security\Http\ProblemResponses;
use Silverback\ApiComponentsBundle\Security\Voter\UserManagementVoter;
use Silverback\ApiComponentsBundle\Tests\Helper\Privacy\PersonalDataHarnessTrait;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;

#[CoversClass(UserDeletionAction::class)]
final class UserDeletionActionTest extends TestCase
{
    use PersonalDataHarnessTrait;

    protected function setUp(): void
    {
        $this->setUpPersonalData();
        $this->listenForDeletions();
    }

    public function test_a_user_deletes_their_own_account_and_every_session_cookie_is_cleared(): void
    {
        $user = $this->persistUser();
        $this->signInWithSession($user);
        $pseudonym = $this->erasure()->pseudonym((string) $user->getId());

        $response = $this->action()->self(self::jsonRequest(['password' => $this->password]));

        self::assertSame([204, 'no-store, private'], [$response->getStatusCode(), $response->headers->get('Cache-Control')]);
        self::assertNull($this->userRow('user'));
        self::assertSame(['user'], $this->expiredSessions);
        $cleared = array_map(static fn ($cookie): array => [$cookie->getName(), $cookie->isCleared()], $response->headers->getCookies());
        self::assertContains(['api_components', true], $cleared);
        self::assertContains([TwoFactorCookies::CHALLENGE, true], $cleared);
        self::assertContains([SsoProof::COOKIE, true], $cleared);
        self::assertSame([$pseudonym], array_values(array_unique(array_column($this->auditRows(), 'targetLabel'))));
    }

    public function test_self_deletion_switched_off_is_not_found(): void
    {
        $user = $this->persistUser();
        $this->signInWithSession($user);

        $response = $this->action(selfDeleteEnabled: false)->self(self::jsonRequest(['password' => $this->password]));

        self::assertSame(404, $response->getStatusCode());
        self::assertNotNull($this->userRow('user'));
    }

    public function test_self_deletion_needs_a_signed_in_user(): void
    {
        self::assertSame(401, $this->action()->self(self::jsonRequest(['password' => $this->password]))->getStatusCode());
    }

    public function test_self_deletion_needs_the_password_and_second_factor(): void
    {
        [$user, $secret] = $this->enrolledUser();
        $this->signInWithSession($user);

        $noPassword = $this->action()->self(self::jsonRequest());
        $noCode = $this->action()->self(self::jsonRequest(['password' => $this->password]));

        self::assertSame([422, 'password'], [$noPassword->getStatusCode(), self::body($noPassword)['violations'][0]['propertyPath']]);
        self::assertSame([422, ProblemResponses::CODE_PROPERTY], [$noCode->getStatusCode(), self::body($noCode)['violations'][0]['propertyPath']]);
        self::assertNotNull($this->userRow('user'));
        self::assertSame(204, $this->action()->self(self::jsonRequest(['password' => $this->password, ProblemResponses::CODE_PROPERTY => $this->code($secret)]))->getStatusCode());
    }

    public function test_the_last_super_admin_cannot_delete_themselves(): void
    {
        $user = $this->persistUser()->setRoles(['ROLE_SUPER_ADMIN']);
        $this->entityManager->flush();
        $this->signInWithSession($user);

        $response = $this->action()->self(self::jsonRequest(['password' => $this->password]));

        self::assertSame([422, LastSuperAdminStateProcessor::MESSAGE, ''], [$response->getStatusCode(), self::body($response)['detail'], self::body($response)['violations'][0]['propertyPath']]);
        self::assertNotNull($this->userRow('user'));
        self::assertSame([], $this->expiredSessions);
    }

    public function test_a_user_admin_forgets_a_user_they_may_manage_without_naming_them(): void
    {
        $user = $this->persistUser();
        $admin = $this->persistUser('admin');
        $this->writeAudit(AuditLog::SIGN_IN, $user, $user, '192.0.2.1');
        $this->auditWriter->write(new AuditLogRecord(AuditLog::USER_ENABLED, targetLabel: 'user@example.com', clientAddress: '192.0.2.2'));
        $this->signInWithSession($admin);
        $pseudonym = $this->erasure()->pseudonym((string) $user->getId());

        $response = $this->action()->forget((string) $user->getId(), self::jsonRequest(['password' => $this->password]));

        self::assertSame([204, 'no-store, private'], [$response->getStatusCode(), $response->headers->get('Cache-Control')]);
        self::assertNull($this->userRow('user'));
        $rows = array_column($this->auditRows(), null, 'event');
        self::assertSame([$pseudonym, null], [$rows[AuditLog::USER_ENABLED]['targetLabel'], $rows[AuditLog::USER_ENABLED]['clientAddress']]);
        self::assertSame([null, null, strtolower((string) $admin->getId())], [$rows[AuditLog::USER_FORGOTTEN]['targetIri'], $rows[AuditLog::USER_FORGOTTEN]['targetLabel'], $rows[AuditLog::USER_FORGOTTEN]['actorId']]);
        $json = (string) json_encode($this->auditRows());
        self::assertStringNotContainsString('"user@example.com"', $json);
        self::assertNotContains('user', [...array_column($this->auditRows(), 'actorUsername'), ...array_column($this->auditRows(), 'targetLabel')]);
    }

    public function test_a_user_admin_forgets_an_already_deleted_user_by_id(): void
    {
        $admin = $this->persistUser('admin');
        $id = '0b5b8a6e-6d6f-4e43-9b1c-6f1f2a3b4c5d';
        $this->auditWriter->write(new AuditLogRecord(AuditLog::SIGN_IN, actorId: $id, actorUsername: 'gone', clientAddress: '192.0.2.1'));
        $this->auditWriter->write(new AuditLogRecord(AuditLog::USER_ENABLED, targetIri: '/users/' . $id, targetLabel: 'gone'));
        $this->signInWithSession($admin);

        $response = $this->action()->forget($id, self::jsonRequest(['password' => $this->password]));

        self::assertSame(204, $response->getStatusCode());
        $pseudonym = $this->erasure()->pseudonym($id);
        self::assertSame([$pseudonym, $pseudonym], [$this->auditRows()[0]['actorUsername'], $this->auditRows()[1]['targetLabel']]);
    }

    /**
     * @return iterable<string, array{bool, bool, string, bool, int, ?string}>
     */
    public static function forgetRefusals(): iterable
    {
        yield 'signed out' => [false, true, 'user', true, 401, null];
        yield 'not a user admin' => [true, false, 'user', true, 403, 'user_admin_required'];
        yield 'a user they cannot manage' => [true, true, 'user', false, 403, 'cannot_manage_user'];
        yield 'themselves' => [true, true, 'admin', true, 403, UserDeletionAction::USE_SELF_DELETE];
        yield 'an id that is no user id' => [true, true, 'not-a-uuid', true, 404, null];
    }

    #[DataProvider('forgetRefusals')]
    public function test_forgetting_needs_a_user_admin_who_can_manage_the_user(bool $isSignedIn, bool $isUserAdmin, string $target, bool $canManage, int $status, ?string $reason): void
    {
        $user = $this->persistUser();
        $admin = $this->persistUser('admin');
        if ($isSignedIn) {
            $this->signInWithSession($admin);
        }
        $id = match ($target) {
            'user' => (string) $user->getId(),
            'admin' => (string) $admin->getId(),
            default => $target,
        };

        $response = $this->action($isUserAdmin, $canManage)->forget($id, self::jsonRequest(['password' => $this->password]));

        self::assertSame([$status, $reason], [$response->getStatusCode(), self::body($response)['reason'] ?? null]);
        self::assertNotNull($this->userRow('user'));
        self::assertNotContains(AuditLog::USER_FORGOTTEN, array_column($this->auditRows(), 'event'));
    }

    public function test_forgetting_needs_the_admins_own_password(): void
    {
        $user = $this->persistUser();
        $this->signInWithSession($this->persistUser('admin'));

        $response = $this->action()->forget((string) $user->getId(), self::jsonRequest(['password' => strrev($this->password)]));

        self::assertSame([422, 'password'], [$response->getStatusCode(), self::body($response)['violations'][0]['propertyPath']]);
        self::assertNotNull($this->userRow('user'));
    }

    public function test_the_last_super_admin_is_not_forgotten(): void
    {
        $user = $this->persistUser()->setRoles(['ROLE_SUPER_ADMIN']);
        $this->entityManager->flush();
        $this->signInWithSession($this->persistUser('admin'));

        $response = $this->action()->forget((string) $user->getId(), self::jsonRequest(['password' => $this->password]));

        self::assertSame(422, $response->getStatusCode());
        self::assertNotNull($this->userRow('user'));
        self::assertNotContains(AuditLog::USER_FORGOTTEN, array_column($this->auditRows(), 'event'));
    }

    private function action(bool $isUserAdmin = true, bool $canManage = true, bool $selfDeleteEnabled = true): UserDeletionAction
    {
        $authorization = $this->createStub(AuthorizationCheckerInterface::class);
        $authorization->method('isGranted')->willReturnCallback(static fn (string $attribute): bool => match ($attribute) {
            AdminRoles::USER_ADMIN => $isUserAdmin,
            UserManagementVoter::MANAGE_USER => $canManage,
        });

        return new UserDeletionAction(
            $this->requests,
            $authorization,
            new PrivacyStepUp($this->requests, new StepUp($this->secondFactor, $this->requests, $this->requestStack)),
            $this->deleter(),
            $this->erasure(),
            $this->auditLog,
            $this->cookies,
            new JWTCookieProvider('api_components', 3600, 'none', '/', 'example.com'),
            $selfDeleteEnabled,
            null,
            $this->ssoProof,
        );
    }

    private function userRow(string $username): mixed
    {
        return $this->entityManager->getConnection()->fetchOne('SELECT id FROM _acb_user WHERE username = ?', [$username]) ?: null;
    }
}
