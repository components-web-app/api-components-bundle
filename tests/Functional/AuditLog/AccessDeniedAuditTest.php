<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Tests\Functional\AuditLog;

use ApiPlatform\Test\Client;
use Lexik\Bundle\JWTAuthenticationBundle\Encoder\JWTEncoderInterface;
use Lexik\Bundle\JWTAuthenticationBundle\Services\JWTTokenManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Silverback\ApiComponentsBundle\Helper\AuditLog\AuditLog;
use Silverback\ApiComponentsBundle\Tests\Functional\FunctionalTestCase;
use Silverback\ApiComponentsBundle\Tests\Functional\TestBundle\Entity\User;
use Silverback\ApiComponentsBundle\Tests\Functional\Trait\AuditLogTrait;
use Silverback\ApiComponentsBundle\Tests\Functional\User\UserTrait;
use Silverback\ApiComponentsBundle\Tests\Security\ForgedTokenTrait;
use Symfony\Component\BrowserKit\Cookie;

final class AccessDeniedAuditTest extends FunctionalTestCase
{
    use AuditLogTrait;
    use ForgedTokenTrait;
    use UserTrait;

    private const string ADDRESS = '2001:db8:1:2::7';

    public function test_a_signed_in_user_refused_a_resource_is_recorded_with_the_resource_as_its_target(): void
    {
        $client = static::createClient();
        $other = self::createUser(['ROLE_USER'], 'other_user', 'other@example.com');
        $user = self::loginWithRoles($client, ['ROLE_USER'], 'alice', 'alice@example.com');

        self::request($client, 'GET', self::iriOf($other));

        self::assertResponseStatusCodeSame(403);
        $row = self::assertOneAuditRow(AuditLog::ACCESS_DENIED);
        self::assertSame([AuditLog::FAILURE, 'forbidden'], [$row['outcome'], $row['reason']]);
        self::assertSame([strtolower((string) $user->getId()), 'alice', AuditLog::SOURCE_USER], [$row['actor_id'], $row['actor_username'], $row['source']]);
        self::assertSame([self::iriOf($other), 'User', 'other_user'], [$row['target_iri'], $row['target_type'], $row['target_label']]);
        self::assertSame([self::ADDRESS, 'Audit browser'], [$row['client_address'], $row['user_agent']]);
    }

    public function test_a_refused_route_with_no_resource_is_recorded_with_no_target(): void
    {
        $client = static::createClient();
        self::loginWithRoles($client, ['ROLE_USER'], 'alice', 'alice@example.com');

        self::request($client, 'GET', '/_/audit_log_entries');

        self::assertResponseStatusCodeSame(403);
        $row = self::assertOneAuditRow(AuditLog::ACCESS_DENIED);
        self::assertSame(['forbidden', 'alice', null, null], [$row['reason'], $row['actor_username'], $row['target_iri'], $row['target_type']]);
    }

    public function test_a_refusal_that_names_its_reason_is_recorded_with_that_reason(): void
    {
        $client = static::createClient();
        $admin = self::createUser(['ROLE_USER_ADMIN'], 'user_admin', 'user_admin@example.com');
        self::addBearerToken($client, $admin);

        $client->request('POST', '/2fa/reset/' . $admin->getId(), ['json' => ['password' => 'password']]);

        self::assertResponseStatusCodeSame(403);
        self::assertSame(['use_disable'], array_column(self::auditRows(AuditLog::ACCESS_DENIED), 'reason'));
    }

    public function test_the_same_refusal_is_recorded_once_in_its_window_and_another_target_again(): void
    {
        $client = static::createClient();
        $other = self::createUser(['ROLE_USER'], 'other_user', 'other@example.com');
        $third = self::createUser(['ROLE_USER'], 'third_user', 'third@example.com');
        self::loginWithRoles($client, ['ROLE_USER'], 'alice', 'alice@example.com');

        self::request($client, 'GET', self::iriOf($other));
        self::request($client, 'GET', self::iriOf($other));
        self::request($client, 'GET', self::iriOf($third));

        self::assertSame(['other_user', 'third_user'], array_column(self::auditRows(AuditLog::ACCESS_DENIED), 'target_label'));
    }

