<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Tests\Mcp\SignIn;

use PHPUnit\Framework\Attributes\CoversNamespace;
use Silverback\ApiComponentsBundle\Command\PurgeAssistantConnectionsCommand;
use Silverback\ApiComponentsBundle\Mcp\SignIn\AuthorizationRequests;
use Silverback\ApiComponentsBundle\Mcp\SignIn\Connections;
use Silverback\ApiComponentsBundle\Mcp\SignIn\Entity\AssistantAllowedHost;
use Silverback\ApiComponentsBundle\Mcp\SignIn\Entity\AssistantAuthorizationRequest;
use Silverback\ApiComponentsBundle\Mcp\SignIn\Entity\AssistantConnection;
use Silverback\ApiComponentsBundle\Mcp\SignIn\Entity\AssistantCredential;
use Silverback\ApiComponentsBundle\Mcp\SignIn\Entity\CredentialType;
use Silverback\ApiComponentsBundle\Mcp\SignIn\EventListener\AccountChangeListener;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\DependencyInjection\ServiceLocator;

#[CoversNamespace('Silverback\ApiComponentsBundle\Mcp\SignIn')]
final class ConnectionsTest extends SignInTestCase
{
    public function test_a_request_is_found_only_by_its_browser_and_until_it_expires(): void
    {
        $request = $this->createRequest();
        $requests = $this->requests();

        self::assertMatchesRegularExpression('/\A[A-Za-z0-9_-]{43}\z/', $request->id);
        self::assertSame(hash('sha256', 'browser'), $request->secretHash);
        self::assertNull($requests->findUndecided('unknown', 'browser'));
        self::assertNull($requests->findUndecided($request->id, null));
        self::assertNull($requests->findUndecided($request->id, $request->secretHash));
        $this->clock->sleep(AuthorizationRequests::LIFETIME_SECONDS - 1);
        self::assertSame($request, $requests->findUndecided($request->id, 'browser'));
        $this->clock->sleep(1);
        self::assertNull($requests->findUndecided($request->id, 'browser'));
    }

    public function test_an_access_token_works_until_it_expires(): void
    {
        $connection = $this->connect('token');

        self::assertSame($connection, $this->connections()->findByAccessToken('token'));
        self::assertNull($this->connections()->findByAccessToken(hash('sha256', 'token')));
        self::assertNull($this->connections()->findByAccessToken('refresh-token'));
        $this->clock->sleep(899);
        self::assertNotNull($this->connections()->findByAccessToken('token'));
        $this->clock->sleep(1);
        self::assertNull($this->connections()->findByAccessToken('token'));
    }

    public function test_a_connection_for_another_endpoint_or_a_host_no_longer_allowed_does_not_work(): void
    {
        $this->connect('token');
        $query = 'UPDATE ' . AssistantConnection::class . ' c SET c.%s = :value';
        foreach (['resource' => 'https://old.example.com/mcp', 'redirectHost' => 'removed.example'] as $field => $value) {
            $previous = $this->entityManager->createQuery(\sprintf('SELECT c.%s FROM %s c', $field, AssistantConnection::class))->getSingleScalarResult();
            $this->entityManager->createQuery(\sprintf($query, $field))->execute(['value' => $value]);
            $this->entityManager->clear();
            self::assertNull($this->connections()->findByAccessToken('token'), $field);
            $this->entityManager->createQuery(\sprintf($query, $field))->execute(['value' => $previous]);
            $this->entityManager->clear();
            self::assertNotNull($this->connections()->findByAccessToken('token'), $field);
        }
    }

    public function test_tokens_are_renewed_only_while_the_user_can_edit(): void
    {
        $connection = $this->connect('token');
        $id = (string) $connection->getId();

        self::assertTrue($this->connections()->canRefresh($id));
        self::assertFalse($this->connections()->canRefresh('00000000-0000-4000-8000-000000000000'));
        $this->user->setRoles(['ROLE_USER_ADMIN']);
        self::assertFalse($this->connections()->canRefresh($id));
        $this->user->setRoles(['ROLE_CMS_ADMIN'])->setEnabled(false);
        self::assertFalse($this->connections()->canRefresh($id));
    }

    public function test_only_usable_connections_are_listed_newest_first(): void
    {
        $other = $this->createUser('other');
        $first = $this->connect('first');
        $this->clock->sleep(60);
        $second = $this->connect('second');
        $request = $this->createRequest();
        $this->connections()->create($this->user, $request);

        self::assertSame([$second, $first], $this->connections()->of($this->user));
        self::assertSame([], $this->connections()->of($other));
        $this->connections()->useOnce(CredentialType::Refresh, 'refresh-second');
        self::assertSame([$first], $this->connections()->of($this->user));
        $this->clock->sleep(86400);
        self::assertSame([], $this->connections()->of($this->user));
    }

