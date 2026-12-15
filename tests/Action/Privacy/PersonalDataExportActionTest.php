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

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Silverback\ApiComponentsBundle\Action\Privacy\PersonalDataExportAction;
use Silverback\ApiComponentsBundle\Helper\AuditLog\AuditLog;
use Silverback\ApiComponentsBundle\Helper\Privacy\PrivacyStepUp;
use Silverback\ApiComponentsBundle\Helper\Sso\SsoProof;
use Silverback\ApiComponentsBundle\Helper\TwoFactor\StepUp;
use Silverback\ApiComponentsBundle\Security\AdminRoles;
use Silverback\ApiComponentsBundle\Security\Http\ProblemResponses;
use Silverback\ApiComponentsBundle\Security\Voter\UserManagementVoter;
use Silverback\ApiComponentsBundle\Tests\Helper\Privacy\PersonalDataHarnessTrait;
use Symfony\Component\HttpKernel\Exception\UnsupportedMediaTypeHttpException;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;

#[CoversClass(PersonalDataExportAction::class)]
#[CoversClass(PrivacyStepUp::class)]
final class PersonalDataExportActionTest extends TestCase
{
    use PersonalDataHarnessTrait;

    protected function setUp(): void
    {
        $this->setUpPersonalData();
    }

    public function test_a_user_exports_their_own_data_with_their_password(): void
    {
        $user = $this->persistUser()->setAdminPreferences(['theme' => 'dark']);
        $this->entityManager->flush();
        $this->signInWithSession($user);

        $response = $this->action()->self(self::jsonRequest(['password' => $this->password]));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('attachment; filename=personal-data-' . $user->getId() . '.json', $response->headers->get('Content-Disposition'));
        self::assertSame('no-store, private', $response->headers->get('Cache-Control'));
        self::assertStringContainsString("{\n    \"exportedAt\"", (string) $response->getContent());
        self::assertStringContainsString('"@id": "/users/' . $user->getId() . '"', (string) $response->getContent());
        self::assertSame(['theme' => 'dark'], self::body($response)['user']['adminPreferences']);
        self::assertSame([[AuditLog::PERSONAL_DATA_EXPORTED, '/users/' . $user->getId(), strtolower((string) $user->getId())]], $this->exportRows());
    }

    public function test_exporting_your_own_data_needs_a_signed_in_user(): void
    {
        $response = $this->action()->self(self::jsonRequest(['password' => $this->password]));

        self::assertSame([401, []], [$response->getStatusCode(), $this->exportRows()]);
    }

