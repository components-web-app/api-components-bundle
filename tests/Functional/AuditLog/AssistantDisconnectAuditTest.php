<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Tests\Functional\AuditLog;

use Silverback\ApiComponentsBundle\Command\PurgeAssistantConnectionsCommand;
use Silverback\ApiComponentsBundle\Helper\AuditLog\AuditLog;
use Silverback\ApiComponentsBundle\Helper\TwoFactor\TwoFactorStore;
use Silverback\ApiComponentsBundle\Mcp\SignIn\Connections;
use Silverback\ApiComponentsBundle\Mcp\SignIn\Entity\AssistantConnection;
use Silverback\ApiComponentsBundle\Mcp\SignIn\Entity\AssistantCredential;
use Silverback\ApiComponentsBundle\Tests\Functional\FunctionalTestCase;
use Silverback\ApiComponentsBundle\Tests\Functional\Mcp\SignInTrait;
use Silverback\ApiComponentsBundle\Tests\Functional\TestBundle\Entity\User;
use Silverback\ApiComponentsBundle\Tests\Functional\Trait\AuditLogTrait;
use Silverback\ApiComponentsBundle\Tests\Functional\Trait\AuthenticationTrait;
use Silverback\ApiComponentsBundle\Tests\Functional\Trait\ConsoleTrait;
use Silverback\ApiComponentsBundle\Tests\Functional\Trait\ResourceTrait;

final class AssistantDisconnectAuditTest extends FunctionalTestCase
{
    use AuditLogTrait;
    use AuthenticationTrait;
    use ConsoleTrait;
    use ResourceTrait;
    use SignInTrait;

    private const array OTHER = ['client_id' => 'https://other.example/client.json', 'redirect_uri' => 'https://other.example/callback?keep=1'];

    public function test_an_admin_disconnecting_an_assistant_names_the_assistant_and_themselves(): void
    {
        $client = self::createSignInClient();
        $user = self::signIn($client);
        self::connect($client);
        $connection = $client->request('GET', '/_/assistant_connections')->toArray()['connections'][0];

        self::assertSame(204, $client->request('DELETE', $connection['@id'])->getStatusCode());

        $row = self::assertOneAuditRow(AuditLog::ASSISTANT_DISCONNECTED);
        self::assertSame(basename($connection['@id']), $row['assistant_id']);
        self::assertSame('Claude', $row['assistant_name']);
        self::assertSame(strtolower((string) $user->getId()), $row['actor_id']);
        self::assertSame(self::iriOf($user), $row['target_iri']);
        self::assertSame([Connections::REASON_USER, 'new_user'], [$row['reason'], $row['target_label']]);
    }

    public function test_removing_an_allowed_host_records_each_assistant_it_disconnects(): void
    {
        $client = self::createSignInClient();
        self::signIn($client);
        $settings = $client->request('GET', '/_/assistant_connections')->toArray();
        $host = $client->request('POST', '/_/assistant_allowed_hosts', self::json(['host' => 'other.example', 'csrfToken' => $settings['csrfToken']]))->toArray();
        self::connect($client, self::OTHER);
        self::connect($client);

        self::assertSame(204, $client->request('DELETE', $host['@id'])->getStatusCode());

        self::assertSame([Connections::REASON_HOST_REMOVED], array_column(self::auditRows(AuditLog::ASSISTANT_DISCONNECTED), 'reason'));
    }

    public function test_a_new_password_records_every_assistant_it_disconnects(): void
    {
        $client = self::createSignInClient();
        $user = self::signIn($client);
        self::connect($client);
        self::connect($client);

        $manager = self::getEntityManager();
        $manager->find(User::class, $user->getId())->setPassword('changed');
        $manager->flush();

        $rows = self::auditRows(AuditLog::ASSISTANT_DISCONNECTED);
        self::assertCount(2, $rows);
        self::assertSame([self::iriOf($user)], array_values(array_unique(array_column($rows, 'target_iri'))));
        self::assertSame([Connections::REASON_PASSWORD_CHANGED, Connections::REASON_PASSWORD_CHANGED], array_column($rows, 'reason'));
        self::assertSame(0, self::countEntities(AssistantConnection::class));
    }

