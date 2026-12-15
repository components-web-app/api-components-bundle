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

use Silverback\ApiComponentsBundle\Helper\TwoFactor\TwoFactorStore;
use Silverback\ApiComponentsBundle\Mcp\SignIn\Entity\AssistantConnection;
use Silverback\ApiComponentsBundle\Mcp\SignIn\Entity\AssistantCredential;
use Silverback\ApiComponentsBundle\Tests\Functional\FunctionalTestCase;
use Silverback\ApiComponentsBundle\Tests\Functional\TestBundle\Entity\User;
use Silverback\ApiComponentsBundle\Tests\Functional\TestBundle\Stub\HubStub;
use Silverback\ApiComponentsBundle\Tests\Functional\Trait\AuthenticationTrait;
use Silverback\ApiComponentsBundle\Tests\Functional\Trait\ResourceTrait;

class SignInFlowTest extends FunctionalTestCase
{
    use AuthenticationTrait;
    use McpTrait;
    use ResourceTrait;
    use SignInTrait;

    public function test_an_assistant_discovers_connects_works_refreshes_and_is_disconnected(): void
    {
        $prefix = '/_api';
        $client = self::createSignInClient($prefix);

        $challenge = self::callEndpoint($client, null, $prefix . '/mcp');
        self::assertSame(401, $challenge->getStatusCode());
        self::assertSame('Bearer resource_metadata="https://example.com/.well-known/oauth-protected-resource/_api/mcp", scope="content:read content:draft"', $challenge->getHeaders(false)['www-authenticate'][0]);
        $resource = $client->request('GET', '/.well-known/oauth-protected-resource/_api/mcp')->toArray();
        self::assertSame(['resource' => 'https://example.com/_api/mcp', 'authorization_servers' => ['https://example.com/_api'], 'scopes_supported' => ['content:read', 'content:draft'], 'bearer_methods_supported' => ['header']], $resource);
        $server = $client->request('GET', '/.well-known/oauth-authorization-server/_api')->toArray();
        self::assertSame('https://example.com/_api', $server['issuer']);
        self::assertSame('https://example.com/_api/_/assistant_oauth/authorize', $server['authorization_endpoint']);
        self::assertSame('https://example.com/_api/_/assistant_oauth/token', $server['token_endpoint']);
        self::assertSame(['S256'], $server['code_challenge_methods_supported']);
        self::assertSame(['none'], $server['token_endpoint_auth_methods_supported']);
        self::assertTrue($server['client_id_metadata_document_supported']);
        self::assertTrue($server['authorization_response_iss_parameter_supported']);
        self::assertArrayNotHasKey('registration_endpoint', $server);
        self::assertSame(404, $client->request('GET', '/.well-known/oauth-authorization-server')->getStatusCode());

        self::signIn($client);
        $id = self::startAuthorization($client, prefix: $prefix);
        $redirectUrl = self::decide($client, $id, prefix: $prefix);
        self::assertStringStartsWith(self::CLAUDE_REDIRECT . '?', $redirectUrl);
        $query = self::queryOf($redirectUrl);
        self::assertSame(['code', 'state', 'iss'], array_keys($query));
        self::assertSame('the state&x=1', $query['state']);
        self::assertSame('https://example.com/_api', $query['iss']);

        $tokens = self::redeem($client, $query['code'], prefix: $prefix)->toArray();
        self::assertSame('Bearer', $tokens['token_type']);
        self::assertSame('content:read content:draft', $tokens['scope']);
        self::assertEqualsWithDelta(900, $tokens['expires_in'], 2);

        $client->getKernelBrowser()->setServerParameter('HTTP_AUTHORIZATION', 'Bearer ' . $tokens['access_token']);
        self::assertSame([], self::callToolSuccessfully($client, 'list_pages', endpoint: $prefix . '/mcp')['member']);
        $client->getKernelBrowser()->setServerParameter('HTTP_AUTHORIZATION', '');

        $refreshed = self::requestToken($client, ['grant_type' => 'refresh_token', 'refresh_token' => $tokens['refresh_token']], $prefix)->toArray();
        self::assertSame(401, self::callEndpoint($client, $tokens['access_token'], $prefix . '/mcp')->getStatusCode());
        self::assertSame(200, self::callEndpoint($client, $refreshed['access_token'], $prefix . '/mcp')->getStatusCode());

        $settings = $client->request('GET', $prefix . '/_/assistant_connections');
        self::assertStringContainsString('no-store', $settings->getHeaders()['cache-control'][0]);
        self::assertStringContainsString('private', $settings->getHeaders()['cache-control'][0]);
        $settings = $settings->toArray();
        self::assertSame(['@id', '@type', 'endpoint', 'csrfToken', 'liveChangesOffered', 'connections', 'allowedHosts'], array_keys($settings));
        self::assertSame('https://example.com/_api/mcp', $settings['endpoint']);
        self::assertSame('/_api/_/assistant_connections', $settings['@id']);
        self::assertSame(['@id' => null, 'host' => 'claude.ai', 'builtIn' => true], $settings['allowedHosts'][0]);
        self::assertSame(['claude.ai', 'claude.com', 'chatgpt.com'], array_column($settings['allowedHosts'], 'host'));
        self::assertCount(1, $settings['connections']);
        $connection = $settings['connections'][0];
        self::assertSame(['@id', 'clientName', 'clientHost', 'redirectHost', 'redirectUri', 'permissions', 'liveChanges', 'createdAt', 'lastUsedAt'], array_keys($connection));
        self::assertSame(['Claude', 'claude.ai', 'claude.ai', self::CLAUDE_REDIRECT, ['content:read', 'content:draft']], [$connection['clientName'], $connection['clientHost'], $connection['redirectHost'], $connection['redirectUri'], $connection['permissions']]);
        self::assertNotNull($connection['lastUsedAt']);

        self::assertSame(204, $client->request('DELETE', $connection['@id'])->getStatusCode());
        self::assertSame(401, self::callEndpoint($client, $refreshed['access_token'], $prefix . '/mcp')->getStatusCode());
        self::assertOAuthError('invalid_grant', self::requestToken($client, ['grant_type' => 'refresh_token', 'refresh_token' => $refreshed['refresh_token']], $prefix));
        self::assertSame([], $client->request('GET', $prefix . '/_/assistant_connections')->toArray()['connections']);
        self::assertSame(404, $client->request('DELETE', $connection['@id'])->getStatusCode());
    }

