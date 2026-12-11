<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Tests\Security;

use Lexik\Bundle\JWTAuthenticationBundle\Encoder\LcobucciJWTEncoder;
use Lexik\Bundle\JWTAuthenticationBundle\Exception\JWTDecodeFailureException;
use Lexik\Bundle\JWTAuthenticationBundle\Services\JWSProvider\LcobucciJWSProvider;
use Lexik\Bundle\JWTAuthenticationBundle\Services\JWTManager as LexikJWTManager;
use Lexik\Bundle\JWTAuthenticationBundle\Services\KeyLoader\KeyLoaderInterface;
use Lexik\Bundle\JWTAuthenticationBundle\Services\KeyLoader\RawKeyLoader;
use Monolog\Handler\TestHandler;
use Monolog\Level;
use Monolog\Logger;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Silverback\ApiComponentsBundle\Event\JWTRefreshedEvent;
use Silverback\ApiComponentsBundle\RefreshToken\Storage\LiveSession;
use Silverback\ApiComponentsBundle\RefreshToken\Storage\RefreshTokenStorageInterface;
use Silverback\ApiComponentsBundle\Security\AccessTokenRefreshChecker;
use Silverback\ApiComponentsBundle\Security\JWTManager;
use Silverback\ApiComponentsBundle\Security\UserChecker;
use Silverback\ApiComponentsBundle\Tests\Functional\TestBundle\Entity\User;
use Silverback\ApiComponentsBundle\Tests\Security\Session\SessionDatabaseTrait;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\Security\Core\User\InMemoryUser;
use Symfony\Component\Security\Core\User\UserProviderInterface;

final class JWTManagerRefreshTest extends TestCase
{
    use ForgedTokenTrait;
    use SessionDatabaseTrait;

    private TestHandler $logs;

    private RawKeyLoader $keyLoader;

    /**
     * @var list<string>
     */
    private array $refreshed = [];

    protected function setUp(): void
    {
        $this->logs = new TestHandler();
        $this->keyLoader = new RawKeyLoader(bin2hex(random_bytes(32)));
    }