    /**
     * @return iterable<string, array{bool, string}>
     */
    public static function passwordRefusals(): iterable
    {
        yield 'no body' => [false, 'Enter your current password.'];
        yield 'a wrong password' => [true, 'The password is not correct.'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('passwordRefusals')]
    public function test_your_own_export_needs_your_password(bool $sendsWrongPassword, string $message): void
    {
        $body = $sendsWrongPassword ? ['password' => strrev($this->password)] : null;
        $user = $this->persistUser();
        $this->signInWithSession($user);

        $response = $this->action()->self(self::jsonRequest($body));

        self::assertSame([422, 'password', $message], [$response->getStatusCode(), self::body($response)['violations'][0]['propertyPath'], self::body($response)['violations'][0]['message']]);
        self::assertSame([], $this->exportRows());
    }

    public function test_your_own_export_needs_your_second_factor_when_you_have_one(): void
    {
        [$user, $secret] = $this->enrolledUser();
        $this->signInWithSession($user);

        $refused = $this->action()->self(self::jsonRequest(['password' => $this->password]));
        $wrong = $this->action()->self(self::jsonRequest(['password' => $this->password, ProblemResponses::CODE_PROPERTY => '000000' === $this->code($secret) ? '111111' : '000000']));
        $exported = $this->action()->self(self::jsonRequest(['password' => $this->password, ProblemResponses::CODE_PROPERTY => $this->code($secret)]));

        self::assertSame([422, ProblemResponses::CODE_PROPERTY, ProblemResponses::CODE_REQUIRED], [$refused->getStatusCode(), self::body($refused)['violations'][0]['propertyPath'], self::body($refused)['violations'][0]['code']]);
        self::assertSame([422, ProblemResponses::CODE_REQUIRED], [$wrong->getStatusCode(), self::body($wrong)['violations'][0]['code']]);
        self::assertSame(200, $exported->getStatusCode());
        self::assertCount(1, $this->exportRows());
    }

    public function test_an_sso_only_user_confirms_with_a_recent_sign_in_at_their_provider(): void
    {
        $user = $this->persistUser()->setSsoOnly(true);
        $this->entityManager->flush();
        $this->signInWithSession($user);

        $refused = $this->action()->self(self::jsonRequest(['password' => $this->password]));
        $request = self::jsonRequest();
        $request->cookies->set(SsoProof::COOKIE, $this->ssoProof->issue($user, 'google')->getValue());
        $this->requestStack->push($request);
        $exported = $this->action()->self(self::jsonRequest());

        self::assertSame([403, SsoProof::REAUTHENTICATION_REQUIRED], [$refused->getStatusCode(), self::body($refused)['reason']]);
        self::assertSame(200, $exported->getStatusCode());
    }

    public function test_a_body_that_is_not_json_is_refused(): void
    {
        $user = $this->persistUser();
        $this->signInWithSession($user);
        $request = self::jsonRequest(['password' => $this->password]);
        $request->headers->set('Content-Type', 'text/plain');

        $this->expectException(UnsupportedMediaTypeHttpException::class);
        $this->action()->self($request);
    }

    public function test_a_user_admin_exports_a_user_they_may_manage_without_their_preferences(): void
    {
        $user = $this->persistUser()->setAdminPreferences(['theme' => 'dark']);
        $admin = $this->persistUser('admin');
        $this->signInWithSession($admin);

        $response = $this->action()->user((string) $user->getId(), self::jsonRequest(['password' => $this->password]));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('attachment; filename=personal-data-' . $user->getId() . '.json', $response->headers->get('Content-Disposition'));
        self::assertSame('user', self::body($response)['user']['username']);
        self::assertArrayNotHasKey('adminPreferences', self::body($response)['user']);
        self::assertSame([[AuditLog::PERSONAL_DATA_EXPORTED, '/users/' . $user->getId(), strtolower((string) $admin->getId())]], $this->exportRows());
    }

    public function test_a_user_admin_exporting_themselves_by_id_gets_their_preferences(): void
    {
        $admin = $this->persistUser('admin')->setAdminPreferences(['theme' => 'dark']);
        $this->entityManager->flush();
        $this->signInWithSession($admin);

        $response = $this->action()->user((string) $admin->getId(), self::jsonRequest(['password' => $this->password]));

        self::assertSame(['theme' => 'dark'], self::body($response)['user']['adminPreferences']);
    }

    /**
     * @return iterable<string, array{bool, bool, bool, bool, int, ?string}>
     */
    public static function userRefusals(): iterable
    {
        yield 'signed out' => [false, true, true, true, 401, null];
        yield 'not a user admin' => [true, false, true, true, 403, 'user_admin_required'];
        yield 'an unknown user' => [true, true, false, true, 404, null];
        yield 'a user they cannot manage' => [true, true, true, false, 403, 'cannot_manage_user'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('userRefusals')]
    public function test_exporting_another_user_needs_a_user_admin_who_can_manage_them(bool $isSignedIn, bool $isUserAdmin, bool $exists, bool $canManage, int $status, ?string $reason): void
    {
        $user = $this->persistUser();
        $admin = $this->persistUser('admin');
        if ($isSignedIn) {
            $this->signInWithSession($admin);
        }

        $response = $this->action($isUserAdmin, $canManage)->user($exists ? (string) $user->getId() : '00000000-0000-4000-8000-000000000000', self::jsonRequest(['password' => $this->password]));

        self::assertSame([$status, $reason], [$response->getStatusCode(), self::body($response)['reason'] ?? null]);
        self::assertSame('no-store, private', $response->headers->get('Cache-Control'));
        self::assertSame([], $this->exportRows());
    }

    public function test_a_user_admin_confirms_with_their_own_password_and_second_factor(): void
    {
        $user = $this->persistUser();
        [$admin, $secret] = $this->enrolledUser('admin');
        $this->signInWithSession($admin);
        $id = (string) $user->getId();

        $wrong = $this->action()->user($id, self::jsonRequest(['password' => strrev($this->password)]));
        $noCode = $this->action()->user($id, self::jsonRequest(['password' => $this->password]));
        $exported = $this->action()->user($id, self::jsonRequest(['password' => $this->password, ProblemResponses::CODE_PROPERTY => $this->code($secret)]));

        self::assertSame([422, 'password'], [$wrong->getStatusCode(), self::body($wrong)['violations'][0]['propertyPath']]);
        self::assertSame([422, ProblemResponses::CODE_PROPERTY], [$noCode->getStatusCode(), self::body($noCode)['violations'][0]['propertyPath']]);
        self::assertSame(200, $exported->getStatusCode());
    }

    private function action(bool $isUserAdmin = true, bool $canManage = true): PersonalDataExportAction
    {
        $authorization = $this->createStub(AuthorizationCheckerInterface::class);
        $authorization->method('isGranted')->willReturnCallback(static fn (string $attribute): bool => match ($attribute) {
            AdminRoles::USER_ADMIN => $isUserAdmin,
            UserManagementVoter::MANAGE_USER => $canManage,
        });

        return new PersonalDataExportAction($this->requests, $authorization, $this->export(), $this->auditLog, new PrivacyStepUp($this->requests, new StepUp($this->secondFactor, $this->requests, $this->requestStack)));
    }

    /**
     * @return list<array{string, ?string, ?string}>
     */
    private function exportRows(): array
    {
        [$connection, $table, $columns] = $this->auditWriter->table();

        return array_map(static fn (array $row): array => [$row[$columns['event']], $row[$columns['targetIri']], $row[$columns['actorId']]], $connection->fetchAllAssociative(\sprintf("SELECT * FROM %s WHERE %s = '%s'", $table, $columns['event'], AuditLog::PERSONAL_DATA_EXPORTED)));
    }
}
