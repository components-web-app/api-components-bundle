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
use Silverback\ApiComponentsBundle\Command\AuditLogPseudonymCommand;
use Silverback\ApiComponentsBundle\Command\UserForgetCommand;
use Silverback\ApiComponentsBundle\Helper\AuditLog\AuditLog;
use Silverback\ApiComponentsBundle\Helper\Privacy\UserErasure;
use Silverback\ApiComponentsBundle\Security\Http\ProblemResponses;
use Silverback\ApiComponentsBundle\Tests\Functional\FunctionalTestCase;
use Silverback\ApiComponentsBundle\Tests\Functional\TestBundle\Entity\User;
use Silverback\ApiComponentsBundle\Tests\Functional\Trait\AuditLogTrait;
use Silverback\ApiComponentsBundle\Tests\Functional\Trait\ConsoleTrait;
use Silverback\ApiComponentsBundle\Tests\Functional\TwoFactor\TwoFactorTrait;
use Silverback\ApiComponentsBundle\Tests\Functional\User\UserTrait;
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

    public function test_an_investigation_finds_a_deleted_users_entries_by_the_label_the_console_prints(): void
    {
        $client = static::createClient();
        $secret = self::generatedSecret();
        $user = self::signedIn($client, ['ROLE_USER'], 'leaving_user', $secret);
        $id = (string) $user->getId();
        $client->request('POST', '/me/delete', ['json' => ['password' => $secret]]);
        self::assertResponseStatusCodeSame(204);

        $tester = self::runConsoleCommand(AuditLogPseudonymCommand::NAME, ['id' => $id, '--entries' => true]);

        self::assertSame(0, $tester->getStatusCode());
        [$label] = explode("\n", $tester->getDisplay());
        $carrying = array_filter(self::auditRows(), static fn (array $row): bool => \in_array($label, [$row['actor_username'], $row['target_label'], $row['impersonator_username']], true));
        self::assertNotEmpty($carrying);
        self::assertContains(AuditLog::USER_DELETED, array_column($carrying, 'event'));
        self::assertStringContainsString('Audit log entries: ' . \count($carrying) . "\n", $tester->getDisplay());
        self::assertStringNotContainsString('leaving_user', (string) json_encode(self::auditRows()));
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
        self::assertSame(ProblemResponses::CROSS_SITE, $client->getResponse()->toArray(false)['reason']);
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

    public function test_forgetting_an_admin_pseudonymises_them_where_they_acted_as_someone(): void
    {
        $client = static::createClient();
        $bob = self::createUser(['ROLE_USER'], 'bob', 'bob@example.com', self::generatedSecret());
        self::createUser(['ROLE_USER_ADMIN'], 'carol', 'carol@example.com', self::generatedSecret());
        self::createUser(['ROLE_SUPER_ADMIN'], 'other_super_admin', 'other@example.com', self::generatedSecret());
        $switcher = self::signedIn($client, ['ROLE_SUPER_ADMIN'], 'switching_admin', self::generatedSecret(), 'switching@example.com');
        $id = strtolower((string) $switcher->getId());
        self::requestJsonLd($client, 'PATCH', self::iriOf($bob) . '?_switch_user=carol', ['enabled' => false]);
        self::assertResponseStatusCodeSame(200);
        self::assertSame($id, self::assertOneAuditRow(AuditLog::USER_DISABLED)['impersonator_id']);

        self::assertSame(0, self::runConsoleCommand(UserForgetCommand::NAME, ['user' => $id])->getStatusCode());

        $disabled = self::assertOneAuditRow(AuditLog::USER_DISABLED);
        self::assertSame(['carol', null, static::getContainer()->get(UserErasure::class)->pseudonym($id), null], [$disabled['actor_username'], $disabled['impersonator_id'], $disabled['impersonator_username'], $disabled['client_address']]);
        self::assertStringNotContainsString('switching_admin', (string) json_encode(self::auditRows()));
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
