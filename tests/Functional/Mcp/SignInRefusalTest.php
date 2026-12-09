<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Tests\Functional\Mcp;

use PHPUnit\Framework\Attributes\DataProvider;
use Silverback\ApiComponentsBundle\Command\PurgeAssistantConnectionsCommand;
use Silverback\ApiComponentsBundle\Mcp\SignIn\Entity\AssistantAuthorizationRequest;
use Silverback\ApiComponentsBundle\Mcp\SignIn\Entity\AssistantConnection;
use Silverback\ApiComponentsBundle\Mcp\SignIn\Entity\AssistantCredential;
use Silverback\ApiComponentsBundle\Tests\Functional\FunctionalTestCase;
use Silverback\ApiComponentsBundle\Tests\Functional\TestBundle\Entity\User;
use Silverback\ApiComponentsBundle\Tests\Functional\Trait\AuthenticationTrait;
use Silverback\ApiComponentsBundle\Tests\Functional\Trait\ConsoleTrait;
use Silverback\ApiComponentsBundle\Tests\Functional\Trait\LogRecordsTrait;
use Silverback\ApiComponentsBundle\Tests\Functional\Trait\ResourceTrait;
use Symfony\Component\BrowserKit\Cookie;

class SignInRefusalTest extends FunctionalTestCase
{
    use AuthenticationTrait;
    use ConsoleTrait;
    use LogRecordsTrait;
    use ResourceTrait;
    use SignInTrait;

    private const array OTHER = ['client_id' => 'https://other.example/client.json', 'redirect_uri' => 'https://other.example/callback?keep=1'];

    public static function invalidAuthorizations(): iterable
    {
        yield 'no PKCE' => [['code_challenge' => null]];
        yield 'plain PKCE' => [['code_challenge_method' => 'plain']];
        yield 'no PKCE method' => [['code_challenge_method' => null]];
        yield 'a short challenge' => [['code_challenge' => 'abc']];
        yield 'another response type' => [['response_type' => 'token']];
        yield 'no resource' => [['resource' => null]];
        yield 'another resource' => [['resource' => 'https://example.com/']];
        yield 'a resource with a trailing slash' => [['resource' => 'https://example.com/mcp/']];
        yield 'a redirect URI that is not registered' => [['redirect_uri' => 'https://claude.ai/other']];
        yield 'a redirect URI on another site' => [['redirect_uri' => 'https://evil.example/']];
        yield 'a custom scheme' => [['redirect_uri' => 'cursor://callback']];
        yield 'an unknown client' => [['client_id' => 'https://unknown.example/client.json']];
        yield 'a client that is not a URL' => [['client_id' => 'claude']];
        yield 'a list' => [['client_id' => ['a']]];
        yield 'a state with a line break' => [['state' => "a\nb"]];
        yield 'a long state' => [['state' => str_repeat('a', 2001)]];
    }

    #[DataProvider('invalidAuthorizations')]
    public function test_an_invalid_request_is_a_plain_page_that_goes_nowhere(array $query): void
    {
        $client = self::createSignInClient();

        $response = self::requestAuthorization($client, $query);

        self::assertSame(400, $response->getStatusCode());
        self::assertStringStartsWith('text/plain', $response->getHeaders(false)['content-type'][0]);
        self::assertArrayNotHasKey('location', $response->getHeaders(false));
        self::assertArrayNotHasKey('set-cookie', $response->getHeaders(false));
        self::assertStringContainsString('no-store', $response->getHeaders(false)['cache-control'][0]);
        self::assertSame(0, self::countEntities(AssistantAuthorizationRequest::class));
    }

    public function test_anonymous_requests_are_limited(): void
    {
        $client = self::createSignInClient();
        $client->getKernelBrowser()->setServerParameter('REMOTE_ADDR', '2001:db8:' . implode(':', str_split(bin2hex(random_bytes(4)), 4)) . '::1');
        $statuses = [];
        for ($i = 0; $i < 22; ++$i) {
            $response = self::requestAuthorization($client, ['response_type' => 'token']);
            $statuses[] = $response->getStatusCode();
        }

        self::assertSame(array_fill(0, 20, 400), \array_slice($statuses, 0, 20));
        self::assertSame(429, $statuses[21]);
        self::assertArrayHasKey('retry-after', $response->getHeaders(false));
    }