    public function test_turning_two_factor_on_or_off_records_every_assistant_it_disconnects(): void
    {
        $client = self::createSignInClient();
        $user = self::signIn($client);
        self::connect($client);
        $store = static::getContainer()->get(TwoFactorStore::class);
        $manager = self::getEntityManager();
        $managed = $manager->find(User::class, $user->getId());
        $store->startEnrolment($managed);
        $store->enable($managed);

        self::assertSame([[self::iriOf($user), Connections::REASON_TWO_FACTOR_CHANGED]], array_map(static fn (array $row): array => [$row['target_iri'], $row['reason']], self::auditRows(AuditLog::ASSISTANT_DISCONNECTED)));

        self::connect($client);
        $store->disable($manager->find(User::class, $user->getId()));

        self::assertSame([Connections::REASON_TWO_FACTOR_CHANGED, Connections::REASON_TWO_FACTOR_CHANGED], array_column(self::auditRows(AuditLog::ASSISTANT_DISCONNECTED), 'reason'));
    }

    public function test_a_two_factor_reset_records_every_assistant_it_disconnects(): void
    {
        $client = self::createSignInClient();
        $user = self::signIn($client);
        self::connect($client);
        $store = static::getContainer()->get(TwoFactorStore::class);
        $manager = self::getEntityManager();
        $managed = $manager->find(User::class, $user->getId());
        $store->startEnrolment($managed);
        $store->enable($managed);
        self::connect($client);

        static::getContainer()->get('silverback.api_components.two_factor.reset')->reset(self::getEntityManager()->find(User::class, $user->getId()), 'console');

        self::assertSame([Connections::REASON_TWO_FACTOR_CHANGED, Connections::REASON_TWO_FACTOR_CHANGED], array_column(self::auditRows(AuditLog::ASSISTANT_DISCONNECTED), 'reason'));
        self::assertSame(0, self::countEntities(AssistantConnection::class));
    }

    public function test_a_refresh_refused_for_an_account_that_may_no_longer_connect_records_the_disconnect(): void
    {
        $client = self::createSignInClient();
        $user = self::signIn($client);
        $tokens = self::connect($client);
        $manager = self::getEntityManager();
        $manager->find(User::class, $user->getId())->setRoles(['ROLE_USER']);
        $manager->flush();
        self::rebootKernel();

        self::assertOAuthError('invalid_grant', self::requestToken($client, ['grant_type' => 'refresh_token', 'refresh_token' => $tokens['refresh_token']]));

        $row = self::assertOneAuditRow(AuditLog::ASSISTANT_DISCONNECTED);
        self::assertSame([self::iriOf($user), 'Claude', Connections::REASON_REFRESH_REFUSED], [$row['target_iri'], $row['assistant_name'], $row['reason']]);
    }

    public function test_disabling_the_account_records_every_assistant_it_disconnects(): void
    {
        $client = self::createSignInClient();
        $user = self::signIn($client);
        self::connect($client);

        $manager = self::getEntityManager();
        $manager->find(User::class, $user->getId())->setEnabled(false);
        $manager->flush();

        self::assertSame(Connections::REASON_ACCOUNT_DISABLED, self::assertOneAuditRow(AuditLog::ASSISTANT_DISCONNECTED)['reason']);
    }

    public function test_a_reused_refresh_token_records_the_disconnect(): void
    {
        $client = self::createSignInClient();
        self::signIn($client);
        $tokens = self::connect($client);
        self::assertSame(200, self::refresh($client, $tokens['refresh_token'])->getStatusCode());

        self::refresh($client, $tokens['refresh_token']);

        self::assertSame(Connections::REASON_TOKEN_REUSED, self::assertOneAuditRow(AuditLog::ASSISTANT_DISCONNECTED)['reason']);
    }

    public function test_the_housekeeping_purge_is_not_recorded(): void
    {
        $client = self::createSignInClient();
        self::signIn($client);
        self::connect($client);
        $manager = self::getEntityManager();
        $manager->createQuery('UPDATE ' . AssistantCredential::class . ' t SET t.expiresAt = :past')->execute(['past' => new \DateTimeImmutable('-1 second')]);
        $manager->createQuery('UPDATE ' . AssistantConnection::class . ' c SET c.createdAt = :past')->execute(['past' => new \DateTimeImmutable('-2 hours')]);

        self::runConsoleCommand(PurgeAssistantConnectionsCommand::NAME);

        self::assertSame(0, self::countEntities(AssistantConnection::class));
        self::assertSame([], self::auditRows(AuditLog::ASSISTANT_DISCONNECTED));
    }
}
