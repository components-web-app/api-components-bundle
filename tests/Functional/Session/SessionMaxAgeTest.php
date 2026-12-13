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
use Lexik\Bundle\JWTAuthenticationBundle\Services\JWTTokenManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Silverback\ApiComponentsBundle\AuditLog\AuditLog;
use Silverback\ApiComponentsBundle\Security\Session\SessionEndedException;
use Silverback\ApiComponentsBundle\Security\Session\SessionMaxAge;
use Silverback\ApiComponentsBundle\Tests\Functional\FunctionalTestCase;
use Silverback\ApiComponentsBundle\Tests\Functional\TestBundle\Entity\User;
use Silverback\ApiComponentsBundle\Tests\Functional\Trait\AuditLogTrait;
use Silverback\ApiComponentsBundle\Tests\Functional\User\UserTrait;
use Symfony\Component\BrowserKit\Cookie;

final class SessionMaxAgeTest extends FunctionalTestCase
{
    use AuditLogTrait;
    use UserTrait;

    /**
     * @return iterable<string, array{int}>
     */
    public static function requests(): iterable
    {
        yield 'a request' => [10];
        yield 'a refresh' => [-1];
    }

    #[DataProvider('requests')]
    public function test_an_active_session_ends_seven_days_after_its_sign_in(int $jwtExpiresInMinutes): void
    {
        $client = static::createClient();
        $user = self::createUser(['ROLE_USER']);
        self::createRefreshToken($user, '+7 days', '-1 minute', '-7 days -1 minute');
        self::setJwt($client, $user, $jwtExpiresInMinutes);

        $response = $client->request('GET', '/me');

        self::assertResponseStatusCodeSame(401);
        self::assertSame(['application/problem+json', 'no-store, private'], [$response->getHeaders(false)['content-type'][0], $response->getHeaders(false)['cache-control'][0]]);
        self::assertSame(['title' => 'An error occurred', 'status' => 401, 'detail' => SessionEndedException::DETAILS[SessionMaxAge::REASON], 'reason' => 'session_expired'], $response->toArray(false));
        self::assertJwtCookieCleared();
        self::assertMercureCookieCleared();
        self::assertRefreshTokenExpired($user);
        $row = self::assertOneAuditRow(AuditLog::SESSION_REFRESH);
        self::assertSame([AuditLog::FAILURE, SessionMaxAge::REASON, self::iriOf($user)], [$row['outcome'], $row['reason'], $row['target_iri']]);
    }

    #[DataProvider('requests')]
    public function test_an_active_session_is_kept_before_seven_days(int $jwtExpiresInMinutes): void
    {
        $client = static::createClient();
        $user = self::createUser(['ROLE_USER']);
        self::createRefreshToken($user, '+7 days', '-1 minute', '-6 days -23 hours');
        self::setJwt($client, $user, $jwtExpiresInMinutes);

        $client->request('GET', '/me');

        self::assertResponseStatusCodeSame(200);
        self::assertRefreshTokenExpired($user, false);
        self::assertSame([], self::auditRows(AuditLog::SESSION_REFRESH));
    }

    public function test_a_refresh_keeps_the_session_no_later_than_seven_days_after_its_sign_in(): void
    {
        $client = static::createClient();
        $user = self::createUser(['ROLE_USER']);
        self::createRefreshToken($user, '+1 minute', '-1 minute', '-7 days +10 minutes');
        $startedAt = self::refreshTokensOf($user)[0]->getCreatedAt()?->getTimestamp();
        self::setJwt($client, $user, -1);

        $client->request('GET', '/me');

        self::assertResponseStatusCodeSame(200);
        $session = self::refreshTokensOf($user)[0];
        self::assertSame($startedAt, $session->getCreatedAt()?->getTimestamp());
        self::assertEqualsWithDelta(time() + 600, $session->getExpiresAt()?->getTimestamp(), 5);
    }

    public function test_the_seven_days_count_from_the_sign_in_not_from_the_last_refresh(): void
    {
        $client = static::createClient();
        $user = self::createUser(['ROLE_USER']);
        $jwt = self::createToken($user);
        static::getEntityManager()->getConnection()->executeStatement('UPDATE _acb_refresh_token SET created_at = ? WHERE user_id = ?', [(new \DateTimeImmutable('-7 days -1 minute'))->format('Y-m-d H:i:s'), (string) $user->getId()]);
        $client->getKernelBrowser()->setServerParameter('HTTP_AUTHORIZATION', 'Bearer ' . $jwt);

        $response = $client->request('GET', '/me');

        self::assertResponseStatusCodeSame(401);
        self::assertSame(SessionMaxAge::REASON, $response->toArray(false)['reason']);
    }

    public function test_with_no_maximum_age_a_session_is_never_ended_for_its_age(): void
    {
        static::bootKernel(['bundleConfig' => ['user' => ['session_max_age_days' => null]]]);
        $client = static::createClient();
        $user = self::createUser(['ROLE_USER']);
        self::createRefreshToken($user, '+7 days', '-1 minute', '-1 year');
        self::setJwt($client, $user, -1);

        $client->request('GET', '/me');

        self::assertResponseStatusCodeSame(200);
        self::assertRefreshTokenExpired($user, false);
    }

    public function test_a_site_sets_its_own_maximum_age(): void
    {
        static::bootKernel(['bundleConfig' => ['user' => ['session_max_age_days' => 1]]]);
        $client = static::createClient();
        $user = self::createUser(['ROLE_USER']);
        self::createRefreshToken($user, '+7 days', '-1 minute', '-1 day -1 minute');
        self::setJwt($client, $user, 10);

        $response = $client->request('GET', '/me');

        self::assertResponseStatusCodeSame(401);
        self::assertSame(SessionMaxAge::REASON, $response->toArray(false)['reason']);
    }

    private static function setJwt(Client $client, User $user, int $expiresInMinutes): void
    {
        $encoder = static::getContainer()->get(JWTEncoderInterface::class);
        $payload = $encoder->decode(static::getContainer()->get(JWTTokenManagerInterface::class)->createFromPayload($user, ['sid' => static::sessionIdOf($user)]));
        $token = $encoder->encode(['exp' => time() + $expiresInMinutes * 60] + $payload);
        static::rebootKernel();
        $client->getKernelBrowser()->getCookieJar()->set(new Cookie('api_components', $token));
        $client->getKernelBrowser()->setServerParameter('HTTP_AUTHORIZATION', '');
    }
}