    public function test_the_screens_need_a_signed_in_cms_admin(): void
    {
        $client = self::createSignInClient();
        $id = self::startAuthorization($client);
        $requests = [
            ['GET', '/_/assistant_authorization_requests/' . $id],
            ['POST', '/_/assistant_authorization_requests/' . $id . '/decision'],
            ['GET', '/_/assistant_connections'],
            ['DELETE', '/_/assistant_connections/00000000-0000-4000-8000-000000000000'],
            ['POST', '/_/assistant_allowed_hosts'],
            ['DELETE', '/_/assistant_allowed_hosts/00000000-0000-4000-8000-000000000000'],
        ];
        $assertRefused = static function (int $status) use ($client, $requests): void {
            foreach ($requests as [$method, $path]) {
                $response = $client->request($method, $path, 'POST' === $method ? self::json([]) : []);
                self::assertSame($status, $response->getStatusCode(), $method . ' ' . $path);
                self::assertStringContainsString('no-store', $response->getHeaders(false)['cache-control'][0]);
            }
        };

        $assertRefused(401);
        self::signIn($client, ['ROLE_USER_ADMIN']);
        $assertRefused(403);
    }

    public function test_a_request_sent_to_another_browser_does_not_exist_there(): void
    {
        $client = self::createSignInClient();
        self::signIn($client);
        $id = self::startAuthorization($client);
        $path = '/_/assistant_authorization_requests/' . $id;
        $csrfToken = $client->request('GET', $path)->toArray()['csrfToken'];
        $client->getKernelBrowser()->getCookieJar()->expire('__Host-cwa-assistant-' . $id);

        self::assertSame(404, $client->request('GET', $path)->getStatusCode());
        self::assertSame(404, $client->request('POST', $path . '/decision', self::json(['approved' => true, 'csrfToken' => $csrfToken]))->getStatusCode());
        $client->getKernelBrowser()->getCookieJar()->set(new Cookie('__Host-cwa-assistant-' . $id, 'guess', secure: true));
        self::assertSame(404, $client->request('GET', $path)->getStatusCode());
        self::assertSame(0, self::countEntities(AssistantConnection::class));
    }

    public function test_a_decision_is_checked_before_it_counts(): void
    {
        $client = self::createSignInClient();
        self::signIn($client, username: 'other');
        $id = self::startAuthorization($client);
        $path = '/_/assistant_authorization_requests/' . $id;
        $othersToken = $client->request('GET', $path)->toArray()['csrfToken'];
        self::signIn($client);
        $own = $client->request('GET', $path)->toArray()['csrfToken'];
        $settingsToken = $client->request('GET', '/_/assistant_connections')->toArray()['csrfToken'];
        $decide = static fn (array $options): int => $client->request('POST', $path . '/decision', $options)->getStatusCode();

        self::assertNotSame($othersToken, $own);
        foreach ([$othersToken, $settingsToken, ''] as $wrong) {
            self::assertSame(403, $decide(self::json(['approved' => true, 'csrfToken' => $wrong])));
        }
        foreach ([['approved' => true], ['csrfToken' => $own], ['approved' => 'true', 'csrfToken' => $own], ['approved' => true, 'csrfToken' => [$own]], []] as $invalid) {
            self::assertSame(422, $decide(self::json($invalid)));
        }
        self::assertSame(422, $decide(['headers' => ['content-type' => 'application/json'], 'body' => '{']));
        foreach (['text/plain', 'application/x-www-form-urlencoded', 'application/ld+json', 'application/jsonx'] as $type) {
            self::assertSame(415, $decide(['headers' => ['content-type' => $type], 'body' => json_encode(['approved' => true, 'csrfToken' => $own])]), $type);
        }
        self::assertSame(200, $decide(self::json(['approved' => true, 'csrfToken' => $own])));
        self::assertSame(404, $decide(self::json(['approved' => true, 'csrfToken' => $own])));
        self::assertSame(1, self::countEntities(AssistantConnection::class));
    }

