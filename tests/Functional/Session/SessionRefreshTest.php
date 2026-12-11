<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Tests\Functional\Session;

use ApiPlatform\Test\Client;
use Lexik\Bundle\JWTAuthenticationBundle\Encoder\JWTEncoderInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Silverback\ApiComponentsBundle\Tests\Functional\FunctionalTestCase;
use Silverback\ApiComponentsBundle\Tests\Functional\TestBundle\Entity\User;
use Silverback\ApiComponentsBundle\Tests\Functional\User\UserTrait;
use Symfony\Component\BrowserKit\Cookie;

final class SessionRefreshTest extends FunctionalTestCase
{
    use UserTrait;

    private const string PASSWORD = 'a password';

    public function test_every_request_of_a_burst_carrying_one_expired_token_succeeds_writes_included_and_leaves_one_session(): void
    {
        $client = static::createClient();
        $user = self::createUser(['ROLE_USER'], password: self::PASSWORD);
        $expired = self::anHourLater(self::signIn($client));

        $statuses = [];
        for ($request = 0; $request < 4; ++$request) {
            $statuses[] = self::requestWith($client, $expired, 'GET', '/me');
            $statuses[] = self::requestWith($client, $expired, 'PATCH', self::iriOf($user), ['adminPreferences' => ['request' => $request]]);
        }

        self::assertSame(array_fill(0, 8, 200), $statuses);
        self::assertRefreshTokenCount(1);
    }

    public function test_a_logout_ends_that_session_only_and_another_device_stays_signed_in(): void
    {
        $client = static::createClient();
        self::createUser(['ROLE_USER'], password: self::PASSWORD);
        $laptop = self::signIn($client);
        $phone = self::signIn($client);

        self::assertSame(200, self::requestWith($client, $laptop, 'POST', '/logout'));

        self::assertSame(401, self::requestWith($client, self::anHourLater($laptop), 'GET', '/me'));
        self::assertSame(200, self::requestWith($client, self::anHourLater($phone), 'GET', '/me'));
    }

    public function test_a_login_that_rehashes_the_stored_password_keeps_every_session_and_a_real_password_change_still_ends_the_others(): void
    {
        $client = static::createClient();
        $user = self::createUser(['ROLE_USER'], password: self::PASSWORD);
        $phone = self::signIn($client);
        $outdated = password_hash(self::PASSWORD, \PASSWORD_BCRYPT, ['cost' => 5]);
        self::getEntityManager()->createQuery(\sprintf('UPDATE %s u SET u.password = :password', User::class))->execute(['password' => $outdated]);
        self::rebootKernel();

        $laptop = self::signIn($client);

        $rehashed = self::storedPassword();
        self::assertNotSame($outdated, $rehashed);
        self::assertSame(4, password_get_info($rehashed)['options']['cost']);
        self::assertTrue(password_verify(self::PASSWORD, $rehashed));
        self::assertSame(200, self::requestWith($client, self::anHourLater($phone), 'GET', '/me'));
        self::assertSame(200, self::requestWith($client, self::anHourLater($laptop), 'GET', '/me'));

        $tablet = self::signIn($client);
        self::assertSame($rehashed, self::storedPassword());

        self::assertSame(200, self::requestWith($client, $laptop, 'PATCH', self::iriOf($user), ['oldPassword' => self::PASSWORD, 'plainPassword' => 'another password']));
        foreach ([$phone, $tablet] as $token) {
            self::assertSame(401, self::requestWith($client, self::anHourLater($token), 'GET', '/me'));
        }
        self::assertSame(200, self::requestWith($client, self::anHourLater($laptop), 'GET', '/me'));
    }

