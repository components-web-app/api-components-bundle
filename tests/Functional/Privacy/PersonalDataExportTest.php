<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Tests\Functional\Privacy;

use ApiPlatform\Test\Client;
use PHPUnit\Framework\Attributes\DataProvider;
use Silverback\ApiComponentsBundle\Entity\Sso\SsoIdentity;
use Silverback\ApiComponentsBundle\Helper\AuditLog\AuditLog;
use Silverback\ApiComponentsBundle\Helper\TwoFactor\TwoFactorStore;
use Silverback\ApiComponentsBundle\Security\Http\ProblemResponses;
use Silverback\ApiComponentsBundle\Tests\Functional\FunctionalTestCase;
use Silverback\ApiComponentsBundle\Tests\Functional\TestBundle\Entity\User;
use Silverback\ApiComponentsBundle\Tests\Functional\Trait\AuditLogTrait;
use Silverback\ApiComponentsBundle\Tests\Functional\TwoFactor\TwoFactorTrait;
use Silverback\ApiComponentsBundle\Tests\Functional\User\UserTrait;
use Symfony\Component\BrowserKit\Cookie;

final class PersonalDataExportTest extends FunctionalTestCase
{
    use AuditLogTrait;
    use TwoFactorTrait;
    use UserTrait;

    public function test_a_user_exports_everything_stored_about_them_and_no_secret(): void
    {
        $client = static::createClient();
        $secret = self::generatedSecret();
        $user = self::signedIn($client, ['ROLE_USER'], 'new_user', $secret);
        self::changeUser($user, static fn (User $stored) => $stored->setAdminPreferences(['theme' => 'dark'])->setIdleTimeoutMinutes(15));
        $twoFactor = self::enableTotp($user);
        $manager = self::getEntityManager();
        $manager->persist(new SsoIdentity($manager->find(User::class, $user->getId()), 'google', 'google-subject', 'user@example.com', new \DateTimeImmutable('-1 day')));
        $manager->flush();
        static::rebootKernel();

        self::export($client, '/me/export', ['password' => $secret, ProblemResponses::CODE_PROPERTY => self::totpCode($twoFactor['secret'])]);

        self::assertResponseIsSuccessful();
        $headers = $client->getResponse()->getHeaders(false);
        self::assertSame('no-store, private', $headers['cache-control'][0]);
        self::assertStringStartsWith('attachment; filename=', $headers['content-disposition'][0]);
        self::assertStringStartsWith('application/json', $headers['content-type'][0]);
        $export = $client->getResponse()->toArray();
        self::assertSame(['exportedAt', 'user', 'sessions', 'twoFactor', 'ssoIdentities', 'assistantConnections', 'assistantAllowedHosts', 'auditLog', 'changeHistory', 'truncated'], array_keys($export));
        self::assertSame([self::iriOf($user), $user->getUsername(), ['theme' => 'dark'], 15, 15], [$export['user']['@id'], $export['user']['username'], $export['user']['adminPreferences'], $export['user']['idleTimeoutMinutes'], $export['user']['effectiveIdleTimeoutMinutes']]);
        self::assertTrue($export['sessions'][0]['live']);
        self::assertSame([true, true, \count($twoFactor['recoveryCodes'])], [$export['twoFactor']['enabled'], $export['twoFactor']['authenticatorApp'], $export['twoFactor']['recoveryCodesRemaining']]);
        self::assertIsInt($export['twoFactor']['lastTotpStep']);
        self::assertSame([['google', 'google-subject', 'user@example.com']], array_map(static fn (array $identity): array => [$identity['provider'], $identity['subject'], $identity['emailAddress']], $export['ssoIdentities']));
        self::assertNotSame([], $export['auditLog']);
        self::assertSame(['sessions' => false, 'auditLog' => false, 'changeHistory' => false], $export['truncated']);
        $body = (string) $client->getResponse()->getContent();
        $stored = self::getEntityManager()->find(User::class, $user->getId());
        foreach ([$stored->getPassword(), $stored->getTwoFactorSecret(), $twoFactor['secret'], $secret, ...$twoFactor['recoveryCodes']] as $value) {
            self::assertStringNotContainsString($value, $body);
        }
        self::assertStringNotContainsString('"sessionId"', $body);
        $row = self::assertOneAuditRow(AuditLog::PERSONAL_DATA_EXPORTED);
        self::assertSame([self::iriOf($user), strtolower((string) $user->getId())], [$row['target_iri'], $row['actor_id']]);
    }

