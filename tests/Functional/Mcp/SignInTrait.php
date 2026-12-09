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

use ApiPlatform\Test\Client;
use Doctrine\ORM\Tools\SchemaTool;
use Silverback\ApiComponentsBundle\Mcp\SignIn\Entity\AssistantAllowedHost;
use Silverback\ApiComponentsBundle\Mcp\SignIn\Entity\AssistantAuthorizationRequest;
use Silverback\ApiComponentsBundle\Mcp\SignIn\Entity\AssistantConnection;
use Silverback\ApiComponentsBundle\Mcp\SignIn\Entity\AssistantCredential;
use Silverback\ApiComponentsBundle\Mcp\SignIn\RequestLimiter;
use Silverback\ApiComponentsBundle\Security\Entity\AttemptCount;
use Silverback\ApiComponentsBundle\Tests\Functional\TestBundle\Entity\User;
use Silverback\ApiComponentsBundle\Tests\Mcp\ApiPlatformMcpSupportTrait;
use Symfony\Component\BrowserKit\Cookie;
use Symfony\Contracts\HttpClient\ResponseInterface;

trait SignInTrait
{
    use ApiPlatformMcpSupportTrait;

    private const string ORIGIN = 'https://example.com';
    private const string VERIFIER = 'dBjftJeZ4CVP-mB92K27uhbUJU1p1r_wW1gFWFOEjXk';
    private const string CLAUDE = 'https://claude.ai/oauth/mcp-oauth-client-metadata';
    private const string CLAUDE_REDIRECT = 'https://claude.ai/api/mcp/auth_callback';

    /**
     * @param array<string, mixed> $bundleConfig
     */
    protected static function createSignInClient(string $routePrefix = '', array $bundleConfig = []): Client
    {
        self::skipIfApiPlatformDoesNotFitTheMcpSdk();
        static::bootKernel([
            'bundleConfig' => array_replace_recursive(['mcp' => ['enabled' => true, 'api_origin' => self::ORIGIN, 'front_end_origin' => 'https://www.example.com', 'sign_in' => ['enabled' => true]]], $bundleConfig),
            'routePrefix' => $routePrefix,
        ]);
        $manager = static::getEntityManager();
        (new SchemaTool($manager))->createSchema(array_map($manager->getClassMetadata(...), [AssistantAuthorizationRequest::class, AssistantConnection::class, AssistantCredential::class, AssistantAllowedHost::class, AttemptCount::class]));
        static::getContainer()->get(RequestLimiter::POOL)->clear();
        static::rebootKernel();

        return static::createClient([], ['base_uri' => self::ORIGIN]);
    }

    /**
     * @param list<string> $roles
     */
    protected static function signIn(Client $client, array $roles = ['ROLE_CMS_ADMIN'], string $username = 'new_user'): User
    {
        $user = static::createUser($roles, $username, $username . '@example.com');
        static::signInAs($client, $user);

        return $user;
    }

    protected static function signInAs(Client $client, User $user): void
    {
        $client->getKernelBrowser()->getCookieJar()->set(new Cookie('api_components', static::createToken(static::getEntityManager()->find(User::class, $user->getId()))));
    }

    /**
     * @param array<string, mixed> $query
     */
    protected static function requestAuthorization(Client $client, array $query = [], string $prefix = ''): ResponseInterface
    {
        return $client->request('GET', $prefix . '/_/assistant_oauth/authorize', ['query' => array_filter($query + [
            'response_type' => 'code',
            'client_id' => self::CLAUDE,
            'redirect_uri' => self::CLAUDE_REDIRECT,
            'code_challenge' => self::challenge(self::VERIFIER),
            'code_challenge_method' => 'S256',
            'resource' => self::ORIGIN . $prefix . '/mcp',
            'state' => 'the state&x=1',
            'scope' => 'content:read offline_access',
        ], static fn (mixed $value): bool => null !== $value)]);
    }

    /**
     * @param array<string, mixed> $query
     */
    protected static function startAuthorization(Client $client, array $query = [], string $prefix = ''): string
    {
        $response = static::requestAuthorization($client, $query, $prefix);
        self::assertSame(302, $response->getStatusCode(), $response->getContent(false));
        self::assertMatchesRegularExpression('~\Ahttps://www\.example\.com/_cwa/connect\?request=[A-Za-z0-9_-]{43}\z~', $response->getHeaders(false)['location'][0]);

        return substr($response->getHeaders(false)['location'][0], -43);
    }

