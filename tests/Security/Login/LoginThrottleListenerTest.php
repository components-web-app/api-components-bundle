<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Tests\Security\Login;

use Doctrine\ORM\EntityManager;
use PHPUnit\Framework\TestCase;
use Silverback\ApiComponentsBundle\Security\AttemptCounter;
use Silverback\ApiComponentsBundle\Security\ClientIpAddressResolver;
use Silverback\ApiComponentsBundle\Security\Login\LoginAttemptCounter;
use Silverback\ApiComponentsBundle\Security\Login\LoginThrottledException;
use Silverback\ApiComponentsBundle\Security\Login\LoginThrottleListener;
use Silverback\ApiComponentsBundle\Tests\Security\AttemptCounterDatabase;
use Symfony\Component\Clock\NativeClock;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Core\Authentication\Token\NullToken;
use Symfony\Component\Security\Core\Exception\BadCredentialsException;
use Symfony\Component\Security\Core\User\InMemoryUser;
use Symfony\Component\Security\Http\Authenticator\AuthenticatorInterface;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\UserBadge;
use Symfony\Component\Security\Http\Authenticator\Passport\Credentials\CustomCredentials;
use Symfony\Component\Security\Http\Authenticator\Passport\Credentials\PasswordCredentials;
use Symfony\Component\Security\Http\Authenticator\Passport\Passport;
use Symfony\Component\Security\Http\Event\CheckPassportEvent;
use Symfony\Component\Security\Http\Event\LoginFailureEvent;
use Symfony\Component\Security\Http\Event\LoginSuccessEvent;

final class LoginThrottleListenerTest extends TestCase
{
    private EntityManager $entityManager;
    private RequestStack $requests;
    private int $userLoads = 0;

    protected function setUp(): void
    {
        $this->entityManager = AttemptCounterDatabase::entityManager(['driver' => 'pdo_sqlite', 'memory' => true]);
        AttemptCounterDatabase::recreateSchema($this->entityManager, true);
        $this->requests = new RequestStack();
        $this->onNetwork('2001:db8:1:2::7');
    }

    public function test_the_sixth_wrong_password_for_one_username_from_one_network_in_fifteen_minutes_is_refused(): void
    {
        $listener = $this->listener();
        for ($attempt = 1; $attempt <= 5; ++$attempt) {
            $this->failedAttempt($listener, 'alice');
        }

        try {
            $listener->onCheckPassport($this->check('alice'));
            self::fail('The sixth attempt was not refused.');
        } catch (LoginThrottledException $exception) {
            self::assertGreaterThan(890, $exception->retryAfter);
            self::assertLessThanOrEqual(900, $exception->retryAfter);
        }
    }

    public function test_a_correct_password_gives_its_attempt_back(): void
    {
        $listener = $this->listener();
        for ($attempt = 1; $attempt <= 10; ++$attempt) {
            $passport = $this->passport('alice');
            $listener->onCheckPassport(new CheckPassportEvent($this->createStub(AuthenticatorInterface::class), $passport));
            $listener->onLoginSuccess($this->success($passport));
        }
        for ($attempt = 1; $attempt <= 5; ++$attempt) {
            $this->failedAttempt($listener, 'alice');
        }

        $this->expectException(LoginThrottledException::class);
        $listener->onCheckPassport($this->check('alice'));
    }

    public function test_the_username_is_counted_however_it_was_typed(): void
    {
        $listener = $this->listener();
        foreach (['alice', ' Alice', 'ALICE ', 'alice', 'Alice'] as $typed) {
            $this->failedAttempt($listener, $typed);
        }

        $this->expectException(LoginThrottledException::class);
        $listener->onCheckPassport($this->check('alice'));
    }

    public function test_the_user_is_never_loaded_so_an_unknown_username_is_counted_the_same(): void
    {
        $listener = $this->listener();
        for ($attempt = 1; $attempt <= 5; ++$attempt) {
            $this->failedAttempt($listener, 'nobody');
        }

        try {
            $listener->onCheckPassport($this->check('nobody'));
            self::fail('The sixth attempt was not refused.');
        } catch (LoginThrottledException) {
        }
        self::assertSame(0, $this->userLoads);
    }

    public function test_another_network_and_another_username_have_their_own_count(): void
    {
        $listener = $this->listener();
        for ($attempt = 1; $attempt <= 5; ++$attempt) {
            $this->failedAttempt($listener, 'alice');
        }

        $listener->onCheckPassport($this->check('bob'));
        $this->onNetwork('2001:db8:9:9::7');
        $listener->onCheckPassport($this->check('alice'));
        $this->addToAssertionCount(1);
    }