    public function test_a_request_expires(): void
    {
        $client = self::createSignInClient();
        self::signIn($client);
        $id = self::startAuthorization($client);
        self::getEntityManager()->createQuery('UPDATE ' . AssistantAuthorizationRequest::class . ' r SET r.expiresAt = :past')->execute(['past' => new \DateTimeImmutable('-1 second')]);

        self::assertSame(404, $client->request('GET', '/_/assistant_authorization_requests/' . $id)->getStatusCode());
    }

    public function test_a_host_that_is_not_allowed_is_final_for_that_request_and_each_user_has_their_own_list(): void
    {
        $client = self::createSignInClient();
        self::signIn($client);
        $refusedId = self::startAuthorization($client, self::OTHER);
        $refusal = ['id' => $refusedId, 'status' => 'host_not_allowed', 'redirectHost' => 'other.example'];
        self::assertSame($refusal, $client->request('GET', '/_/assistant_authorization_requests/' . $refusedId)->toArray());

        $settings = $client->request('GET', '/_/assistant_connections')->toArray();
        $added = $client->request('POST', '/_/assistant_allowed_hosts', self::json(['host' => 'Other.Example', 'csrfToken' => $settings['csrfToken']]));
        self::assertSame(201, $added->getStatusCode(), $added->getContent(false));
        $host = $added->toArray();
        self::assertSame(['@id', 'host', 'builtIn'], array_keys($host));
        self::assertSame(['other.example', false], [$host['host'], $host['builtIn']]);
        self::assertSame($host, $client->request('GET', '/_/assistant_connections')->toArray()['allowedHosts'][3]);
        self::assertSame($refusal, $client->request('GET', '/_/assistant_authorization_requests/' . $refusedId)->toArray());

        $redirectUrl = self::decide($client, self::startAuthorization($client, self::OTHER));
        self::assertStringStartsWith('https://other.example/callback?keep=1&code=', $redirectUrl);
        $tokens = self::redeem($client, self::queryOf($redirectUrl)['code'], self::OTHER)->toArray();
        $claude = self::connect($client);
        $pendingId = self::startAuthorization($client, self::OTHER);
        $csrfToken = $client->request('GET', '/_/assistant_authorization_requests/' . $pendingId)->toArray()['csrfToken'];

        $owner = self::getEntityManager()->getRepository(User::class)->findOneBy(['username' => 'new_user']);
        self::signIn($client, username: 'other');
        self::assertCount(3, $client->request('GET', '/_/assistant_connections')->toArray()['allowedHosts']);
        self::assertSame(404, $client->request('DELETE', $host['@id'])->getStatusCode());
        self::signInAs($client, $owner);

        self::assertSame(204, $client->request('DELETE', $host['@id'])->getStatusCode());
        self::assertSame(401, self::callEndpoint($client, $tokens['access_token'])->getStatusCode());
        self::assertSame(200, self::callEndpoint($client, $claude['access_token'])->getStatusCode());
        $decision = $client->request('POST', '/_/assistant_authorization_requests/' . $pendingId . '/decision', self::json(['approved' => false, 'csrfToken' => $csrfToken]));
        self::assertSame(409, $decision->getStatusCode());
        self::assertSame(['status' => 'host_not_allowed', 'redirectHost' => 'other.example'], $decision->toArray(false));
    }

    public function test_an_added_host_is_checked(): void
    {
        $client = self::createSignInClient();
        self::signIn($client);
        $csrfToken = $client->request('GET', '/_/assistant_connections')->toArray()['csrfToken'];
        $add = static fn (array $body) => $client->request('POST', '/_/assistant_allowed_hosts', self::json($body));

        foreach (['https://a.example', 'a.example/x', '*.example.com', '203.0.113.4', 'localhost', 'claude.ai', 'CLAUDE.ai:443', '', null, ['a.example']] as $host) {
            $response = $add(['host' => $host, 'csrfToken' => $csrfToken]);
            self::assertSame(422, $response->getStatusCode(), json_encode($host));
            self::assertSame('host', $response->toArray(false)['violations'][0]['propertyPath']);
        }
        self::assertSame(403, $add(['host' => 'a.example', 'csrfToken' => 'wrong'])->getStatusCode());
        self::assertSame(422, $add(['host' => 'a.example'])->getStatusCode());
        self::assertSame(415, $client->request('POST', '/_/assistant_allowed_hosts', ['headers' => ['content-type' => 'text/plain'], 'body' => '{}'])->getStatusCode());
        self::assertSame(201, $add(['host' => 'a.example', 'csrfToken' => $csrfToken])->getStatusCode());
        self::assertSame(422, $add(['host' => 'A.example', 'csrfToken' => $csrfToken])->getStatusCode());
    }

