<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Tests\Functional\Security;

use ApiPlatform\Test\Client;
use Silverback\ApiComponentsBundle\Helper\AuditLog\AuditLog;
use Silverback\ApiComponentsBundle\Tests\Functional\FunctionalTestCase;
use Silverback\ApiComponentsBundle\Tests\Functional\Trait\AuditLogTrait;
use Silverback\ApiComponentsBundle\Tests\Functional\User\UserTrait;
use Symfony\Contracts\HttpClient\ResponseInterface;

final class LoginThrottlingTest extends FunctionalTestCase
{
    use AuditLogTrait;
    use UserTrait;

    public function test_the_sixth_wrong_password_in_fifteen_minutes_is_a_429_even_with_the_right_password(): void
    {
        $client = static::createClient();
        $password = self::generatedSecret();
        $wrong = strrev($password);
        self::createUserWithRole('alice', $password, 'ROLE_USER', 'alice@example.com');
        for ($attempt = 1; $attempt <= 5; ++$attempt) {
            self::signIn($client, '192.0.2.10', 'alice', $wrong);
            self::assertResponseStatusCodeSame(401);
        }

        $response = self::signIn($client, '192.0.2.10', 'alice', $password);

        self::assertResponseStatusCodeSame(429);
        self::assertResponseHeaderSame('Content-Type', 'application/problem+json');
        self::assertResponseHeaderSame('Cache-Control', 'no-store, private');
        self::assertGreaterThan(850, (int) $response->getHeaders(false)['retry-after'][0]);
        self::assertSame('too_many_attempts', $response->toArray(false)['reason']);
        self::assertResponseNotHasCookie('api_components');
        self::assertSame('too_many_attempts', self::auditRows(AuditLog::SIGN_IN)[5]['reason']);
    }

    public function test_an_unknown_username_is_throttled_exactly_like_a_known_one(): void
    {
        $client = static::createClient();
        $password = self::generatedSecret();
        $wrong = strrev($password);
        self::createUserWithRole('alice', $password, 'ROLE_USER', 'alice@example.com');
        $answers = [];
        foreach (['alice' => '192.0.2.10', 'nobody' => '192.0.2.20'] as $username => $address) {
            for ($attempt = 1; $attempt <= 5; ++$attempt) {
                self::signIn($client, $address, $username, $wrong);
            }
            $response = self::signIn($client, $address, $username, $wrong);
            $headers = $response->getHeaders(false);
            unset($headers['date'], $headers['x-debug-token'], $headers['x-debug-token-link'], $headers['retry-after']);
            $answers[] = [$response->getStatusCode(), $headers, $response->getContent(false)];
        }

        self::assertSame(429, $answers[0][0]);
        self::assertSame($answers[0], $answers[1]);
    }

    public function test_a_correct_password_does_not_count_toward_the_limit(): void
    {
        $client = static::createClient();
        $password = self::generatedSecret();
        $wrong = strrev($password);
        self::createUserWithRole('alice', $password, 'ROLE_USER', 'alice@example.com');
        for ($attempt = 1; $attempt <= 4; ++$attempt) {
            self::signIn($client, '192.0.2.10', 'alice', $wrong);
        }
        for ($attempt = 1; $attempt <= 3; ++$attempt) {
            self::signIn($client, '192.0.2.10', 'alice', $password);
            self::assertResponseStatusCodeSame(204);
        }

        self::signIn($client, '192.0.2.10', 'alice', $wrong);

        self::assertResponseStatusCodeSame(401);
    }

    public function test_another_network_can_still_sign_in(): void
    {
        $client = static::createClient();
        $password = self::generatedSecret();
        $wrong = strrev($password);
        self::createUserWithRole('alice', $password, 'ROLE_USER', 'alice@example.com');
        for ($attempt = 1; $attempt <= 6; ++$attempt) {
            self::signIn($client, '192.0.2.10', 'alice', $wrong);
        }

        self::signIn($client, '198.51.100.7', 'alice', $password);

        self::assertResponseStatusCodeSame(204);
    }

