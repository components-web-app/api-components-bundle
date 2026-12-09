<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Tests\Mcp\SignIn;

use PHPUnit\Framework\Attributes\CoversNamespace;
use Silverback\ApiComponentsBundle\Mcp\SignIn\Connections;
use Silverback\ApiComponentsBundle\Mcp\SignIn\Entity\AssistantCredential;
use Silverback\ApiComponentsBundle\Mcp\SignIn\Entity\CredentialType;
use Silverback\ApiComponentsBundle\Mcp\SignIn\OAuth\Client;
use Silverback\ApiComponentsBundle\Mcp\SignIn\OAuth\OAuthStorage;
use Silverback\ApiComponentsBundle\Mcp\SignIn\OAuth\UnusedSigningKey;

#[CoversNamespace('Silverback\ApiComponentsBundle\Mcp\SignIn')]
final class AssistantOAuthServerTest extends SignInTestCase
{
    public function test_a_code_lasts_a_minute_and_tokens_have_their_lifetimes(): void
    {
        $tokens = $this->redeem($this->createCode());

        self::assertSame(['scope', 'token_type', 'expires_in', 'access_token', 'refresh_token'], array_keys($tokens));
        self::assertSame('content:read content:draft', $tokens['scope']);
        self::assertMatchesRegularExpression('/\A[0-9a-f]{80}\z/', $tokens['access_token']);
        $lifetimes = [];
        foreach ($this->entityManager->getRepository(AssistantCredential::class)->findAll() as $credential) {
            $lifetimes[$credential->type->value] = $credential->expiresAt->getTimestamp() - time();
        }
        self::assertEqualsWithDelta(60, $lifetimes[CredentialType::Code->value], 5);
        self::assertEqualsWithDelta(900, $lifetimes[CredentialType::Access->value], 5);
        self::assertEqualsWithDelta(30 * 86400, $lifetimes[CredentialType::Refresh->value], 3605);
        self::assertNotNull($this->connections()->findByAccessToken($tokens['access_token']));
    }

    public function test_the_answer_names_the_issuer_and_keeps_the_registered_query(): void
    {
        $request = $this->createRequest('https://claude.ai/callback?keep=1', state: null);

        $denied = $this->server()->deny($request);
        $approved = $this->server()->approve($request, $this->connections()->create($this->user, $request));

        self::assertStringStartsWith('https://claude.ai/callback?keep=1&', $denied);
        self::assertStringContainsString('&error=access_denied&', $denied);
        self::assertStringNotContainsString('state=', $denied);
        self::assertStringStartsWith('https://claude.ai/callback?keep=1&code=', $approved);
        self::assertStringEndsWith('&iss=https%3A%2F%2Fapi.example.com%2F_api', $denied);
        self::assertStringEndsWith('&iss=https%3A%2F%2Fapi.example.com%2F_api', $approved);
    }

    public function test_a_wrong_resource_is_refused_before_the_code_is_used(): void
    {
        $response = $this->server()->issueTokens(['resource' => self::ENDPOINT . '/', 'grant_type' => 'authorization_code']);

        self::assertSame(400, $response->getStatusCode());
        self::assertSame('invalid_target', self::decode($response)['error']);
    }

    public function test_an_approval_that_cannot_be_stored_is_an_error_not_a_redirect(): void
    {
        $request = $this->createRequest();
        $connection = $this->connections()->create($this->user, $request);
        $this->connections()->end((string) $connection->getId(), Connections::REASON_REFRESH_REFUSED);
        $this->entityManager->clear();

        $this->expectException(\League\OAuth2\Server\Exception\OAuthServerException::class);
        $this->server()->approve($request, $connection);
    }

    public function test_a_connection_that_can_no_longer_refresh_is_ended(): void
    {
        $tokens = $this->redeem($this->createCode());
        $this->user->setRoles(['ROLE_USER']);

        $response = $this->server()->issueTokens(['grant_type' => 'refresh_token', 'refresh_token' => $tokens['refresh_token'], 'client_id' => 'https://claude.ai/client.json']);

        self::assertSame('invalid_grant', self::decode($response)['error']);
        self::assertNull($this->connections()->findByAccessToken($tokens['access_token']));
    }

    public function test_a_code_is_not_a_refresh_token_nor_a_refresh_token_a_code(): void
    {
        $code = $this->createCode();
        $asRefreshToken = $this->server()->issueTokens(['grant_type' => 'refresh_token', 'refresh_token' => $code, 'client_id' => 'https://claude.ai/client.json']);
        self::assertSame([400, 'invalid_grant'], [$asRefreshToken->getStatusCode(), self::decode($asRefreshToken)['error']]);

        $tokens = $this->redeem($code);
        self::assertSame('invalid_grant', $this->redeem($tokens['refresh_token'])['error']);

        $refreshed = $this->server()->issueTokens(['grant_type' => 'refresh_token', 'refresh_token' => $tokens['refresh_token'], 'client_id' => 'https://claude.ai/client.json']);
        self::assertSame(200, $refreshed->getStatusCode());
    }

    public function test_every_client_is_public_and_only_the_two_permissions_exist(): void
    {
        $storage = new OAuthStorage($this->connections());
        $client = new Client('https://claude.ai/client.json');

        self::assertNull($storage->getClientEntity(''));
        self::assertEquals($client, $storage->getClientEntity('https://claude.ai/client.json'));
        self::assertFalse($client->isConfidential());
        self::assertSame([], $client->getRedirectUri());
        self::assertSame('https://claude.ai/client.json', $client->getName());
        self::assertFalse($storage->validateClient('https://claude.ai/client.json', 'secret', null));
        self::assertSame('content:draft', $storage->getScopeEntityByIdentifier('content:draft')?->getIdentifier());
        self::assertNull($storage->getScopeEntityByIdentifier('content:publish'));
        self::assertTrue($storage->isAccessTokenRevoked('unknown'));
        $key = new UnusedSigningKey();
        self::assertSame(['', null, ''], [$key->getKeyPath(), $key->getPassPhrase(), $key->getKeyContents()]);
    }
}