    #[DataProvider('forgeries')]
    public function test_a_forged_expired_token_is_invalid_and_touches_no_user_or_refresh_token(string $forgery): void
    {
        $keyLoader = new RawKeyLoader(self::newRsaPrivateKey(), null, '');
        $forged = self::forgeToken($forgery, self::expiredToken($keyLoader, 'RS256'), ['iat' => time() - 900, 'exp' => time() - 300, 'username' => 'admin'], $keyLoader->loadKey(KeyLoaderInterface::TYPE_PUBLIC));

        $exception = $this->refusal($this->managerThatMustNotRefresh($keyLoader, 'RS256', new AccessTokenRefreshChecker($keyLoader, 'RS256')), $forged);

        self::assertSame(JWTDecodeFailureException::INVALID_TOKEN, $exception->getReason());
        self::assertSame([], $this->refreshed);
        self::assertSame([], $this->logs->getRecords());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function forgeries(): iterable
    {
        foreach (['garbage signature', 'empty signature', 'alg none', 'alg none, empty signature', 'another key', 'altered payload', 'public key as HMAC secret'] as $forgery) {
            yield $forgery => [$forgery];
        }
    }

    public function test_an_unexpired_token_with_a_bad_signature_is_refused(): void
    {
        $keyLoader = new RawKeyLoader(self::newRsaPrivateKey(), null, '');
        $forged = self::forgeToken('garbage signature', self::expiredToken($keyLoader, 'RS256'), ['iat' => time() - 10, 'exp' => time() + 300, 'username' => 'admin'], '');

        $exception = $this->refusal($this->managerThatMustNotRefresh($keyLoader, 'RS256', new AccessTokenRefreshChecker($keyLoader, 'RS256')), $forged);

        self::assertSame(JWTDecodeFailureException::UNVERIFIED_TOKEN, $exception->getReason());
    }

    public function test_an_unsupported_configuration_rethrows_the_expired_exception_and_logs_the_reason_without_the_token(): void
    {
        $keyLoader = new RawKeyLoader(bin2hex(random_bytes(32)));
        $token = self::expiredToken($keyLoader, 'HS256');

        $exception = $this->refusal($this->managerThatMustNotRefresh($keyLoader, 'HS256', new AccessTokenRefreshChecker()), $token);

        self::assertSame(JWTDecodeFailureException::EXPIRED_TOKEN, $exception->getReason());
        self::assertSame('Expired JWT Token', $exception->getMessage());
        self::assertSame([], $this->refreshed);
        $records = $this->logs->getRecords();
        self::assertCount(1, $records);
        self::assertSame(Level::Error, $records[0]->level);
        self::assertSame('An expired access token was not refreshed: {reason}', $records[0]->message);
        self::assertSame(['reason'], array_keys($records[0]->context));
        self::assertStringStartsWith('Access tokens are refreshed only with the default', $records[0]->context['reason']);
    }

    public function test_an_unsupported_configuration_is_refused_with_no_logger(): void
    {
        $keyLoader = new RawKeyLoader(bin2hex(random_bytes(32)));
        $manager = new JWTManager(self::lexikManager($keyLoader, 'HS256'), new EventDispatcher(), $this->createStub(UserProviderInterface::class), $this->createStub(RefreshTokenStorageInterface::class), new AccessTokenRefreshChecker(), new UserChecker());

        self::assertSame(JWTDecodeFailureException::EXPIRED_TOKEN, $this->refusal($manager, self::expiredToken($keyLoader, 'HS256'))->getReason());
    }

    public function test_a_genuine_expired_token_is_refreshed(): void
    {
        $keyLoader = new RawKeyLoader(self::newRsaPrivateKey(), null, '');

        $this->assertRefreshed($keyLoader, 'RS256', self::expiredToken($keyLoader, 'RS256'));
    }

    public function test_a_genuine_expired_hmac_token_is_refreshed(): void
    {
        $keyLoader = new RawKeyLoader(bin2hex(random_bytes(32)));

        $this->assertRefreshed($keyLoader, 'HS256', self::expiredToken($keyLoader, 'HS256'));
    }

    public function test_a_genuine_expired_token_signed_with_the_pair_of_an_additional_public_key_is_refreshed(): void
    {
        $previous = new RawKeyLoader(self::newRsaPrivateKey(), null, '');
        $privateKey = self::newRsaPrivateKey();

        self::withKeyFiles(
            [$previous->loadKey(KeyLoaderInterface::TYPE_PUBLIC)],
            fn (array $files) => $this->assertRefreshed(new RawKeyLoader($privateKey, null, '', $files), 'RS256', self::expiredToken($previous, 'RS256')),
        );
    }

    #[DataProvider('claimsThatNameNoSession')]
    public function test_a_genuine_expired_token_that_names_no_session_is_expired_and_touches_no_user_or_session(mixed $session): void
    {
        $keyLoader = new RawKeyLoader(bin2hex(random_bytes(32)));

        $exception = $this->refusal($this->managerThatMustNotRefresh($keyLoader, 'HS256', new AccessTokenRefreshChecker($keyLoader, 'HS256')), self::expiredToken($keyLoader, 'HS256', $session));

        self::assertSame(JWTDecodeFailureException::EXPIRED_TOKEN, $exception->getReason());
        self::assertSame([], $this->refreshed);
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function claimsThatNameNoSession(): iterable
    {
        yield 'null' => [null];
        yield 'a number' => [1];
        yield 'a list' => [['session']];
    }

    public function test_a_session_ended_while_its_token_is_being_refreshed_stays_ended(): void
    {
        $this->setUpSessionDatabase();
        $user = $this->persistUser();
        $this->storage->create($user, 'session');

        $exception = $this->refusal($this->managerOfUser($user, fn () => $this->storage->expire($user, 'session')), self::expiredToken($this->keyLoader, 'HS256'));

        self::assertSame(JWTDecodeFailureException::INVALID_TOKEN, $exception->getReason());
        self::assertTrue($this->sessions()['session']['expired']);
        self::assertSame([], $this->refreshed);
    }

    public function test_a_token_refreshed_again_while_it_is_being_refreshed_succeeds_both_times_with_one_session(): void
    {
        $this->setUpSessionDatabase();
        $user = $this->persistUser();
        $this->storage->create($user, 'session');
        $token = self::expiredToken($this->keyLoader, 'HS256');
        $parallel = $this->managerOfUser($user, static fn () => null);

        $payload = $this->managerOfUser($user, static fn () => $parallel->parse($token))->parse($token);

        self::assertSame('session', $payload['sid']);
        self::assertCount(2, $this->refreshed);
        self::assertSame(['session' => false], array_map(static fn (array $session): bool => $session['expired'], $this->sessions()));
    }

    public function test_with_no_expiration_allowed_a_token_without_one_is_accepted_and_an_expired_one_is_still_not_refreshed(): void
    {
        $keyLoader = new RawKeyLoader(bin2hex(random_bytes(32)));
        $manager = $this->managerThatMustNotRefresh($keyLoader, 'HS256', new AccessTokenRefreshChecker($keyLoader, 'HS256'), true);
        $endless = (new LcobucciJWSProvider($keyLoader, 'HS256', null, 0, true))->create(['username' => 'user'])->getToken();

        self::assertSame('user', $manager->parse($endless)['username']);
        self::assertSame(JWTDecodeFailureException::UNVERIFIED_TOKEN, $this->refusal($manager, self::expiredToken($keyLoader, 'HS256'))->getReason());
    }

    /**
     * @param \Closure(): mixed $beforeExtending
     */
    private function managerOfUser(User $user, \Closure $beforeExtending): JWTManager
    {
        $userProvider = $this->createStub(UserProviderInterface::class);
        $userProvider->method('loadUserByIdentifier')->willReturn($user);
        $storage = $this->createStub(RefreshTokenStorageInterface::class);
        $storage->method('findLive')->willReturnCallback($this->storage->findLive(...));
        $storage->method('extend')->willReturnCallback(function (User $user, string $sessionId) use ($beforeExtending): bool {
            $beforeExtending();

            return $this->storage->extend($user, $sessionId);
        });

        return $this->manager($this->keyLoader, 'HS256', new AccessTokenRefreshChecker($this->keyLoader, 'HS256'), $userProvider, $storage);
    }

    private function assertRefreshed(KeyLoaderInterface $keyLoader, string $algorithm, string $token): void
    {
        $storage = $this->createMock(RefreshTokenStorageInterface::class);
        $storage->expects(self::once())->method('findLive')->with(self::isInstanceOf(InMemoryUser::class), 'session')->willReturn(new LiveSession());
        $storage->expects(self::once())->method('extend')->with(self::isInstanceOf(InMemoryUser::class), 'session')->willReturn(true);
        $storage->expects(self::never())->method('create');

        $payload = $this->manager($keyLoader, $algorithm, new AccessTokenRefreshChecker($keyLoader, $algorithm), $this->userProvider(), $storage)->parse($token);

        self::assertSame('user', $payload['username']);
        self::assertSame('session', $payload['sid']);
        self::assertGreaterThan(time(), $payload['exp']);
        self::assertCount(1, $this->refreshed);
        self::assertNotSame($token, $this->refreshed[0]);
    }

    private function managerThatMustNotRefresh(KeyLoaderInterface $keyLoader, string $algorithm, AccessTokenRefreshChecker $checker, bool $allowNoExpiration = false): JWTManager
    {
        $userProvider = $this->createMock(UserProviderInterface::class);
        $userProvider->expects(self::never())->method(self::anything());
        $storage = $this->createMock(RefreshTokenStorageInterface::class);
        $storage->expects(self::never())->method(self::anything());

        return $this->manager($keyLoader, $algorithm, $checker, $userProvider, $storage, $allowNoExpiration);
    }

    private function manager(KeyLoaderInterface $keyLoader, string $algorithm, AccessTokenRefreshChecker $checker, UserProviderInterface $userProvider, RefreshTokenStorageInterface $storage, bool $allowNoExpiration = false): JWTManager
    {
        $dispatcher = new EventDispatcher();
        $dispatcher->addListener(JWTRefreshedEvent::class, function (JWTRefreshedEvent $event): void {
            $this->refreshed[] = $event->getToken();
        });

        return new JWTManager(self::lexikManager($keyLoader, $algorithm, $allowNoExpiration), $dispatcher, $userProvider, $storage, $checker, new UserChecker(), new Logger('test', [$this->logs]));
    }

    private function userProvider(): UserProviderInterface
    {
        $userProvider = $this->createStub(UserProviderInterface::class);
        $userProvider->method('loadUserByIdentifier')->willReturnCallback(static fn (string $identifier): InMemoryUser => new InMemoryUser($identifier, null));

        return $userProvider;
    }

    private function refusal(JWTManager $manager, string $token): JWTDecodeFailureException
    {
        try {
            $manager->parse($token);
        } catch (JWTDecodeFailureException $exception) {
            return $exception;
        }

        self::fail('The token was accepted.');
    }

    private static function lexikManager(KeyLoaderInterface $keyLoader, string $algorithm, bool $allowNoExpiration = false): LexikJWTManager
    {
        return new LexikJWTManager(new LcobucciJWTEncoder(new LcobucciJWSProvider($keyLoader, $algorithm, 3600, 0, $allowNoExpiration)), new EventDispatcher(), 'username');
    }

    private static function expiredToken(KeyLoaderInterface $keyLoader, string $algorithm, mixed $session = 'session'): string
    {
        return (new LcobucciJWSProvider($keyLoader, $algorithm, null, 0))->create(['iat' => time() - 900, 'exp' => time() - 300, 'username' => 'user', 'sid' => $session])->getToken();
    }
}