    public function test_the_last_use_is_written_at_most_once_a_minute(): void
    {
        $connection = $this->connect('token');
        $lastUsedAt = function () use ($connection): ?int {
            $this->entityManager->refresh($connection);

            return $connection->lastUsedAt?->getTimestamp();
        };
        $start = $this->clock->now()->getTimestamp();

        self::assertNull($lastUsedAt());
        $this->connections()->markUsed($connection);
        self::assertSame($start, $lastUsedAt());
        $this->clock->sleep(59);
        $this->connections()->markUsed($connection);
        self::assertSame($start, $lastUsedAt());
        $this->clock->sleep(2);
        $this->connections()->markUsed($connection);
        self::assertSame($start + 61, $lastUsedAt());
    }

    public function test_disconnecting_is_limited_to_the_owner_and_the_host(): void
    {
        $other = $this->createUser('other');
        $first = $this->connect('first');
        $this->connect('local', 'http://localhost:5000/callback');

        self::assertFalse($this->connections()->disconnect($other, (string) $first->getId()));
        $this->connections()->disconnectHost($other, 'claude.ai');
        $this->connections()->disconnectAll($other, Connections::REASON_PASSWORD_CHANGED);
        self::assertSame(2, $this->rows(AssistantConnection::class));
        $this->connections()->disconnectHost($this->user, 'localhost:5000');
        self::assertSame(1, $this->rows(AssistantConnection::class));
        self::assertTrue($this->connections()->disconnect($this->user, (string) $first->getId()));
        self::assertFalse($this->connections()->disconnect($this->user, (string) $first->getId()));
        self::assertSame(0, $this->rows(AssistantCredential::class));
    }

    public function test_a_new_password_a_disabled_account_or_two_factor_turned_on_or_off_disconnects_everything_and_other_changes_do_not(): void
    {
        $this->entityManager->getEventManager()->addEventListener('postUpdate', new AccountChangeListener(new ServiceLocator(['connections' => fn () => $this->connections()])));
        $change = function (\Closure $change): int {
            $this->connect(bin2hex(random_bytes(4)));
            $change();
            $this->entityManager->flush();

            return $this->rows(AssistantConnection::class);
        };

        self::assertSame(1, $change(fn () => $this->user->setUsername('renamed')));
        self::assertSame(0, $change(fn () => $this->user->setPassword('changed')));
        self::assertSame(0, $change(fn () => $this->user->setEnabled(false)));
        self::assertSame(1, $change(fn () => $this->user->setEnabled(true)));
        self::assertSame(0, $change(fn () => $this->user->setTwoFactorEnabled(true)));
        self::assertSame(0, $change(fn () => $this->user->setTwoFactorEnabled(false)));
        self::assertSame(1, $change(fn () => $this->user->bumpTwoFactorStamp()));
    }

    public function test_the_clean_up_removes_only_what_nothing_can_use(): void
    {
        $this->connect('token');
        $request = $this->createRequest();
        $this->connections()->create($this->user, $request);
        $purge = function (): string {
            $tester = new CommandTester(new PurgeAssistantConnectionsCommand($this->connections()));
            self::assertSame(0, $tester->execute([]));

            return trim($tester->getDisplay());
        };

        self::assertSame('Deleted 0 expired rows.', $purge());
        $this->clock->sleep(3600);
        self::assertSame('Deleted 3 expired rows.', $purge());
        self::assertSame(1, $this->rows(AssistantCredential::class));
        $this->clock->sleep(1);
        self::assertSame('Deleted 1 expired rows.', $purge());
        $this->clock->sleep(86400);
        self::assertSame('Deleted 2 expired rows.', $purge());
        self::assertSame(0, $this->rows(AssistantConnection::class) + $this->rows(AssistantAuthorizationRequest::class));
    }

    public function test_each_user_has_their_own_hosts_beside_the_built_in_and_loopback_ones(): void
    {
        $hosts = $this->allowedHosts();
        $other = $this->createUser('other');
        foreach (['claude.ai', 'localhost:5000', '127.0.0.1', '[::1]:80'] as $host) {
            self::assertTrue($hosts->isAllowed($this->user, $host));
            self::assertNull($hosts->add($this->user, $host));
        }
        $b = $hosts->add($this->user, 'b.example');
        $a = $hosts->add($this->user, 'a.example');

        self::assertSame([$a, $b], $hosts->of($this->user));
        self::assertNull($hosts->add($this->user, 'a.example'));
        self::assertFalse($hosts->isAllowed($this->user, 'a.example:8443'));
        self::assertFalse($hosts->isAllowed($other, 'a.example'));
        self::assertNull($hosts->remove($other, (string) $a->getId()));
        self::assertSame('a.example', $hosts->remove($this->user, (string) $a->getId()));
        self::assertFalse($hosts->isAllowed($this->user, 'a.example'));
        self::assertSame(1, $this->rows(AssistantAllowedHost::class));
    }

    private function connect(string $token, string $redirectUri = 'https://claude.ai/callback'): AssistantConnection
    {
        $connection = $this->connections()->create($this->user, $this->createRequest($redirectUri));
        $now = $this->clock->now();
        self::assertTrue($this->connections()->addCredential((string) $connection->getId(), CredentialType::Access, $token, $now->modify('+900 seconds')));
        self::assertTrue($this->connections()->addCredential((string) $connection->getId(), CredentialType::Refresh, 'refresh-' . $token, $now->modify('+1 day')));

        return $connection;
    }
}