    public function test_a_token_copied_before_a_logout_is_refused_after_the_user_signs_in_again(): void
    {
        $client = static::createClient();
        self::createUser(['ROLE_USER'], password: self::PASSWORD);
        $copied = self::signIn($client);
        self::requestWith($client, $copied, 'POST', '/logout');

        $new = self::signIn($client);

        self::assertSame(401, self::requestWith($client, self::anHourLater($copied), 'GET', '/me'));
        self::assertJwtCookieCleared();
        self::assertMercureCookieCleared();
        self::assertSame(200, self::requestWith($client, self::anHourLater($new), 'GET', '/me'));
    }

    /**
     * @param callable(User): mixed $change
     * @param callable(User): mixed $restore
     */
    #[DataProvider('changesThatEndEverySession')]
    public function test_every_device_is_signed_out_for_good_by_a_password_change_or_a_disabling(callable $change, callable $restore): void
    {
        $client = static::createClient();
        $user = self::createUser(['ROLE_USER'], password: self::PASSWORD);
        $devices = [self::signIn($client), self::signIn($client)];

        self::changeUser($user, $change);
        self::changeUser($user, $restore);
        $new = self::signIn($client);

        foreach ($devices as $device) {
            self::assertSame(401, self::requestWith($client, self::anHourLater($device), 'GET', '/me'));
        }
        self::assertSame(200, self::requestWith($client, self::anHourLater($new), 'GET', '/me'));
    }

    /**
     * @return iterable<string, array{callable(User): mixed, callable(User): mixed}>
     */
    public static function changesThatEndEverySession(): iterable
    {
        yield 'a password change' => [
            static fn (User $user) => $user->setPassword(self::hashToken($user, 'another password')),
            static fn (User $user) => $user->setPassword(self::hashToken($user, self::PASSWORD)),
        ];
        yield 'a disabling, then enabled again' => [
            static fn (User $user) => $user->setEnabled(false),
            static fn (User $user) => $user->setEnabled(true),
        ];
    }