    public function test_an_assistant_token_works_only_at_the_mcp_endpoint(): void
    {
        $client = self::createSignInClient();
        $user = self::signIn($client);
        $token = self::connect($client)['access_token'];
        $client->getKernelBrowser()->getCookieJar()->clear();

        self::assertSame(200, self::callEndpoint($client, $token)->getStatusCode());
        foreach (['/me', '/_/pages', '/_/assistant_connections', self::iriOf($user)] as $path) {
            self::assertSame(401, $client->request('GET', $path, ['headers' => ['authorization' => 'Bearer ' . $token]])->getStatusCode(), $path);
        }
    }

    public function test_the_normal_sign_in_does_not_work_at_the_mcp_endpoint(): void
    {
        $client = self::createSignInClient();
        self::signIn($client);

        self::assertSame(401, self::callEndpoint($client, null)->getStatusCode());
        $withToken = self::callEndpoint($client, $client->getKernelBrowser()->getCookieJar()->get('api_components')?->getValue());
        self::assertSame(401, $withToken->getStatusCode());
        self::assertStringContainsString('error="invalid_token", resource_metadata="https://example.com/.well-known/oauth-protected-resource/mcp"', $withToken->getHeaders(false)['www-authenticate'][0]);
    }

    public function test_using_a_code_twice_is_refused_and_ends_the_connection(): void
    {
        $client = self::createSignInClient();
        self::signIn($client);
        $code = self::obtainCode($client);
        $tokens = self::redeem($client, $code)->toArray();

        self::assertOAuthError('invalid_grant', self::redeem($client, $code));

        self::assertSame(401, self::callEndpoint($client, $tokens['access_token'])->getStatusCode());
        self::assertOAuthError('invalid_grant', self::refresh($client, $tokens['refresh_token']));
    }

    public function test_using_a_refresh_token_twice_is_refused_and_ends_the_connection(): void
    {
        $client = self::createSignInClient();
        self::signIn($client);
        $tokens = self::connect($client);
        $refreshed = self::refresh($client, $tokens['refresh_token'])->toArray();

        self::assertOAuthError('invalid_grant', self::refresh($client, $tokens['refresh_token']));

        self::assertSame(401, self::callEndpoint($client, $refreshed['access_token'])->getStatusCode());
        self::assertOAuthError('invalid_grant', self::refresh($client, $refreshed['refresh_token']));
        self::assertSame(0, self::countEntities(AssistantConnection::class));
    }

    public static function invalidRedemptions(): iterable
    {
        yield 'another redirect URI' => [['redirect_uri' => 'https://claude.ai/other'], 'invalid_request'];
        yield 'no redirect URI' => [['redirect_uri' => null], 'invalid_request'];
        yield 'another client' => [['client_id' => 'https://other.example/client.json'], 'invalid_request'];
        yield 'no verifier' => [['code_verifier' => null], 'invalid_request'];
        yield 'another verifier' => [['code_verifier' => 'aBjftJeZ4CVP-mB92K27uhbUJU1p1r_wW1gFWFOEjXk'], 'invalid_grant'];
        yield 'the challenge as the verifier' => [['code_verifier' => 'E9Melhoa2OwvFrEMTJguCHaoeK1t8URWbuGJSstw-cM'], 'invalid_grant'];
        yield 'another resource' => [['resource' => 'https://example.com/other'], 'invalid_target'];
        yield 'another grant' => [['grant_type' => 'password'], 'unsupported_grant_type'];
        yield 'an invented code' => [['code' => 'abc'], 'invalid_grant'];
    }

    #[DataProvider('invalidRedemptions')]
    public function test_a_code_is_worth_nothing_with_anything_changed(array $parameters, string $error): void
    {
        $client = self::createSignInClient();
        self::signIn($client);

        self::assertOAuthError($error, self::redeem($client, self::obtainCode($client), $parameters));

        self::assertSame([], $client->request('GET', '/_/assistant_connections')->toArray()['connections']);
    }