    public function test_a_jwt_with_a_bad_signature_is_recorded_as_an_invalid_token_from_no_one(): void
    {
        $client = static::createClient();
        $admin = self::createUser(['ROLE_ADMIN'], 'admin', 'admin@example.com');
        $client->getKernelBrowser()->getCookieJar()->set(new Cookie('api_components', self::forgedJwt($admin)));

        self::request($client, 'GET', '/me');

        self::assertResponseStatusCodeSame(401);
        $row = self::assertOneAuditRow(AuditLog::ACCESS_DENIED);
        self::assertSame([AuditLog::FAILURE, 'invalid_token', AuditLog::SOURCE_ANONYMOUS], [$row['outcome'], $row['reason'], $row['source']]);
        self::assertSame([null, null, null], [$row['actor_id'], $row['target_iri'], $row['attempt_fingerprint']]);
        self::assertSame(self::ADDRESS, $row['client_address']);
    }

    public function test_an_expired_jwt_with_a_bad_signature_is_recorded_as_an_invalid_token(): void
    {
        $client = static::createClient();
        $admin = self::createUser(['ROLE_ADMIN'], 'admin', 'admin@example.com');
        self::createRefreshToken($admin, '+1 hour');
        $client->getKernelBrowser()->getCookieJar()->set(new Cookie('api_components', self::forgedJwt($admin, time() - 300)));

        self::request($client, 'GET', '/me');

        self::assertResponseStatusCodeSame(401);
        self::assertSame(['invalid_token'], array_column(self::auditRows(AuditLog::ACCESS_DENIED), 'reason'));
    }

    public function test_bad_tokens_from_one_network_are_recorded_once_in_the_window(): void
    {
        $client = static::createClient();
        $admin = self::createUser(['ROLE_ADMIN'], 'admin', 'admin@example.com');
        $client->getKernelBrowser()->getCookieJar()->set(new Cookie('api_components', self::forgedJwt($admin)));

        self::request($client, 'GET', '/me');
        self::request($client, 'GET', '/me', '2001:db8:1:2::8');
        self::request($client, 'GET', '/me', '192.0.2.1');

        self::assertSame([self::ADDRESS, '192.0.2.1'], array_column(self::auditRows(AuditLog::ACCESS_DENIED), 'client_address'));
    }

    public function test_a_jwt_whose_session_was_ended_is_recorded_as_revoked_against_its_user(): void
    {
        $client = static::createClient();
        $user = self::createUser(['ROLE_USER']);
        $jwt = self::createToken($user);
        static::getContainer()->get('silverback.api_components.refresh_token.storage.doctrine')->expireAll(self::getEntityManager()->find(User::class, $user->getId()));
        static::rebootKernel();
        $client->getKernelBrowser()->setServerParameter('HTTP_AUTHORIZATION', 'Bearer ' . $jwt);

        self::request($client, 'GET', '/me');

        self::assertResponseStatusCodeSame(401);
        $row = self::assertOneAuditRow(AuditLog::ACCESS_DENIED);
        self::assertSame(['session_revoked', null, self::iriOf($user)], [$row['reason'], $row['actor_id'], $row['target_iri']]);
    }

    public function test_an_expired_jwt_of_a_disabled_user_is_recorded_as_revoked(): void
    {
        $client = static::createClient();
        $user = self::createUser(['ROLE_USER']);
        self::createRefreshToken($user, '+1 hour');
        self::disableUser($user);
        self::setExpiredJwtCookie($client, $user);

        self::request($client, 'GET', '/me');

        self::assertResponseStatusCodeSame(401);
        self::assertSame(['session_revoked'], array_column(self::auditRows(AuditLog::ACCESS_DENIED), 'reason'));
    }

    public function test_a_request_with_no_credentials_is_not_recorded(): void
    {
        $client = static::createClient();

        self::request($client, 'GET', '/me');
        self::request($client, 'GET', '/_/audit_log_entries');

        self::assertResponseStatusCodeSame(401);
        self::assertSame([], self::eventsBesidesSetUp());
    }

    public function test_a_wrong_password_is_recorded_only_as_a_failed_sign_in(): void
    {
        $client = static::createClient();
        self::createUser(['ROLE_USER'], 'alice', 'alice@example.com');

        $client->request('POST', '/login', ['json' => ['username' => 'alice', 'password' => 'wrong']]);

        self::assertResponseStatusCodeSame(401);
        self::assertSame([AuditLog::SIGN_IN], self::eventsBesidesSetUp());
    }

    public function test_an_expired_jwt_that_refreshes_is_not_recorded(): void
    {
        $client = static::createClient();
        $user = self::createUser(['ROLE_USER']);
        self::createRefreshToken($user, '+1 hour');
        self::setExpiredJwtCookie($client, $user);

        self::request($client, 'GET', '/me');

        self::assertResponseIsSuccessful();
        self::assertSame([], self::auditRows(AuditLog::ACCESS_DENIED));
    }