    public function test_the_connect_page_reads_the_agreed_request(): void
    {
        $client = self::createSignInClient();
        self::signIn($client);
        $response = self::requestAuthorization($client, ['client_id' => 'https://claude.ai/oauth/claude-code-client-metadata', 'redirect_uri' => 'http://localhost:5123/callback']);
        $id = substr($response->getHeaders(false)['location'][0], -43);
        $cookie = $response->getHeaders(false)['set-cookie'][0];
        self::assertMatchesRegularExpression('/\A__Host-cwa-assistant-' . $id . '=[A-Za-z0-9_-]{43}; expires=.+; path=\/; secure; httponly; samesite=strict\z/i', $cookie);
        self::assertStringNotContainsStringIgnoringCase('domain=', $cookie);

        $response = $client->request('GET', '/_/assistant_authorization_requests/' . $id);

        $request = $response->toArray();
        self::assertStringContainsString('no-store', $response->getHeaders()['cache-control'][0]);
        self::assertSame(['id', 'status', 'clientName', 'clientHost', 'redirectHost', 'redirectUri', 'permissions', 'liveChangesOffered', 'expiresAt', 'csrfToken'], array_keys($request));
        self::assertSame([$id, 'pending', 'Claude Code', 'claude.ai', 'localhost:5123', 'http://localhost:5123/callback', ['content:read', 'content:draft']], \array_slice(array_values($request), 0, 7));
        self::assertEqualsWithDelta(time() + 600, strtotime($request['expiresAt']), 5);
    }

    public function test_a_denial_goes_back_to_the_assistant_and_connects_nothing(): void
    {
        $client = self::createSignInClient();
        self::signIn($client);
        $id = self::startAuthorization($client);

        $redirectUrl = self::decide($client, $id, false);

        self::assertStringStartsWith(self::CLAUDE_REDIRECT . '?', $redirectUrl);
        $query = self::queryOf($redirectUrl);
        self::assertSame(['access_denied', 'the state&x=1', 'https://example.com'], [$query['error'], $query['state'], $query['iss']]);
        self::assertArrayNotHasKey('code', $query);
        self::assertSame(0, self::countEntities(AssistantConnection::class));
        self::assertSame(404, $client->request('GET', '/_/assistant_authorization_requests/' . $id)->getStatusCode());
    }

    public function test_a_connection_is_listed_only_once_its_code_is_used(): void
    {
        $client = self::createSignInClient();
        self::signIn($client);
        $code = self::obtainCode($client);

        self::assertSame([], $client->request('GET', '/_/assistant_connections')->toArray()['connections']);
        self::redeem($client, $code);
        self::assertCount(1, $client->request('GET', '/_/assistant_connections')->toArray()['connections']);
    }

