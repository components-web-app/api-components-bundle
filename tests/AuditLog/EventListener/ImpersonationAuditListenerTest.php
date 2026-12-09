<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Tests\AuditLog\EventListener;

use ApiPlatform\Metadata\IriConverterInterface;
use PHPUnit\Framework\TestCase;
use Silverback\ApiComponentsBundle\AuditLog\AuditLog;
use Silverback\ApiComponentsBundle\AuditLog\EventListener\ImpersonationAuditListener;
use Silverback\ApiComponentsBundle\Security\ClientIpAddressResolver;
use Silverback\ApiComponentsBundle\Tests\AuditLog\AuditLogDatabaseTrait;
use Silverback\ApiComponentsBundle\Tests\Functional\TestBundle\Entity\User;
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
        $this->listener = new ImpersonationAuditListener(new AuditLog($this->writer(), $this->tokens, $requests, new ClientIpAddressResolver(), $iriConverter, bin2hex(random_bytes(16))), $this->tokens);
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
     * @return list<list<mixed>>
     */
    private function summary(): array
    {
        return array_map(static fn (array $row): array => [$row['event'], $row['actor_username'], $row['target_iri'], $row['target_label'], $row['impersonator_username'], $row['source']], $this->rows());
    }
}
