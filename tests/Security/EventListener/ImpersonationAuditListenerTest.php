<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Tests\Security\EventListener;

use ApiPlatform\Metadata\IriConverterInterface;
use PHPUnit\Framework\TestCase;
use Silverback\ApiComponentsBundle\Helper\AuditLog\AuditLog;
use Silverback\ApiComponentsBundle\Security\AttemptCounter;
use Silverback\ApiComponentsBundle\Security\ClientIpAddressResolver;
use Silverback\ApiComponentsBundle\Security\EventListener\ImpersonationAuditListener;
use Silverback\ApiComponentsBundle\Tests\Functional\TestBundle\Entity\User;
use Silverback\ApiComponentsBundle\Tests\Helper\AuditLog\AuditLogDatabaseTrait;
use Silverback\ApiComponentsBundle\Tests\Security\AttemptCounterDatabase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorage;
use Symfony\Component\Security\Core\Authentication\Token\SwitchUserToken;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Http\Event\SwitchUserEvent;

final class ImpersonationAuditListenerTest extends TestCase
{
    use AuditLogDatabaseTrait;

    private TokenStorage $tokens;
    private AuditLog $auditLog;
    private MockClock $clock;
    private AttemptCounter $counter;
    private ImpersonationAuditListener $listener;
    private User $admin;
    private User $alice;

    protected function setUp(): void
    {
        $this->setUpAuditLogDatabase();
        $this->tokens = new TokenStorage();
        $requests = new RequestStack();
        $requests->push(Request::create('/'));
        $iriConverter = $this->createStub(IriConverterInterface::class);
        $iriConverter->method('getIriFromResource')->willReturnCallback(static fn (User $user): string => '/users/' . $user->getUsername());
        $this->auditLog = new AuditLog($this->writer(), $this->tokens, $requests, new ClientIpAddressResolver(), $iriConverter, bin2hex(random_bytes(16)));
        $this->clock = new MockClock('2026-12-01 12:00:00');
        $entityManager = AttemptCounterDatabase::entityManager(['driver' => 'pdo_sqlite', 'memory' => true]);
        AttemptCounterDatabase::recreateSchema($entityManager, true);
        $this->counter = new AttemptCounter(AttemptCounterDatabase::registry($entityManager), $this->clock);
        $this->listener = new ImpersonationAuditListener($this->auditLog, $this->tokens, $this->counter, '10');
        $this->admin = new User();
        $this->admin->setUsername('admin');
        $this->alice = new User();
        $this->alice->setUsername('alice');
    }

    public function test_switching_to_a_user_records_the_admin_starting_to_act_as_them(): void
    {
        $original = new UsernamePasswordToken($this->admin, 'main', ['ROLE_SUPER_ADMIN']);
        $this->tokens->setToken($original);

        $this->listener->onSwitchUser(new SwitchUserEvent(Request::create('/'), $this->alice, new SwitchUserToken($this->alice, 'main', ['ROLE_USER'], $original)));

        self::assertSame([['impersonation_started', 'admin', '/users/alice', 'alice', null, 'user']], $this->summary());
    }

    public function test_switching_again_in_one_session_records_nothing_more_until_the_counter_forgets_it(): void
    {
        $this->switchTo($this->alice, ['sid' => 'session-1']);
        $this->switchTo($this->alice, ['sid' => 'session-1']);
        $this->clock->sleep(AttemptCounter::KEEP_SECONDS - 1);
        $this->switchTo($this->alice, ['sid' => 'session-1']);
        $this->switchTo($this->alice, ['sid' => 'session-2']);
        $bob = new User();
        $bob->setUsername('bob');
        $this->switchTo($bob, ['sid' => 'session-1']);
        $this->clock->sleep(1);
        $this->switchTo($this->alice, ['sid' => 'session-1']);

        self::assertSame(['alice', 'alice', 'bob', 'alice'], array_column($this->rows(), 'target_label'));
    }

    public function test_switching_with_no_session_records_once_in_the_window(): void
    {
        $this->switchTo($this->alice, []);
        $this->switchTo($this->alice, ['sid' => '']);
        $this->clock->sleep(599);
        $this->switchTo($this->alice, []);
        $this->clock->sleep(1);
        $this->switchTo($this->alice, []);

        self::assertSame(['alice', 'alice'], array_column($this->rows(), 'target_label'));
    }

    public function test_a_counter_that_cannot_count_records_every_switch(): void
    {
        $entityManager = AttemptCounterDatabase::entityManager(['driver' => 'pdo_sqlite', 'memory' => true]);
        $this->listener = new ImpersonationAuditListener($this->auditLog, $this->tokens, new AttemptCounter(AttemptCounterDatabase::registry($entityManager), $this->clock));

        $this->switchTo($this->alice, ['sid' => 'session-1']);
        $this->switchTo($this->alice, ['sid' => 'session-1']);

        self::assertSame(['alice', 'alice'], array_column($this->rows(), 'target_label'));
    }

    public function test_switching_back_records_the_admin_ending_acting_as_the_user(): void
    {
        $original = new UsernamePasswordToken($this->admin, 'main', ['ROLE_SUPER_ADMIN']);
        $this->tokens->setToken(new SwitchUserToken($this->alice, 'main', ['ROLE_USER'], $original));

        $this->listener->onSwitchUser(new SwitchUserEvent(Request::create('/'), $this->admin, $original));

        self::assertSame([['impersonation_ended', 'admin', '/users/alice', 'alice', null, 'user']], $this->summary());
    }

    public function test_a_switch_back_with_no_token_given_names_the_original_user(): void
    {
        $this->tokens->setToken(new SwitchUserToken($this->alice, 'main', ['ROLE_USER'], new UsernamePasswordToken($this->admin, 'main', ['ROLE_SUPER_ADMIN'])));

        $this->listener->onSwitchUser(new SwitchUserEvent(Request::create('/'), $this->admin));

        self::assertSame([['impersonation_ended', 'admin', '/users/alice', 'alice', null, 'user']], $this->summary());
    }

    public function test_a_switch_event_while_not_impersonating_records_nothing(): void
    {
        $this->tokens->setToken(new UsernamePasswordToken($this->admin, 'main', ['ROLE_SUPER_ADMIN']));

        $this->listener->onSwitchUser(new SwitchUserEvent(Request::create('/'), $this->admin, new UsernamePasswordToken($this->admin, 'main', ['ROLE_SUPER_ADMIN'])));

        self::assertSame([], $this->rows());
    }

    /**
     * @param array<string, mixed> $attributes
     */
    private function switchTo(User $target, array $attributes): void
    {
        $original = new UsernamePasswordToken($this->admin, 'main', ['ROLE_SUPER_ADMIN']);
        $original->setAttributes($attributes);
        $this->listener->onSwitchUser(new SwitchUserEvent(Request::create('/'), $target, new SwitchUserToken($target, 'main', ['ROLE_USER'], $original)));
    }

    /**
     * @return list<list<mixed>>
     */
    private function summary(): array
    {
        return array_map(static fn (array $row): array => [$row['event'], $row['actor_username'], $row['target_iri'], $row['target_label'], $row['impersonator_username'], $row['source']], $this->rows());
    }
}
