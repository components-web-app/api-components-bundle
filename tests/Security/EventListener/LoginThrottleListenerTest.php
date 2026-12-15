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

use Doctrine\ORM\EntityManager;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Silverback\ApiComponentsBundle\Exception\LoginThrottledException;
use Silverback\ApiComponentsBundle\Helper\Login\LoginAttemptCounter;
use Silverback\ApiComponentsBundle\Security\AttemptCounter;
use Silverback\ApiComponentsBundle\Security\ClientIpAddressResolver;
use Silverback\ApiComponentsBundle\Security\EventListener\LoginThrottleListener;
use Silverback\ApiComponentsBundle\Tests\Security\AttemptCounterDatabase;
use Symfony\Component\Clock\NativeClock;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Core\Authentication\Token\NullToken;
use Symfony\Component\Security\Core\Exception\BadCredentialsException;
use Symfony\Component\Security\Core\Exception\UserNotFoundException;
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
            $this->checkFully($listener, $this->passport('alice'));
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
            $this->checkFully($listener, $passport);
            $listener->onLoginSuccess($this->success($passport));
        }
        for ($attempt = 1; $attempt <= 5; ++$attempt) {
            $this->failedAttempt($listener, 'alice');
        }

        $this->expectException(LoginThrottledException::class);
        $this->checkFully($listener, $this->passport('alice'));
    }

    public function test_the_username_is_counted_however_it_was_typed(): void
    {
        $listener = $this->listener();
        foreach (['alice', ' Alice', 'ALICE ', 'alice', 'Alice'] as $typed) {
            $this->failedAttempt($listener, $typed);
        }

        $this->expectException(LoginThrottledException::class);
        $this->checkFully($listener, $this->passport('alice'));
    }

    public function test_an_unknown_username_is_counted_the_same_as_a_known_one(): void
    {
        $listener = $this->listener();
        for ($attempt = 1; $attempt <= 5; ++$attempt) {
            $this->failedAttempt($listener, 'nobody');
        }

        $this->expectException(LoginThrottledException::class);
        $this->checkFully($listener, $this->passport('nobody'));
    }

    public function test_every_name_that_loads_one_user_shares_its_count(): void
    {
        $listener = $this->listener();
        foreach (['alice@example.com', 'alice', 'Alice@Example.com', 'alice', 'ALICE@EXAMPLE.COM'] as $typed) {
            $this->failedAttempt($listener, $typed);
        }

        $this->expectException(LoginThrottledException::class);
        $this->checkFully($listener, $this->passport('alice'));
    }

    public function test_a_site_sets_its_own_limits(): void
    {
        $listener = $this->listener(userLimit: 2, networkLimit: 3);
        $this->failedAttempt($listener, 'alice');
        $this->failedAttempt($listener, 'alice');
        try {
            $this->checkFully($listener, $this->passport('alice'));
            self::fail('The third attempt for one user was not refused.');
        } catch (LoginThrottledException) {
        }
        $this->failedAttempt($listener, 'bob');

        $this->expectException(LoginThrottledException::class);
        $this->checkFully($listener, $this->passport('carol'));
    }

    public function test_inside_a_transaction_it_logs_an_error_and_lets_the_sign_in_through(): void
    {
        $logged = [];
        $listener = $this->listener(logged: $logged);
        $this->entityManager->getConnection()->beginTransaction();
        for ($attempt = 1; $attempt <= 10; ++$attempt) {
            $this->failedAttempt($listener, 'alice');
        }
        $this->entityManager->getConnection()->rollBack();

        self::assertSame('error', $logged[0][0]);
        self::assertSame(['exception' => \LogicException::class], $logged[0][2]);
    }

    public function test_a_refund_inside_a_transaction_is_logged_and_does_not_fail_the_sign_in(): void
    {
        $logged = [];
        $listener = $this->listener(logged: $logged);
        $passport = $this->passport('alice');
        $this->checkFully($listener, $passport);
        $this->entityManager->getConnection()->beginTransaction();

        $listener->onLoginSuccess($this->success($passport));

        $this->entityManager->getConnection()->rollBack();
        self::assertSame([['error', 'An attempt could not be given back ({exception}).', ['exception' => \LogicException::class]], ['error', 'An attempt could not be given back ({exception}).', ['exception' => \LogicException::class]]], $logged);
    }

    public function test_another_network_and_another_username_have_their_own_count(): void
    {
        $listener = $this->listener();
        for ($attempt = 1; $attempt <= 5; ++$attempt) {
            $this->failedAttempt($listener, 'alice');
        }

        $this->checkFully($listener, $this->passport('bob'));
        $this->onNetwork('2001:db8:9:9::7');
        $this->checkFully($listener, $this->passport('alice'));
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
        $this->checkFully($listener, $this->passport('alice'));
    }

    public function test_fifty_wrong_passwords_from_one_network_refuse_any_username_from_it(): void
    {
        $listener = $this->listener();
        for ($attempt = 1; $attempt <= 50; ++$attempt) {
            $this->failedAttempt($listener, 'user' . $attempt);
        }

        try {
            $this->checkFully($listener, $this->passport('someone_new'));
            self::fail('The network was not refused.');
        } catch (LoginThrottledException) {
        }
        $this->onNetwork('192.0.2.1');
        $this->checkFully($listener, $this->passport('someone_new'));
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
            $this->checkFully($listener, $passport);
        }

        self::assertSame([], $this->entityManager->getConnection()->fetchAllAssociative('SELECT * FROM _acb_attempt_counter'));
    }

    /**
     * @param list<array{string, string, array<string, mixed>}> $logged
     */
    private function listener(bool $enabled = true, int $userLimit = 5, int $networkLimit = 50, array &$logged = []): LoginThrottleListener
    {
        $logger = new class($logged) extends AbstractLogger {
            /** @param list<array{string, string, array<string, mixed>}> $logged */
            public function __construct(private array &$logged)
            {
            }

            public function log($level, \Stringable|string $message, array $context = []): void
            {
                $this->logged[] = [(string) $level, (string) $message, $context];
            }
        };
        $counter = new LoginAttemptCounter(new AttemptCounter(AttemptCounterDatabase::registry($this->entityManager), new NativeClock()), new NativeClock(), $logger);

        return new LoginThrottleListener($counter, new ClientIpAddressResolver(), $this->requests, bin2hex(random_bytes(16)), $enabled, $userLimit, $networkLimit);
    }

    private function checkFully(LoginThrottleListener $listener, Passport $passport): void
    {
        $event = new CheckPassportEvent($this->createStub(AuthenticatorInterface::class), $passport);
        $listener->onCheckPassport($event);
        $listener->onCheckPassportUser($event);
    }

    private function failedAttempt(LoginThrottleListener $listener, string $username): void
    {
        $passport = $this->passport($username);
        $this->checkFully($listener, $passport);
        $listener->onLoginFailure(new LoginFailureEvent(new BadCredentialsException(), $this->createStub(AuthenticatorInterface::class), $this->requests->getMainRequest(), null, 'login', $passport));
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
        $name = mb_strtolower(trim($identifier));
        if (\in_array($name, ['nobody', 'someone_new'], true) || str_starts_with($name, 'user')) {
            throw new UserNotFoundException();
        }

        return new InMemoryUser(str_replace('@example.com', '', $name), 'hash');
    }

    private function onNetwork(string $address): void
    {
        while (null !== $this->requests->pop()) {
        }
        $this->requests->push(Request::create('/login', 'POST', server: ['REMOTE_ADDR' => $address]));
    }
}
