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
use Silverback\ApiComponentsBundle\Entity\Core\AbstractRefreshToken;
use Silverback\ApiComponentsBundle\Tests\Functional\FunctionalTestCase;
use Silverback\ApiComponentsBundle\Tests\Functional\TestBundle\Doctrine\QueryCountingMiddleware;
use Silverback\ApiComponentsBundle\Tests\Functional\TestBundle\Entity\RefreshToken;
use Silverback\ApiComponentsBundle\Tests\Functional\User\UserTrait;
use Symfony\Component\BrowserKit\Cookie;
use Symfony\Contracts\HttpClient\ResponseInterface;

final class SessionEndsAtTest extends FunctionalTestCase
{
    use UserTrait;

    private const string PASSWORD = 'a password';

    public function test_me_says_when_the_session_reaches_its_maximum_age_in_utc_with_a_date_to_measure_it_against(): void
    {
        $client = static::createClient();
        self::createUser(['ROLE_USER'], password: self::PASSWORD);
        $token = self::signIn($client);

        $response = self::requestWith($client, $token, 'GET', '/me');

        self::assertResponseStatusCodeSame(200);
        self::assertSame(self::endOf($token), $response->toArray()['sessionEndsAt']);
        self::assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\+00:00$/', $response->toArray()['sessionEndsAt']);
        self::assertNotEmpty($response->getHeaders()['date'][0] ?? null);
    }

    public function test_a_user_reading_their_own_record_is_told_when_their_session_ends(): void
    {
        $client = static::createClient();
        $user = self::createUser(['ROLE_USER'], password: self::PASSWORD);
        $token = self::signIn($client);

        $response = self::requestWith($client, $token, 'GET', self::iriOf($user));

        self::assertResponseStatusCodeSame(200);
        self::assertSame(self::endOf($token), $response->toArray()['sessionEndsAt']);
    }

    public function test_the_session_end_is_null_with_no_maximum_age(): void
    {
        static::bootKernel(['bundleConfig' => ['user' => ['session_max_age_days' => null]]]);
        $client = static::createClient();
        self::createUser(['ROLE_USER'], password: self::PASSWORD);
        $token = self::signIn($client);

        $response = self::requestWith($client, $token, 'GET', '/me');

        self::assertResponseStatusCodeSame(200);
        self::assertArrayHasKey('sessionEndsAt', $response->toArray());
        self::assertNull($response->toArray()['sessionEndsAt']);
    }

    public function test_another_users_record_and_the_users_collection_never_carry_it(): void
    {
        $client = static::createClient();
        self::loginAsSuperAdmin($client);
        $other = self::createUserWithRole('other_user', self::generatedSecret(), 'ROLE_USER', 'other@example.com');

        self::requestJsonLd($client, 'GET', self::iriOf($other));
        self::assertResponseStatusCodeSame(200);
        self::assertJsonNodeNotExists('sessionEndsAt');

        $members = self::requestJsonLd($client, 'GET', '/users')->toArray()['member'];
        self::assertResponseStatusCodeSame(200);
        self::assertNotEmpty($members);
        foreach ($members as $member) {
            self::assertArrayNotHasKey('sessionEndsAt', $member);
        }
    }

    public function test_the_session_end_reads_the_session_only_once_for_the_request(): void
    {
        $client = static::createClient();
        self::createUser(['ROLE_USER'], password: self::PASSWORD);
        $token = self::signIn($client);
        QueryCountingMiddleware::reset();

        self::requestWith($client, $token, 'GET', '/me');

        self::assertResponseStatusCodeSame(200);
        self::assertCount(1, array_filter(QueryCountingMiddleware::queriesOnTable('_acb_refresh_token'), static fn (string $sql): bool => str_starts_with(ltrim($sql), 'SELECT')));
    }

    public function test_signing_in_again_starts_a_new_session_with_its_own_end_and_the_old_one_keeps_its_end(): void
    {
        $client = static::createClient();
        self::createUser(['ROLE_USER'], password: self::PASSWORD);
        $old = self::signIn($client);
        self::getEntityManager()->getConnection()->executeStatement('UPDATE _acb_refresh_token SET created_at = ? WHERE session_id = ?', [(new \DateTimeImmutable('-3 days'))->format('Y-m-d H:i:s'), self::claims($old)['sid']]);
        $oldEnd = self::endOf($old);

        $new = self::signIn($client);

        self::assertNotSame(self::claims($old)['sid'], self::claims($new)['sid']);
        self::assertSame(self::endOf($new), self::requestWith($client, $new, 'GET', '/me')->toArray()['sessionEndsAt']);
        self::assertNotSame($oldEnd, self::endOf($new));
        self::assertEqualsWithDelta(time() + 7 * 86400, (new \DateTimeImmutable(self::endOf($new)))->getTimestamp(), 60);
        self::assertSame($oldEnd, self::requestWith($client, $old, 'GET', '/me')->toArray()['sessionEndsAt']);
        self::assertResponseStatusCodeSame(200);
    }

    public function test_a_refresh_keeps_the_session_end(): void
    {
        $client = static::createClient();
        self::createUser(['ROLE_USER'], password: self::PASSWORD);
        $token = self::signIn($client);
        self::getEntityManager()->getConnection()->executeStatement('UPDATE _acb_refresh_token SET created_at = ? WHERE session_id = ?', [(new \DateTimeImmutable('-3 days'))->format('Y-m-d H:i:s'), self::claims($token)['sid']]);
        $end = self::endOf($token);
        $expired = self::encode(['iat' => time() - 3601, 'exp' => time() - 1] + self::claims($token));

        $response = self::requestWith($client, $expired, 'GET', '/me');

        self::assertResponseStatusCodeSame(200);
        self::assertNotSame($expired, self::responseCookie('api_components')->getValue());
        self::assertSame($end, $response->toArray()['sessionEndsAt']);
    }

    private static function signIn(Client $client): string
    {
        $client->getKernelBrowser()->getCookieJar()->clear();
        self::requestJsonLd($client, 'POST', '/login', ['username' => 'new_user', 'password' => self::PASSWORD]);
        self::assertResponseStatusCodeSame(204);

        return (string) self::responseCookie('api_components')->getValue();
    }

    private static function requestWith(Client $client, string $token, string $method, string $url): ResponseInterface
    {
        $cookies = $client->getKernelBrowser()->getCookieJar();
        $cookies->clear();
        $cookies->set(new Cookie('api_components', $token));

        return self::requestJsonLd($client, $method, $url);
    }

    private static function endOf(string $token): string
    {
        $manager = self::getEntityManager();
        $manager->clear();
        $session = $manager->getRepository(RefreshToken::class)->findOneBy(['sessionId' => self::claims($token)['sid']]);
        self::assertInstanceOf(AbstractRefreshToken::class, $session);

        return \DateTimeImmutable::createFromInterface($session->getCreatedAt())->modify('+7 days')->setTimezone(new \DateTimeZone('UTC'))->format(\DateTimeInterface::RFC3339);
    }

    /**
     * @param array<string, mixed> $claims
     */
    private static function encode(array $claims): string
    {
        return self::getContainer()->get(JWTEncoderInterface::class)->encode($claims);
    }

    /**
     * @return array<string, mixed>
     */
    private static function claims(string $token): array
    {
        return json_decode((string) base64_decode(strtr(explode('.', $token)[1], '-_', '+/'), true), true, 512, \JSON_THROW_ON_ERROR);
    }
}