    public function test_eleven_email_requests_from_one_network_in_fifteen_minutes_are_refused_whoever_they_name(): void
    {
        $client = static::createClient();
        $client->getKernelBrowser()->setServerParameter('REMOTE_ADDR', '192.0.2.30');
        $paths = ['/password/reset/request/nobody', '/resend-verify-email/nobody', '/resend-verify-new-email/nobody'];
        for ($request = 0; $request < 10; ++$request) {
            $client->request('POST', $paths[$request % 3]);
            self::assertResponseStatusCodeSame(404);
        }

        $client->request('POST', '/password/reset/request/someone_else');

        self::assertResponseStatusCodeSame(429);
        self::assertResponseHasHeader('Retry-After');
        $client->getKernelBrowser()->setServerParameter('REMOTE_ADDR', '198.51.100.7');
        $client->request('POST', '/password/reset/request/someone_else');
        self::assertResponseStatusCodeSame(404);
    }

    public function test_a_username_and_its_email_address_share_one_count(): void
    {
        $client = static::createClient();
        $password = self::generatedSecret();
        self::createUserWithRole('alice', $password, 'ROLE_USER', 'alice@example.com');
        foreach (['alice', 'Alice@Example.com', 'ALICE', 'alice@example.com', ' alice '] as $typed) {
            self::signIn($client, '192.0.2.10', $typed, strrev($password));
            self::assertResponseStatusCodeSame(401);
        }

        self::signIn($client, '192.0.2.10', 'alice@example.com', $password);

        self::assertResponseStatusCodeSame(429);
    }

    public function test_a_site_sets_its_own_limits(): void
    {
        static::bootKernel(['bundleConfig' => ['user' => ['login_throttling' => ['user_limit' => 2, 'network_limit' => 3], 'email_request_limit' => ['network_limit' => 1]]]]);
        $client = static::createClient();
        $password = self::generatedSecret();
        self::createUserWithRole('alice', $password, 'ROLE_USER', 'alice@example.com');
        self::signIn($client, '192.0.2.10', 'alice', strrev($password));
        self::signIn($client, '192.0.2.10', 'alice', strrev($password));
        self::signIn($client, '192.0.2.10', 'alice', $password);
        self::assertResponseStatusCodeSame(429);
        self::signIn($client, '192.0.2.10', 'bob', strrev($password));
        self::assertResponseStatusCodeSame(401);
        self::signIn($client, '192.0.2.10', 'carol', strrev($password));
        self::assertResponseStatusCodeSame(429);

        $client->getKernelBrowser()->setServerParameter('REMOTE_ADDR', '192.0.2.30');
        $client->request('POST', '/password/reset/request/nobody');
        self::assertResponseStatusCodeSame(404);
        $client->request('POST', '/password/reset/request/nobody');
        self::assertResponseStatusCodeSame(429);
    }

    public function test_an_email_request_refused_for_its_own_user_does_not_use_up_the_network(): void
    {
        $client = static::createClient();
        $user = self::createUserWithRole('alice', self::generatedSecret(), 'ROLE_USER', 'alice@example.com');
        self::givePasswordResetToken($user, self::generatedSecret(), 'now');
        self::createUserWithRole('bob', self::generatedSecret(), 'ROLE_USER', 'bob@example.com');
        $client->getKernelBrowser()->setServerParameter('REMOTE_ADDR', '192.0.2.30');
        for ($request = 0; $request < 12; ++$request) {
            $client->request('POST', '/password/reset/request/alice');
            self::assertResponseStatusCodeSame(429);
        }

        $client->request('POST', '/password/reset/request/bob', ['headers' => ['referer' => 'http://www.website.com']]);

        self::assertResponseStatusCodeSame(200);
    }

    private static function signIn(Client $client, string $address, string $username, string $password): ResponseInterface
    {
        $client->getKernelBrowser()->setServerParameter('REMOTE_ADDR', $address);
        $response = $client->request('POST', '/login', ['json' => ['username' => $username, 'password' => $password]]);
        $client->getKernelBrowser()->getCookieJar()->clear();

        return $response;
    }
}
