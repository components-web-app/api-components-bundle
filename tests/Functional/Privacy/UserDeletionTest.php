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
use Silverback\ApiComponentsBundle\AuditLog\AuditLog;
use Silverback\ApiComponentsBundle\Command\UserForgetCommand;
use Silverback\ApiComponentsBundle\Privacy\UserErasure;
use Silverback\ApiComponentsBundle\Tests\Functional\FunctionalTestCase;
use Silverback\ApiComponentsBundle\Tests\Functional\TestBundle\Entity\User;
use Silverback\ApiComponentsBundle\Tests\Functional\Trait\AuditLogTrait;
use Silverback\ApiComponentsBundle\Tests\Functional\Trait\ConsoleTrait;
use Silverback\ApiComponentsBundle\Tests\Functional\TwoFactor\TwoFactorTrait;
use Silverback\ApiComponentsBundle\Tests\Functional\User\UserTrait;
use Silverback\ApiComponentsBundle\TwoFactor\TwoFactorResponses;
use Symfony\Component\BrowserKit\Cookie;

final class UserDeletionTest extends FunctionalTestCase
{
    use AuditLogTrait;
    use ConsoleTrait;
    use TwoFactorTrait;
    use UserTrait;

    public function test_a_user_deletes_their_own_account_and_is_signed_out_everywhere(): void
    {
        $client = static::createClient();
        $secret = self::generatedSecret();
        $user = self::signedIn($client, ['ROLE_USER'], 'leaving_user', $secret);
        $token = $client->getKernelBrowser()->getCookieJar()->get('api_components')?->getValue();
        $id = strtolower((string) $user->getId());

        $client->request('POST', '/me/delete', ['json' => ['password' => $secret]]);

        self::assertResponseStatusCodeSame(204);
        self::assertNull(self::getEntityManager()->find(User::class, $id));
        $pseudonym = static::getContainer()->get(UserErasure::class)->pseudonym($id);
        $deleted = self::assertOneAuditRow(AuditLog::USER_DELETED);
        self::assertSame([$pseudonym, $pseudonym, null], [$deleted['target_label'], $deleted['actor_username'], $deleted['client_address']]);
        self::assertStringNotContainsString('leaving_user', (string) json_encode(self::auditRows()));
        $client->getKernelBrowser()->getCookieJar()->set(new Cookie('api_components', (string) $token));
        $client->request('GET', '/me');
        self::assertResponseStatusCodeSame(401);
    }

    public function test_deleting_your_own_account_needs_your_password(): void
    {
        $client = static::createClient();
        $secret = self::generatedSecret();
        $user = self::signedIn($client, ['ROLE_USER'], 'leaving_user', $secret);

        $client->request('POST', '/me/delete', ['json' => ['password' => strrev($secret)]]);

        self::assertResponseStatusCodeSame(422);
        self::assertNotNull(self::getEntityManager()->find(User::class, $user->getId()));
    }

    public function test_a_cross_site_deletion_must_send_json(): void
    {
        $client = static::createClient();
        $secret = self::generatedSecret();
        self::signedIn($client, ['ROLE_USER'], 'leaving_user', $secret);

        $client->request('POST', '/me/delete', ['headers' => ['Content-Type' => 'text/plain', 'Sec-Fetch-Site' => 'cross-site'], 'body' => json_encode(['password' => $secret])]);

        self::assertResponseStatusCodeSame(403);
        self::assertSame(TwoFactorResponses::CROSS_SITE, $client->getResponse()->toArray(false)['reason']);
    }

    public function test_self_deletion_can_be_switched_off(): void
    {
        static::bootKernel(['bundleConfig' => ['user' => ['self_delete' => ['enabled' => false]]]]);
        $client = static::createClient();
        $secret = self::generatedSecret();
        $user = self::signedIn($client, ['ROLE_USER'], 'leaving_user', $secret);

        $client->request('POST', '/me/delete', ['json' => ['password' => $secret]]);

        self::assertResponseStatusCodeSame(404);
        self::assertNotNull(self::getEntityManager()->find(User::class, $user->getId()));
    }

    public function test_a_user_admin_forgets_a_user_and_the_entry_names_no_one(): void
    {
        $client = static::createClient();
        $user = self::createUser(['ROLE_USER'], 'forgotten_user', 'forgotten@example.com', self::generatedSecret());
        $secret = self::generatedSecret();
        $admin = self::signedIn($client, ['ROLE_USER_ADMIN'], 'admin_user', $secret, 'admin@example.com');

        $client->request('POST', '/users/' . $user->getId() . '/forget', ['json' => ['password' => $secret]]);

        self::assertResponseStatusCodeSame(204);
        self::assertNull(self::getEntityManager()->find(User::class, $user->getId()));
        $forgotten = self::assertOneAuditRow(AuditLog::USER_FORGOTTEN);
        self::assertSame([null, null, strtolower((string) $admin->getId())], [$forgotten['target_iri'], $forgotten['target_label'], $forgotten['actor_id']]);
        $body = (string) json_encode(self::auditRows());
        self::assertStringNotContainsString('forgotten_user', $body);
        self::assertStringNotContainsString('forgotten@example.com', $body);
    }

    public function test_the_console_forgets_a_user_who_was_already_deleted(): void
    {
        static::bootKernel();
        $user = self::createUser(['ROLE_USER'], 'gone_user', 'gone@example.com', self::generatedSecret());
        $id = (string) $user->getId();
        $manager = self::getEntityManager();
        $manager->remove($manager->find(User::class, $id));
        $manager->flush();
        static::rebootKernel();

        $tester = self::runConsoleCommand(UserForgetCommand::NAME, ['user' => $id]);

        self::assertSame(0, $tester->getStatusCode());
        self::assertStringContainsString('The user no longer exists', $tester->getDisplay());
        self::assertSame(AuditLog::SOURCE_CONSOLE, self::assertOneAuditRow(AuditLog::USER_FORGOTTEN)['source']);
        self::assertStringNotContainsString('gone_user', (string) json_encode(self::auditRows()));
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
}