    public function test_an_authenticator_app_set_up_that_was_never_confirmed_is_not_exported_as_one(): void
    {
        $client = static::createClient();
        $secret = self::generatedSecret();
        $user = self::signedIn($client, ['ROLE_USER'], 'new_user', $secret);
        static::getContainer()->get(TwoFactorStore::class)->startEnrolment(self::getEntityManager()->find(User::class, $user->getId()));
        static::rebootKernel();

        self::export($client, '/me/export', ['password' => $secret]);

        self::assertResponseIsSuccessful();
        self::assertSame([false, false], [$client->getResponse()->toArray()['twoFactor']['enabled'], $client->getResponse()->toArray()['twoFactor']['authenticatorApp']]);
    }

    public function test_exporting_needs_a_signed_in_user(): void
    {
        $client = static::createClient();

        self::export($client, '/me/export', ['password' => self::generatedSecret()]);

        self::assertResponseStatusCodeSame(401);
    }

    public function test_the_export_routes_take_no_get(): void
    {
        $client = static::createClient();
        $secret = self::generatedSecret();
        $user = self::signedIn($client, ['ROLE_SUPER_ADMIN'], 'admin_user', $secret);

        $client->request('GET', '/me/export');
        self::assertResponseStatusCodeSame(405);
        $client->request('GET', '/users/' . $user->getId() . '/export');
        self::assertResponseStatusCodeSame(405);
    }

    /**
     * @return iterable<string, array{?string, string, ?string}>
     */
    public static function stepUpRefusals(): iterable
    {
        yield 'no password' => [null, 'password', null];
        yield 'a wrong password' => ['wrong', 'password', null];
        yield 'no second factor' => ['right', ProblemResponses::CODE_PROPERTY, ProblemResponses::CODE_REQUIRED];
    }

    #[DataProvider('stepUpRefusals')]
    public function test_exporting_your_own_data_needs_your_password_and_second_factor(?string $password, string $propertyPath, ?string $code): void
    {
        $client = static::createClient();
        $secret = self::generatedSecret();
        $user = self::signedIn($client, ['ROLE_USER'], 'new_user', $secret);
        self::enableTotp($user);

        self::export($client, '/me/export', null === $password ? [] : ['password' => 'right' === $password ? $secret : strrev($secret)]);

        self::assertResponseStatusCodeSame(422);
        self::assertSame([[$propertyPath, $code]], array_map(static fn (array $violation): array => [$violation['propertyPath'], $violation['code']], $client->getResponse()->toArray(false)['violations']));
        self::assertSame([], self::auditRows(AuditLog::PERSONAL_DATA_EXPORTED));
    }

    public function test_a_user_admin_exporting_a_user_confirms_with_their_own_password(): void
    {
        $client = static::createClient();
        $user = self::createUser(['ROLE_USER'], 'target_user', 'target@example.com', self::generatedSecret());
        $secret = self::generatedSecret();
        self::signedIn($client, ['ROLE_USER_ADMIN'], 'admin_user', $secret, 'admin@example.com');

        self::export($client, '/users/' . $user->getId() . '/export', ['password' => strrev($secret)]);

        self::assertResponseStatusCodeSame(422);
        self::assertSame('password', $client->getResponse()->toArray(false)['violations'][0]['propertyPath']);
    }

    public function test_a_cross_site_export_must_send_json(): void
    {
        $client = static::createClient();
        $secret = self::generatedSecret();
        self::signedIn($client, ['ROLE_USER'], 'new_user', $secret);

        $client->request('POST', '/me/export', ['headers' => ['Content-Type' => 'text/plain', 'Sec-Fetch-Site' => 'cross-site'], 'body' => json_encode(['password' => $secret])]);

        self::assertResponseStatusCodeSame(403);
        self::assertSame(ProblemResponses::CROSS_SITE, $client->getResponse()->toArray(false)['reason']);
    }

    public function test_a_user_admin_exports_a_user_they_may_manage_without_their_own_preferences(): void
    {
        $client = static::createClient();
        $user = self::createUser(['ROLE_USER'], 'target_user', 'target@example.com', self::generatedSecret());
        self::changeUser($user, static fn (User $stored) => $stored->setAdminPreferences(['theme' => 'dark']));
        $secret = self::generatedSecret();
        $admin = self::signedIn($client, ['ROLE_USER_ADMIN'], 'admin_user', $secret, 'admin@example.com');

        self::export($client, '/users/' . $user->getId() . '/export', ['password' => $secret]);

        self::assertResponseIsSuccessful();
        $export = $client->getResponse()->toArray();
        self::assertSame('target_user', $export['user']['username']);
        self::assertArrayNotHasKey('adminPreferences', $export['user']);
        $row = self::assertOneAuditRow(AuditLog::PERSONAL_DATA_EXPORTED);
        self::assertSame([self::iriOf($user), strtolower((string) $admin->getId())], [$row['target_iri'], $row['actor_id']]);
    }