    protected static function decide(Client $client, string $id, bool $approved = true, string $prefix = ''): string
    {
        $path = $prefix . '/_/assistant_authorization_requests/' . $id;
        $request = $client->request('GET', $path)->toArray();
        $response = $client->request('POST', $path . '/decision', self::json(['approved' => $approved, 'csrfToken' => $request['csrfToken']]));
        self::assertSame(200, $response->getStatusCode(), $response->getContent(false));
        self::assertSame(['redirectUrl'], array_keys($response->toArray()));

        return $response->toArray()['redirectUrl'];
    }

    /**
     * @return array<string, string>
     */
    protected static function queryOf(string $url): array
    {
        parse_str((string) parse_url($url, \PHP_URL_QUERY), $query);

        return $query;
    }

    /**
     * @param array<string, mixed> $query
     */
    protected static function obtainCode(Client $client, array $query = []): string
    {
        return self::queryOf(static::decide($client, static::startAuthorization($client, $query)))['code'];
    }

    /**
     * @param array<string, string|null> $parameters
     */
    protected static function redeem(Client $client, string $code, array $parameters = [], string $prefix = ''): ResponseInterface
    {
        return static::requestToken($client, $parameters + ['grant_type' => 'authorization_code', 'code' => $code, 'redirect_uri' => self::CLAUDE_REDIRECT, 'code_verifier' => self::VERIFIER], $prefix);
    }

    /**
     * @param array<string, string|null> $parameters
     */
    protected static function refresh(Client $client, string $refreshToken, array $parameters = []): ResponseInterface
    {
        return static::requestToken($client, $parameters + ['grant_type' => 'refresh_token', 'refresh_token' => $refreshToken]);
    }

    /**
     * @param array<string, string|null> $parameters
     */
    protected static function requestToken(Client $client, array $parameters, string $prefix = ''): ResponseInterface
    {
        return $client->request('POST', $prefix . '/_/assistant_oauth/token', [
            'headers' => ['content-type' => 'application/x-www-form-urlencoded', 'accept' => 'application/json'],
            'extra' => ['parameters' => array_filter($parameters + ['client_id' => self::CLAUDE, 'resource' => self::ORIGIN . $prefix . '/mcp'], is_string(...))],
        ]);
    }

    /**
     * @param array<string, mixed> $query
     *
     * @return array<string, mixed>
     */
    protected static function connect(Client $client, array $query = []): array
    {
        $response = static::redeem($client, static::obtainCode($client, $query), array_intersect_key($query, ['client_id' => 1, 'redirect_uri' => 1]));
        self::assertSame(200, $response->getStatusCode(), $response->getContent(false));

        return $response->toArray();
    }

    protected static function callEndpoint(Client $client, ?string $token, string $endpoint = '/mcp'): ResponseInterface
    {
        return $client->request('POST', $endpoint, [
            'headers' => ['content-type' => 'application/json', 'accept' => 'application/json, text/event-stream'] + (null === $token ? [] : ['authorization' => 'Bearer ' . $token]),
            'body' => json_encode(['jsonrpc' => '2.0', 'id' => 'start', 'method' => 'initialize', 'params' => ['protocolVersion' => '2025-06-18', 'capabilities' => new \stdClass(), 'clientInfo' => ['name' => 'test', 'version' => '1']]]),
        ]);
    }

    /**
     * @param array<string, mixed> $body
     *
     * @return array<string, mixed>
     */
    protected static function json(array $body): array
    {
        return ['headers' => ['content-type' => 'application/json'], 'body' => json_encode($body)];
    }

    protected static function challenge(string $verifier): string
    {
        return rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');
    }

    protected static function assertOAuthError(string $error, ResponseInterface $response): void
    {
        self::assertGreaterThanOrEqual(400, $response->getStatusCode());
        self::assertSame($error, $response->toArray(false)['error'] ?? null, $response->getContent(false));
        self::assertArrayNotHasKey('access_token', $response->toArray(false));
    }
}