    public function test_a_refresh_for_another_resource_or_client_is_refused(): void
    {
        $client = self::createSignInClient();
        self::signIn($client);
        $tokens = self::connect($client);

        self::assertOAuthError('invalid_target', self::refresh($client, $tokens['refresh_token'], ['resource' => 'https://example.com/other']));
        self::assertOAuthError('invalid_grant', self::refresh($client, $tokens['refresh_token'], ['client_id' => 'https://other.example/client.json']));
        self::assertSame(200, self::refresh($client, $tokens['refresh_token'], ['resource' => null])->getStatusCode());
    }

    public static function accountChanges(): iterable
    {
        yield 'disabled' => [static fn (User $user) => $user->setEnabled(false), 401];
        yield 'no longer an editor' => [static fn (User $user) => $user->setRoles(['ROLE_USER']), 403];
        yield 'a new password' => [static fn (User $user) => $user->setPassword('changed'), 401];
        yield 'no longer verified' => [static fn (User $user) => $user->setEmailAddressVerified(false), 401];
    }

    #[DataProvider('accountChanges')]
    public function test_a_change_to_the_account_stops_the_assistant_at_its_next_call(\Closure $change, int $status): void
    {
        $client = self::createSignInClient();
        $user = self::signIn($client);
        $tokens = self::connect($client);
        self::assertSame(200, self::callEndpoint($client, $tokens['access_token'])->getStatusCode());
        $manager = self::getEntityManager();
        $change($manager->find(User::class, $user->getId()));
        $manager->flush();
        self::rebootKernel();
        $client->getKernelBrowser()->getCookieJar()->clear();

        self::assertSame($status, self::callEndpoint($client, $tokens['access_token'])->getStatusCode());
        self::assertOAuthError('invalid_grant', self::refresh($client, $tokens['refresh_token']));
        self::assertSame(401, self::callEndpoint($client, $tokens['access_token'])->getStatusCode());
    }

    public function test_an_access_token_expires_and_the_clean_up_keeps_what_still_works(): void
    {
        $client = self::createSignInClient();
        self::signIn($client);
        $expired = self::connect($client);
        self::assertStringContainsString('Deleted 0 expired rows.', self::runConsoleCommand(PurgeAssistantConnectionsCommand::NAME)->getDisplay());
        self::getEntityManager()->createQuery('UPDATE ' . AssistantCredential::class . ' t SET t.expiresAt = :past')->execute(['past' => new \DateTimeImmutable('-1 second')]);
        self::getEntityManager()->createQuery('UPDATE ' . AssistantConnection::class . ' c SET c.createdAt = :past')->execute(['past' => new \DateTimeImmutable('-2 hours')]);
        self::getEntityManager()->createQuery('UPDATE ' . AssistantAuthorizationRequest::class . ' r SET r.expiresAt = :past')->execute(['past' => new \DateTimeImmutable('-1 second')]);
        $working = self::connect($client);

        self::assertSame(401, self::callEndpoint($client, $expired['access_token'])->getStatusCode());
        self::assertStringContainsString('Deleted 5 expired rows.', self::runConsoleCommand(PurgeAssistantConnectionsCommand::NAME)->getDisplay());
        self::assertSame(1, self::countEntities(AssistantConnection::class));
        self::assertSame(200, self::callEndpoint($client, $working['access_token'])->getStatusCode());
    }

    public function test_no_secret_is_logged(): void
    {
        $client = self::createSignInClient();
        self::signIn($client);
        $code = self::obtainCode($client);
        $logged = '';
        $log = static function () use (&$logged): void {
            foreach (self::logRecords() as $record) {
                $logged .= json_encode($record->toArray(), \JSON_PARTIAL_OUTPUT_ON_ERROR);
            }
        };
        $tokens = self::redeem($client, $code)->toArray();
        $log();
        self::callEndpoint($client, $tokens['access_token']);
        $log();
        $refreshed = self::refresh($client, $tokens['refresh_token'])->toArray();
        $log();
        self::refresh($client, $tokens['refresh_token']);
        $log();

        self::assertNotSame('', $logged);
        foreach ([$code, self::VERIFIER, $tokens['access_token'], $tokens['refresh_token'], $refreshed['access_token'], $refreshed['refresh_token']] as $secret) {
            self::assertStringNotContainsString($secret, $logged);
        }
    }
}