    public function test_the_export_holds_nothing_identifying_another_person_who_acted_on_the_user(): void
    {
        $client = static::createClient();
        $secret = self::generatedSecret();
        $user = self::createUser(['ROLE_USER'], 'target_user', 'target@example.com', $secret);
        $admin = self::createUser(['ROLE_SUPER_ADMIN'], 'boss_admin_name', 'boss@example.com', self::generatedSecret());
        $browser = $client->getKernelBrowser();
        $browser->setServerParameter('REMOTE_ADDR', '198.51.100.77');
        $browser->setServerParameter('HTTP_USER_AGENT', 'BossBrowser/9.9');
        $browser->getCookieJar()->set(new Cookie('api_components', self::createToken($admin)));
        $client->request('PATCH', self::iriOf($user), ['headers' => ['Content-Type' => 'application/merge-patch+json'], 'json' => ['roles' => ['ROLE_CMS_ADMIN']]]);
        self::assertResponseIsSuccessful();
        $browser->getCookieJar()->clear();
        $browser->setServerParameter('REMOTE_ADDR', '203.0.113.99');
        $browser->setServerParameter('HTTP_USER_AGENT', 'IntruderAgent/6.6');
        self::signIn($client, 'target_user', strrev($secret));
        $browser->getCookieJar()->clear();
        $browser->setServerParameter('REMOTE_ADDR', '192.0.2.5');
        $browser->setServerParameter('HTTP_USER_AGENT', 'OwnBrowser/1.0');
        $browser->getCookieJar()->set(new Cookie('api_components', self::createToken($user)));

        self::export($client, '/me/export', ['password' => $secret]);

        self::assertResponseIsSuccessful();
        $body = (string) $client->getResponse()->getContent();
        foreach (['198.51.100.77', 'BossBrowser', 'boss_admin_name', strtolower((string) $admin->getId()), '203.0.113.99', 'IntruderAgent'] as $value) {
            self::assertStringNotContainsString($value, $body);
        }
        $byEvent = array_column($client->getResponse()->toArray()['auditLog'], null, 'event');
        self::assertSame(['source' => 'user'], $byEvent[AuditLog::USER_ROLES_CHANGED]['actor']);
        self::assertSame([null, null, null], [$byEvent[AuditLog::SIGN_IN]['clientAddress'], $byEvent[AuditLog::SIGN_IN]['userAgent'], $byEvent[AuditLog::SIGN_IN]['attemptFingerprint']]);
    }

    /**
     * @return iterable<string, array{list<string>, list<string>}>
     */
    public static function refusals(): iterable
    {
        yield 'a plain user' => [['ROLE_USER'], ['ROLE_USER']];
        yield 'a content admin' => [['ROLE_CMS_ADMIN'], ['ROLE_USER']];
        yield 'a user admin on an admin who outranks them' => [['ROLE_USER_ADMIN'], ['ROLE_ADMIN']];
    }

    /**
     * @param list<string> $callerRoles
     * @param list<string> $targetRoles
     */
    #[DataProvider('refusals')]
    public function test_exporting_another_user_needs_a_user_admin_who_can_manage_them(array $callerRoles, array $targetRoles): void
    {
        $client = static::createClient();
        $user = self::createUser($targetRoles, 'target_user', 'target@example.com', self::generatedSecret());
        $secret = self::generatedSecret();
        self::signedIn($client, $callerRoles, 'caller_user', $secret, 'caller@example.com');

        self::export($client, '/users/' . $user->getId() . '/export', ['password' => $secret]);

        self::assertResponseStatusCodeSame(403);
        self::assertSame([], self::auditRows(AuditLog::PERSONAL_DATA_EXPORTED));
    }

    public function test_an_unknown_user_is_not_found(): void
    {
        $client = static::createClient();
        $secret = self::generatedSecret();
        self::signedIn($client, ['ROLE_USER_ADMIN'], 'admin_user', $secret);

        self::export($client, '/users/00000000-0000-4000-8000-000000000000/export', ['password' => $secret]);

        self::assertResponseStatusCodeSame(404);
    }

    /**
     * @param list<string> $roles
     */
    private static function signedIn(Client $client, array $roles, string $username, string $password, string $emailAddress = 'user@example.com'): User
    {
        $user = self::createUser($roles, $username, $emailAddress, $password);
        $client->getKernelBrowser()->getCookieJar()->set(new Cookie('api_components', self::createToken($user)));

        return $user;
    }

    /**
     * @param array<string, mixed> $body
     */
    private static function export(Client $client, string $path, array $body): void
    {
        $client->request('POST', $path, ['json' => $body]);
    }
}
