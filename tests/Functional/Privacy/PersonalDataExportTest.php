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

use Silverback\ApiComponentsBundle\AuditLog\AuditLog;
use Silverback\ApiComponentsBundle\Sso\Entity\SsoIdentity;
use Silverback\ApiComponentsBundle\Tests\Functional\FunctionalTestCase;
use Silverback\ApiComponentsBundle\Tests\Functional\TestBundle\Entity\User;
use Silverback\ApiComponentsBundle\Tests\Functional\Trait\AuditLogTrait;
use Silverback\ApiComponentsBundle\Tests\Functional\TwoFactor\TwoFactorTrait;
use Silverback\ApiComponentsBundle\Tests\Functional\User\UserTrait;

final class PersonalDataExportTest extends FunctionalTestCase
{
    use AuditLogTrait;
    use TwoFactorTrait;
    use UserTrait;

    public function test_a_user_exports_everything_stored_about_them_and_no_secret(): void
    {
        $client = static::createClient();
        $user = self::loginWithRoles($client, ['ROLE_USER']);
        self::changeUser($user, static fn (User $stored) => $stored->setAdminPreferences(['theme' => 'dark'])->setIdleTimeoutMinutes(15));
        $twoFactor = self::enableTotp($user);
        $manager = self::getEntityManager();
        $manager->persist(new SsoIdentity($manager->find(User::class, $user->getId()), 'google', 'google-subject', 'user@example.com', new \DateTimeImmutable('-1 day')));
        $manager->flush();
        static::rebootKernel();

        $client->request('GET', '/me/export');

        self::assertResponseIsSuccessful();
        $headers = $client->getResponse()->getHeaders(false);
        self::assertSame('no-store, private', $headers['cache-control'][0]);
        self::assertStringStartsWith('attachment; filename=', $headers['content-disposition'][0]);
        self::assertStringStartsWith('application/json', $headers['content-type'][0]);
        $export = $client->getResponse()->toArray();
        self::assertSame(['exportedAt', 'user', 'sessions', 'twoFactor', 'ssoIdentities', 'assistantConnections', 'assistantAllowedHosts', 'auditLog', 'changeHistory'], array_keys($export));
        self::assertSame([self::iriOf($user), $user->getUsername(), ['theme' => 'dark'], 15, 15], [$export['user']['@id'], $export['user']['username'], $export['user']['adminPreferences'], $export['user']['idleTimeoutMinutes'], $export['user']['effectiveIdleTimeoutMinutes']]);
        self::assertTrue($export['sessions'][0]['live']);
        self::assertSame([true, true, \count($twoFactor['recoveryCodes'])], [$export['twoFactor']['enabled'], $export['twoFactor']['authenticatorApp'], $export['twoFactor']['recoveryCodesRemaining']]);
        self::assertSame([['google', 'google-subject', 'user@example.com']], array_map(static fn (array $identity): array => [$identity['provider'], $identity['subject'], $identity['emailAddress']], $export['ssoIdentities']));
        self::assertNotSame([], $export['auditLog']);
        $body = (string) $client->getResponse()->getContent();
        $stored = self::getEntityManager()->find(User::class, $user->getId());
        foreach ([$stored->getPassword(), $stored->getTwoFactorSecret(), $twoFactor['secret'], ...$twoFactor['recoveryCodes']] as $secret) {
            self::assertStringNotContainsString($secret, $body);
        }
        self::assertStringNotContainsString('"sessionId"', $body);
        $row = self::assertOneAuditRow(AuditLog::PERSONAL_DATA_EXPORTED);
        self::assertSame([self::iriOf($user), strtolower((string) $user->getId())], [$row['target_iri'], $row['actor_id']]);
    }

    public function test_exporting_needs_a_signed_in_user(): void
    {
        $client = static::createClient();

        $client->request('GET', '/me/export');

        self::assertResponseStatusCodeSame(401);
    }

    public function test_a_user_admin_exports_a_user_they_may_manage(): void
    {
        $client = static::createClient();
        $user = self::createUser(['ROLE_USER'], 'target_user', 'target@example.com');
        $admin = self::loginWithRoles($client, ['ROLE_USER_ADMIN'], 'admin_user', 'admin@example.com');

        $client->request('GET', '/users/' . $user->getId() . '/export');

        self::assertResponseIsSuccessful();
        self::assertSame('target_user', $client->getResponse()->toArray()['user']['username']);
        $row = self::assertOneAuditRow(AuditLog::PERSONAL_DATA_EXPORTED);
        self::assertSame([self::iriOf($user), strtolower((string) $admin->getId())], [$row['target_iri'], $row['actor_id']]);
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
    #[\PHPUnit\Framework\Attributes\DataProvider('refusals')]
    public function test_exporting_another_user_needs_a_user_admin_who_can_manage_them(array $callerRoles, array $targetRoles): void
    {
        $client = static::createClient();
        $user = self::createUser($targetRoles, 'target_user', 'target@example.com');
        self::loginWithRoles($client, $callerRoles, 'caller_user', 'caller@example.com');

        $client->request('GET', '/users/' . $user->getId() . '/export');

        self::assertResponseStatusCodeSame(403);
        self::assertSame([], self::auditRows(AuditLog::PERSONAL_DATA_EXPORTED));
    }

    public function test_an_unknown_user_is_not_found(): void
    {
        $client = static::createClient();
        self::loginWithRoles($client, ['ROLE_USER_ADMIN']);

        $client->request('GET', '/users/00000000-0000-4000-8000-000000000000/export');

        self::assertResponseStatusCodeSame(404);
    }
}