    public function test_a_refresh_refused_for_an_ended_session_is_recorded_only_as_a_session_refresh(): void
    {
        $client = static::createClient();
        $user = self::createUser(['ROLE_USER']);
        self::createRefreshToken($user, '-1 second');
        self::setExpiredJwtCookie($client, $user);

        self::request($client, 'GET', '/me');

        self::assertResponseStatusCodeSame(401);
        self::assertSame([AuditLog::SESSION_REFRESH], self::eventsBesidesSetUp());
    }

    public function test_a_jwt_refused_for_an_idle_session_is_recorded_only_as_a_session_refresh(): void
    {
        $client = static::createClient();
        $user = self::createUser(['ROLE_CMS_ADMIN']);
        self::createRefreshToken($user, '+7 days', '-2 hours');
        $encoder = static::getContainer()->get(JWTEncoderInterface::class);
        $jwt = $encoder->encode(['exp' => time() + 600] + $encoder->decode(static::getContainer()->get(JWTTokenManagerInterface::class)->createFromPayload($user, ['sid' => self::sessionIdOf($user)])));
        static::rebootKernel();
        $client->getKernelBrowser()->setServerParameter('HTTP_AUTHORIZATION', 'Bearer ' . $jwt);

        self::request($client, 'GET', '/me');

        self::assertResponseStatusCodeSame(401);
        self::assertSame([AuditLog::SESSION_REFRESH], self::eventsBesidesSetUp());
    }

    /**
     * @return iterable<string, array{int}>
     */
    public static function sessionRequests(): iterable
    {
        yield 'a request' => [10];
        yield 'a refresh' => [-1];
    }

    #[DataProvider('sessionRequests')]
    public function test_a_jwt_refused_for_a_session_past_its_maximum_age_is_recorded_only_as_a_session_refresh(int $jwtExpiresInMinutes): void
    {
        $client = static::createClient();
        $user = self::createUser(['ROLE_USER']);
        self::createRefreshToken($user, '+7 days', '-1 minute', '-7 days -1 minute');
        $encoder = static::getContainer()->get(JWTEncoderInterface::class);
        $jwt = $encoder->encode(['exp' => time() + $jwtExpiresInMinutes * 60] + $encoder->decode(static::getContainer()->get(JWTTokenManagerInterface::class)->createFromPayload($user, ['sid' => self::sessionIdOf($user)])));
        static::rebootKernel();
        $client->getKernelBrowser()->getCookieJar()->set(new Cookie('api_components', $jwt));

        self::request($client, 'GET', '/me');

        self::assertResponseStatusCodeSame(401);
        self::assertSame('session_expired', $client->getResponse()->toArray(false)['reason']);
        self::assertSame([AuditLog::SESSION_REFRESH], self::eventsBesidesSetUp());
    }

    public function test_a_cross_site_refusal_of_a_signed_in_user_is_not_recorded(): void
    {
        $client = static::createClient();
        self::loginWithRoles($client, ['ROLE_USER'], 'alice', 'alice@example.com');

        $client->request('POST', '/2fa/disable', ['headers' => ['Sec-Fetch-Site' => 'cross-site', 'Content-Type' => 'text/plain'], 'body' => 'x']);

        self::assertResponseStatusCodeSame(403);
        self::assertSame([], self::eventsBesidesSetUp());
    }

    private static function request(Client $client, string $method, string $url, string $address = self::ADDRESS): void
    {
        $client->getKernelBrowser()->setServerParameter('REMOTE_ADDR', $address);
        $client->request($method, $url, ['headers' => ['Accept' => 'application/ld+json', 'User-Agent' => 'Audit browser']]);
    }

    /**
     * @return list<string>
     */
    private static function eventsBesidesSetUp(): array
    {
        return array_values(array_diff(self::auditEvents(), [AuditLog::USER_CREATED]));
    }

    private static function forgedJwt(User $user, ?int $expiresAt = null): string
    {
        $expiresAt ??= time() + 300;
        $publicKey = file_get_contents(__DIR__ . '/../app/config/jwt/public.pem');
        \assert(\is_string($publicKey));
        $claims = ['iat' => $expiresAt - 600, 'exp' => $expiresAt];
        $genuine = self::getContainer()->get(JWTEncoderInterface::class)->encode($claims + ['username' => 'new_user']);
        self::rebootKernel();

        return self::forgeToken('garbage signature', $genuine, $claims + ['username' => $user->getUsername(), 'sid' => self::sessionIdOf($user), 'roles' => ['ROLE_ADMIN']], $publicKey);
    }
}