    public function test_addresses_in_one_slash_64_share_a_count(): void
    {
        $listener = $this->listener();
        for ($attempt = 1; $attempt <= 5; ++$attempt) {
            $this->onNetwork('2001:db8:1:2::' . dechex($attempt));
            $this->failedAttempt($listener, 'alice');
        }
        $this->onNetwork('2001:db8:1:2:ffff::1');

        $this->expectException(LoginThrottledException::class);
        $listener->onCheckPassport($this->check('alice'));
    }

    public function test_fifty_wrong_passwords_from_one_network_refuse_any_username_from_it(): void
    {
        $listener = $this->listener();
        for ($attempt = 1; $attempt <= 50; ++$attempt) {
            $this->failedAttempt($listener, 'user' . $attempt);
        }

        try {
            $listener->onCheckPassport($this->check('someone_new'));
            self::fail('The network was not refused.');
        } catch (LoginThrottledException) {
        }
        $this->onNetwork('192.0.2.1');
        $listener->onCheckPassport($this->check('someone_new'));
        $this->addToAssertionCount(1);
    }

    public function test_the_counter_holds_neither_a_username_nor_an_address(): void
    {
        $listener = $this->listener();
        $this->failedAttempt($listener, 'alice');

        $keys = (string) json_encode($this->entityManager->getConnection()->fetchAllAssociative('SELECT * FROM _acb_attempt_counter'));
        self::assertStringNotContainsString('alice', $keys);
        self::assertStringNotContainsString('20010db8', $keys);
        self::assertStringNotContainsString('2001:db8', $keys);
    }

    public function test_switched_off_it_counts_nothing(): void
    {
        $listener = $this->listener(enabled: false);
        for ($attempt = 1; $attempt <= 20; ++$attempt) {
            $this->failedAttempt($listener, 'alice');
        }

        self::assertSame([], $this->entityManager->getConnection()->fetchAllAssociative('SELECT * FROM _acb_attempt_counter'));
    }

    public function test_a_passport_without_a_password_is_not_counted(): void
    {
        $listener = $this->listener();
        $passport = new Passport(new UserBadge('alice', $this->loadUser(...)), new CustomCredentials(static fn (): bool => true, null));
        for ($attempt = 1; $attempt <= 10; ++$attempt) {
            $listener->onCheckPassport(new CheckPassportEvent($this->createStub(AuthenticatorInterface::class), $passport));
        }

        self::assertSame([], $this->entityManager->getConnection()->fetchAllAssociative('SELECT * FROM _acb_attempt_counter'));
    }

    private function listener(bool $enabled = true): LoginThrottleListener
    {
        $counter = new LoginAttemptCounter(new AttemptCounter(AttemptCounterDatabase::registry($this->entityManager), new NativeClock()));

        return new LoginThrottleListener($counter, new ClientIpAddressResolver(), $this->requests, bin2hex(random_bytes(16)), $enabled);
    }

    private function failedAttempt(LoginThrottleListener $listener, string $username): void
    {
        $passport = $this->passport($username);
        $listener->onCheckPassport(new CheckPassportEvent($this->createStub(AuthenticatorInterface::class), $passport));
        $listener->onLoginFailure(new LoginFailureEvent(new BadCredentialsException(), $this->createStub(AuthenticatorInterface::class), $this->requests->getMainRequest(), null, 'login', $passport));
    }

    private function check(string $username): CheckPassportEvent
    {
        return new CheckPassportEvent($this->createStub(AuthenticatorInterface::class), $this->passport($username));
    }

    private function success(Passport $passport): LoginSuccessEvent
    {
        return new LoginSuccessEvent($this->createStub(AuthenticatorInterface::class), $passport, new NullToken(), $this->requests->getMainRequest(), new Response(), 'login');
    }

    private function passport(string $username): Passport
    {
        return new Passport(new UserBadge($username, $this->loadUser(...)), new PasswordCredentials(bin2hex(random_bytes(6))));
    }

    private function loadUser(string $identifier): InMemoryUser
    {
        ++$this->userLoads;

        return new InMemoryUser($identifier, 'hash');
    }

    private function onNetwork(string $address): void
    {
        while (null !== $this->requests->pop()) {
        }
        $this->requests->push(Request::create('/login', 'POST', server: ['REMOTE_ADDR' => $address]));
    }
}