    #[DataProvider('sessionClaimsThatAreNotTheUsersOwn')]
    public function test_a_signed_expired_token_is_refused_unless_it_names_a_live_session_of_its_own_user(string $claim): void
    {
        $client = static::createClient();
        $user = self::createUser(['ROLE_USER'], password: self::PASSWORD);
        $admin = self::createUser(['ROLE_ADMIN'], 'admin', 'admin@example.com');
        self::createRefreshToken($admin);
        $own = self::signIn($client);
        $sid = match ($claim) {
            'missing' => null,
            'another users' => self::sessionIdOf($admin),
            'altered' => strrev(self::claims($own)['sid']),
            'empty' => '',
            'a list' => [self::claims($own)['sid']],
            'true' => true,
        };
        $expiries = self::sessionExpiries();

        self::assertSame(401, self::requestWith($client, self::anHourLater($own, ['sid' => $sid]), 'GET', '/me'));

        self::assertJwtCookieCleared();
        self::assertSame($expiries, self::sessionExpiries());
        self::assertSame(200, self::requestWith($client, self::anHourLater($own), 'GET', '/me'));
        self::assertRefreshTokenExpired($user, false);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function sessionClaimsThatAreNotTheUsersOwn(): iterable
    {
        yield 'no session, as in a token issued before sessions' => ['missing'];
        yield 'another user\'s live session' => ['another users'];
        yield 'an altered session id' => ['altered'];
        yield 'an empty session id' => ['empty'];
        yield 'a list holding the session id' => ['a list'];
        yield 'true' => ['true'];
    }

    public function test_the_token_of_a_deleted_user_never_becomes_the_user_whose_email_address_was_its_username(): void
    {
        $client = static::createClient();
        $impostor = self::createUser(['ROLE_USER'], 'admin@example.com', 'impostor@example.com', self::PASSWORD);
        $token = self::signIn($client, 'impostor@example.com');
        $manager = self::getEntityManager();
        $manager->remove($manager->find(User::class, $impostor->getId()));
        $manager->flush();
        self::rebootKernel();
        $admin = self::createUser(['ROLE_ADMIN'], 'admin', 'admin@example.com');
        self::createRefreshToken($admin);

        self::assertSame(401, self::requestWith($client, self::anHourLater($token), 'GET', '/me'));
    }

    public function test_a_logout_with_a_token_that_has_no_session_clears_the_cookies_and_ends_no_session(): void
    {
        $client = static::createClient();
        self::createUser(['ROLE_USER'], password: self::PASSWORD);
        $token = self::signIn($client);
        $expiries = self::sessionExpiries();

        self::assertSame(200, self::requestWith($client, self::encode(['sid' => null] + self::claims($token)), 'POST', '/logout'));

        self::assertJwtCookieCleared();
        self::assertMercureCookieCleared();
        self::assertSame($expiries, self::sessionExpiries());
    }

    public function test_a_bearer_client_that_keeps_sending_its_expired_token_is_refreshed_every_time_until_its_session_ends(): void
    {
        $client = static::createClient();
        $user = self::createUser(['ROLE_USER'], password: self::PASSWORD);
        $expired = self::anHourLater(self::signIn($client));
        $client->getKernelBrowser()->getCookieJar()->clear();
        $headers = ['authorization' => 'Bearer ' . $expired];

        $statuses = [];
        foreach (['+1 hour', '+1 hour', '-1 second'] as $sessionEnd) {
            self::endSessionsIn($user, $sessionEnd);
            $client->getKernelBrowser()->getCookieJar()->clear();
            $statuses[] = self::requestJsonLd($client, 'GET', '/me', null, $headers)->getStatusCode();
        }

        self::assertSame([200, 200, 401], $statuses);
    }

    private static function signIn(Client $client, string $identifier = 'new_user'): string
    {
        $client->getKernelBrowser()->getCookieJar()->clear();
        self::requestJsonLd($client, 'POST', '/login', ['username' => $identifier, 'password' => self::PASSWORD]);
        self::assertResponseStatusCodeSame(204);

        return (string) self::responseCookie('api_components')->getValue();
    }

    /**
     * @param array<string, mixed>|null $body
     */
    private static function requestWith(Client $client, string $token, string $method, string $url, ?array $body = null): int
    {
        $cookies = $client->getKernelBrowser()->getCookieJar();
        $cookies->clear();
        $cookies->set(new Cookie('api_components', $token));

        return self::requestJsonLd($client, $method, $url, $body)->getStatusCode();
    }

    /**
     * @param array<string, mixed> $changes
     */
    private static function anHourLater(string $token, array $changes = []): string
    {
        return self::encode($changes + ['iat' => time() - 3601, 'exp' => time() - 1] + self::claims($token));
    }

    /**
     * @param array<string, mixed> $claims
     */
    private static function encode(array $claims): string
    {
        return self::getContainer()->get(JWTEncoderInterface::class)->encode(array_filter($claims, static fn (mixed $value): bool => null !== $value));
    }

    /**
     * @return array<string, mixed>
     */
    private static function claims(string $token): array
    {
        return json_decode((string) base64_decode(strtr(explode('.', $token)[1], '-_', '+/'), true), true, 512, \JSON_THROW_ON_ERROR);
    }

    private static function storedPassword(): string
    {
        return self::getEntityManager()->createQuery(\sprintf('SELECT u.password FROM %s u', User::class))->getSingleScalarResult();
    }

    private static function endSessionsIn(User $user, string $expiresAt): void
    {
        foreach (self::refreshTokensOf($user) as $session) {
            $session->setExpiresAt(new \DateTimeImmutable($expiresAt));
        }
        self::getEntityManager()->flush();
        self::rebootKernel();
    }

    /**
     * @return array<string, string>
     */
    private static function sessionExpiries(): array
    {
        $expiries = [];
        foreach (self::refreshTokensOf() as $session) {
            $expiries[(string) $session->getSessionId()] = $session->getExpiresAt()->format(\DATE_ATOM);
        }
        ksort($expiries);

        return $expiries;
    }
}