    public function test_nothing_stored_can_be_used_as_a_token_and_nothing_is_published(): void
    {
        $client = self::createSignInClient();
        self::signIn($client);
        HubStub::clearPublished();
        $tokens = self::connect($client);

        $hashes = array_map(static fn (AssistantCredential $credential): string => $credential->hash, self::getEntityManager()->getRepository(AssistantCredential::class)->findAll());

        self::assertCount(3, $hashes);
        self::assertContains(hash('sha256', $tokens['access_token']), $hashes);
        self::assertNotContains($tokens['access_token'], $hashes);
        foreach ($hashes as $hash) {
            self::assertSame(401, self::callEndpoint($client, $hash)->getStatusCode());
        }
        self::assertSame([], HubStub::getPublished());
    }

    public function test_deleting_the_user_deletes_what_they_connected(): void
    {
        $client = self::createSignInClient();
        $user = self::signIn($client);
        $tokens = self::connect($client);
        $manager = self::getEntityManager();
        $manager->remove($manager->find(User::class, $user->getId()));
        $manager->flush();

        self::assertSame(401, self::callEndpoint($client, $tokens['access_token'])->getStatusCode());
        self::assertSame(0, self::countEntities(AssistantConnection::class));
        self::assertSame(0, self::countEntities(AssistantCredential::class));
    }

    public function test_turning_two_factor_on_or_off_disconnects_every_assistant(): void
    {
        $client = self::createSignInClient();
        $user = self::signIn($client);
        $tokens = self::connect($client);
        $store = static::getContainer()->get(TwoFactorStore::class);
        $manager = self::getEntityManager();
        $managed = $manager->find(User::class, $user->getId());
        $store->startEnrolment($managed);
        $store->enable($managed);

        self::assertSame(401, self::callEndpoint($client, $tokens['access_token'])->getStatusCode());
        self::assertSame(0, self::countEntities(AssistantConnection::class));
        self::assertSame(0, self::countEntities(AssistantCredential::class));

        $tokens = self::connect($client);
        $store->disable($manager->find(User::class, $user->getId()));

        self::assertSame(401, self::callEndpoint($client, $tokens['access_token'])->getStatusCode());
        self::assertSame(0, self::countEntities(AssistantConnection::class));
    }

    public function test_an_assistant_of_a_user_who_must_set_up_two_factor_is_refused(): void
    {
        $client = self::createSignInClient('', ['two_factor' => ['required_roles' => ['ROLE_SUPER_ADMIN']]]);
        $user = self::signIn($client);
        $tokens = self::connect($client);
        self::assertSame(200, self::callEndpoint($client, $tokens['access_token'])->getStatusCode());
        $manager = self::getEntityManager();
        $manager->find(User::class, $user->getId())->setRoles(['ROLE_SUPER_ADMIN']);
        $manager->flush();

        self::assertSame(401, self::callEndpoint($client, $tokens['access_token'])->getStatusCode());
    }

    public function test_the_tables_have_the_prefix_and_exist_only_when_sign_in_is_enabled(): void
    {
        self::bootKernel();
        $tables = static fn (): array => array_values(array_filter(array_map(static fn ($metadata): string => $metadata->getTableName(), self::getEntityManager()->getMetadataFactory()->getAllMetadata()), static fn (string $table): bool => str_contains($table, 'assistant_')));
        self::assertSame([], $tables());
        $client = self::createClient();
        foreach (['/_/assistant_connections', '/_/assistant_oauth/authorize', '/_/assistant_authorization_requests/a', '/.well-known/oauth-protected-resource/mcp', '/mcp'] as $path) {
            self::assertSame(404, $client->request('GET', $path)->getStatusCode(), $path);
        }
        self::ensureKernelShutdown();

        self::createSignInClient();

        self::assertEqualsCanonicalizing(['_acb_assistant_authorization_request', '_acb_assistant_connection', '_acb_assistant_credential', '_acb_assistant_allowed_host'], $tables());
    }

    public function test_the_sign_in_adds_nothing_to_the_api_documentation(): void
    {
        $client = self::createSignInClient();

        self::assertFalse(stripos($client->request('GET', '/docs.jsonopenapi', ['headers' => ['accept' => 'application/vnd.openapi+json']])->getContent(), 'assistant'));
        self::assertFalse(stripos($client->request('GET', '/docs.jsonld')->getContent(), 'assistant'));
    }
}
