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
use Silverback\ApiComponentsBundle\Helper\AuditLog\AuditLog;
use Silverback\ApiComponentsBundle\Helper\Session\IdleTimeout;
use Silverback\ApiComponentsBundle\Helper\Sso\SsoProof;
use Silverback\ApiComponentsBundle\Tests\Functional\FunctionalTestCase;
use Silverback\ApiComponentsBundle\Tests\Functional\Sso\SsoTrait;
use Silverback\ApiComponentsBundle\Tests\Functional\Trait\AuditLogTrait;
use Silverback\ApiComponentsBundle\Tests\Functional\Trait\AuthenticationTrait;
use Silverback\ApiComponentsBundle\Tests\Functional\Trait\CookieTrait;
use Symfony\Component\BrowserKit\Cookie;

final class SsoSessionTest extends FunctionalTestCase
{
    use AuditLogTrait;
    use AuthenticationTrait;
    use CookieTrait;
    use SsoTrait;

    public function test_signing_out_everywhere_ends_a_provider_session_and_clears_its_proof(): void
    {
        $client = self::ssoClient();
        self::linkIdentity(self::createUser(['ROLE_USER']), 'google', 'google-subject');
        self::signInWith($client, 'google');
        $jwt = self::jwtFromResponse($client);
        self::useJwtCookieFromResponse($client);

        $client->request('POST', self::API . '/me/sign_out_everywhere', ['headers' => ['Content-Type' => 'application/json']]);

        self::assertResponseStatusCodeSame(204);
        self::assertSame(1, self::responseCookie(SsoProof::COOKIE)->getExpiresTime());
        self::assertSame(401, self::meWith($client, $jwt));
    }

    public function test_a_provider_session_has_a_session_and_is_refused_once_it_ends(): void
    {
        $client = self::ssoClient();
        self::linkIdentity(self::createUser(['ROLE_USER']), 'google', 'google-subject');
        self::signInWith($client, 'google');
        $jwt = self::jwtFromResponse($client);
        self::assertIsString(static::getContainer()->get(JWTEncoderInterface::class)->decode($jwt)['sid'] ?? null);
        self::assertSame(200, self::meWith($client, $jwt));

        $client->getKernelBrowser()->getCookieJar()->clear();
        $client->request('POST', self::API . '/logout', ['headers' => ['Authorization' => 'Bearer ' . $jwt]]);
        self::assertResponseIsSuccessful();

        self::assertSame(401, self::meWith($client, $jwt));
    }

    public function test_an_idle_provider_session_of_an_admin_is_not_refreshed(): void
    {
        $client = self::ssoClient();
        $user = self::createUser(['ROLE_CMS_ADMIN']);
        self::linkIdentity($user, 'google', 'google-subject');
        self::signInWith($client, 'google');
        $payload = static::getContainer()->get(JWTEncoderInterface::class)->decode(self::jwtFromResponse($client));
        $expired = static::getContainer()->get(JWTEncoderInterface::class)->encode(['exp' => time() - 60] + $payload);
        static::getEntityManager()->getConnection()->executeStatement('UPDATE _acb_refresh_token SET last_activity_at = ? WHERE session_id = ?', [(new \DateTimeImmutable('-31 minutes', new \DateTimeZone('UTC')))->format('Y-m-d H:i:s'), $payload['sid']]);
        self::deleteAuditRows();
        $client->getKernelBrowser()->getCookieJar()->clear();
        $client->getKernelBrowser()->getCookieJar()->set(new Cookie('api_components', $expired, null, '/', 'example.com', true));

        $client->request('GET', self::API . '/me');

        self::assertResponseStatusCodeSame(401);
        $row = self::assertOneAuditRow(AuditLog::SESSION_REFRESH);
        self::assertSame([AuditLog::FAILURE, IdleTimeout::REASON], [$row['outcome'], $row['reason']]);
    }

    private static function jwtFromResponse(Client $client): string
    {
        foreach ($client->getResponse()->getHeaders(false)['set-cookie'] ?? [] as $header) {
            if (str_starts_with($header, 'api_components=')) {
                return substr($header, 15, (int) strpos($header, ';') - 15);
            }
        }

        self::fail('The response sets no session cookie.');
    }

    private static function meWith(Client $client, string $jwt): int
    {
        $client->getKernelBrowser()->getCookieJar()->clear();

        return $client->request('GET', self::API . '/me', ['headers' => ['Authorization' => 'Bearer ' . $jwt]])->getStatusCode();
    }
}
