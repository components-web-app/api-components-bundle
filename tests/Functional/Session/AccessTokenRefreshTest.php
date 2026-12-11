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
use Lexik\Bundle\JWTAuthenticationBundle\Event\JWTDecodedEvent;
use Lexik\Bundle\JWTAuthenticationBundle\Events;
use PHPUnit\Framework\Attributes\DataProvider;
use Silverback\ApiComponentsBundle\Security\Session\IdleTimeout;
use Silverback\ApiComponentsBundle\Tests\Functional\FunctionalTestCase;
use Silverback\ApiComponentsBundle\Tests\Functional\TestBundle\Entity\RefreshToken;
use Silverback\ApiComponentsBundle\Tests\Functional\TestBundle\Entity\User;
use Silverback\ApiComponentsBundle\Tests\Functional\User\UserTrait;
use Silverback\ApiComponentsBundle\Tests\Security\ForgedTokenTrait;
use Symfony\Component\BrowserKit\Cookie;

final class AccessTokenRefreshTest extends FunctionalTestCase
{
    use ForgedTokenTrait;
    use UserTrait;

    #[DataProvider('forgedExpiredAccessTokens')]
    public function test_a_forged_expired_access_token_is_refused_while_the_user_it_names_has_a_live_refresh_token(string $forgery): void
    {
        $client = static::createClient();
        $admin = self::createUser(['ROLE_ADMIN'], 'admin', 'admin@example.com');
        self::createRefreshToken($admin, '+1 hour');
        $refreshTokens = self::refreshTokenStates();
        self::setJwtCookie($client, self::forgedAccessToken($forgery, $admin, time() - 300));

        $response = self::requestJsonLd($client, 'GET', '/me');

        self::assertResponseStatusCodeSame(401);
        self::assertSame(['code' => 401, 'message' => 'Invalid JWT Token'], $response->toArray(false));
        self::assertJwtCookieCleared();
        self::assertMercureCookieCleared();
        self::assertSame($refreshTokens, self::refreshTokenStates());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function forgedExpiredAccessTokens(): iterable
    {
        yield 'a garbage signature' => ['garbage signature'];
        yield 'an empty signature' => ['empty signature'];
        yield 'alg none with a garbage signature' => ['alg none'];
        yield 'alg none with an empty signature' => ['alg none, empty signature'];
        yield 'signed by another key' => ['another key'];
        yield 'an altered payload with its old signature' => ['altered payload'];
        yield 'HS256 with the public key as the secret' => ['public key as HMAC secret'];
    }

    public function test_an_unexpired_access_token_with_a_bad_signature_is_refused(): void
    {
        $client = static::createClient();
        $admin = self::createUser(['ROLE_ADMIN'], 'admin', 'admin@example.com');
        self::createRefreshToken($admin, '+1 hour');
        $refreshTokens = self::refreshTokenStates();
        self::setJwtCookie($client, self::forgedAccessToken('garbage signature', $admin, time() + 300));

        $response = self::requestJsonLd($client, 'GET', '/me');

        self::assertResponseStatusCodeSame(401);
        self::assertSame(['code' => 401, 'message' => 'Invalid JWT Token'], $response->toArray(false));
        self::assertJwtCookieCleared();
        self::assertMercureCookieCleared();
        self::assertSame($refreshTokens, self::refreshTokenStates());
    }

    /**
     * @param callable(User): mixed $refuse
     */
    #[DataProvider('usersWhoMayNotLogIn')]
    public function test_a_user_who_may_not_log_in_is_not_refreshed_while_they_have_a_live_refresh_token(callable $refuse): void
    {
        $client = static::createClient();
        $user = self::createUser(['ROLE_USER']);
        self::changeUser($user, $refuse);
        self::createRefreshToken($user, '+1 hour');
        $refreshTokens = self::refreshTokenStates();
        self::setExpiredJwtCookie($client, $user);

        $response = self::requestJsonLd($client, 'GET', '/me');

        self::assertResponseStatusCodeSame(401);
        self::assertSame(IdleTimeout::REVOKED_REASON, $response->toArray(false)['reason']);
        self::assertJwtCookieCleared();
        self::assertMercureCookieCleared();
        self::assertSame($refreshTokens, self::refreshTokenStates());
    }

    /**
     * @return iterable<string, array{callable(User): mixed}>
     */
    public static function usersWhoMayNotLogIn(): iterable
    {
        yield 'a disabled user' => [static fn (User $user) => $user->setEnabled(false)];
        yield 'an unverified user with deny_unverified_login' => [static fn (User $user) => $user->setEmailAddressVerified(false)];
    }

    public function test_a_refreshed_access_token_that_a_listener_rejects_is_not_sent(): void
    {
        $client = static::createClient();
        $user = self::createUser(['ROLE_USER']);
        self::createRefreshToken($user, '+1 hour');
        self::setExpiredJwtCookie($client, $user);
        self::getContainer()->get('event_dispatcher')->addListener(Events::JWT_DECODED, static fn (JWTDecodedEvent $event) => $event->markAsInvalid());

        self::requestJsonLd($client, 'GET', '/_/routes');

        self::assertResponseStatusCodeSame(401);
        self::assertJwtCookieCleared();
        self::assertMercureCookieCleared();
    }

    private static function setJwtCookie(Client $client, string $token): void
    {
        $client->getKernelBrowser()->getCookieJar()->set(new Cookie('api_components', $token));
    }

    private static function forgedAccessToken(string $forgery, User $user, int $expiresAt): string
    {
        $publicKey = file_get_contents(__DIR__ . '/../app/config/jwt/public.pem');
        \assert(\is_string($publicKey));
        $claims = ['iat' => $expiresAt - 600, 'exp' => $expiresAt];
        $genuine = self::getContainer()->get(JWTEncoderInterface::class)->encode($claims + ['username' => 'new_user']);
        self::rebootKernel();

        return self::forgeToken($forgery, $genuine, $claims + ['username' => $user->getUsername(), 'sid' => self::sessionIdOf($user), 'roles' => ['ROLE_ADMIN']], $publicKey);
    }

    /**
     * @return list<array{string, string}>
     */
    private static function refreshTokenStates(): array
    {
        return array_map(static fn (RefreshToken $token): array => [(string) $token->getId(), $token->getExpiresAt()->format(\DATE_ATOM)], self::refreshTokensOf());
    }
}
