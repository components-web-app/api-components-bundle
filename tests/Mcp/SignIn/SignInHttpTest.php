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

use Doctrine\Persistence\ManagerRegistry;
use PHPUnit\Framework\Attributes\CoversNamespace;
use PHPUnit\Framework\Attributes\DataProvider;
use Silverback\ApiComponentsBundle\Helper\TwoFactor\TwoFactorPolicy;
use Silverback\ApiComponentsBundle\Helper\TwoFactor\TwoFactorSetupSkip;
use Silverback\ApiComponentsBundle\Mcp\SignIn\Action\AuthorizationRequestAction;
use Silverback\ApiComponentsBundle\Mcp\SignIn\Action\AuthorizeAction;
use Silverback\ApiComponentsBundle\Mcp\SignIn\Action\ConnectionsAction;
use Silverback\ApiComponentsBundle\Mcp\SignIn\Action\DiscoveryAction;
use Silverback\ApiComponentsBundle\Mcp\SignIn\Action\SignedInAdmin;
use Silverback\ApiComponentsBundle\Mcp\SignIn\Action\TokenAction;
use Silverback\ApiComponentsBundle\Mcp\SignIn\ClientMetadataFetcher;
use Silverback\ApiComponentsBundle\Mcp\SignIn\CsrfTokens;
use Silverback\ApiComponentsBundle\Mcp\SignIn\Entity\AssistantConnection;
use Silverback\ApiComponentsBundle\Mcp\SignIn\EventListener\SignInRequestListener;
use Silverback\ApiComponentsBundle\Mcp\SignIn\Security\AssistantAuthenticator;
use Silverback\ApiComponentsBundle\Mcp\SignIn\Security\AssistantToken;
use Silverback\ApiComponentsBundle\Mcp\SignIn\Security\SignInChallenge;
use Silverback\ApiComponentsBundle\Mcp\SignIn\SignInRouteLoader;
use Silverback\ApiComponentsBundle\Mcp\SignIn\SignInUrls;
use Silverback\ApiComponentsBundle\Security\AdminRoles;
use Silverback\ApiComponentsBundle\Security\ClientAddressResolverInterface;
use Silverback\ApiComponentsBundle\Security\ClientIpAddressResolver;
use Silverback\ApiComponentsBundle\Security\RequestLimiter;
use Silverback\ApiComponentsBundle\Tests\Functional\TestBundle\Entity\User;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Config\FileLocator;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Exception\InvalidArgumentException;
use Symfony\Component\DependencyInjection\Loader\PhpFileLoader;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\RateLimiter\Storage\InMemoryStorage;
use Symfony\Component\Routing\RouteCollection;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorage;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Security\Core\Exception\AuthenticationCredentialsNotFoundException;
use Symfony\Component\Security\Core\Exception\AuthenticationException;
use Symfony\Component\Security\Core\Exception\BadCredentialsException;
use Symfony\Component\Security\Core\Role\RoleHierarchy;

#[CoversNamespace('Silverback\ApiComponentsBundle\Mcp\SignIn')]
final class SignInHttpTest extends SignInTestCase
{
    private const string UUID_REQUIREMENT = '[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}';

    public function test_authorize_stores_the_request_and_goes_only_to_the_front_end(): void
    {
        $action = $this->authorizeAction();
        $response = $action($this->authorizeRequest(['state' => str_repeat('a', 2000)]));
        $cookie = $response->headers->getCookies()[0];
        $id = substr($cookie->getName(), \strlen('__Host-cwa-assistant-'));

        self::assertSame(302, $response->getStatusCode());
        self::assertSame('https://www.example.com/_cwa/connect?request=' . $id, $response->headers->get('Location'));
        self::assertSame('no-referrer', $response->headers->get('Referrer-Policy'));
        self::assertSame([true, true, 'strict', '/', null], [$cookie->isSecure(), $cookie->isHttpOnly(), $cookie->getSameSite(), $cookie->getPath(), $cookie->getDomain()]);
        self::assertEqualsWithDelta(time() + 600, $cookie->getExpiresTime(), 2);
        $stored = $this->requests()->findUndecided($id, $cookie->getValue());
        self::assertSame(['https://claude.ai/client.json', 'Claude', 'claude.ai', 'https://claude.ai/callback', 'claude.ai', self::CHALLENGE, self::ENDPOINT], [$stored->clientId, $stored->clientName, $stored->clientHost, $stored->redirectUri, $stored->redirectHost, $stored->codeChallenge, $stored->resource]);
        self::assertSame(2000, \strlen((string) $stored->state));
        self::assertSame(302, $action($this->authorizeRequest(['state' => null]))->getStatusCode());
    }

    public static function invalidRequests(): iterable
    {
        yield 'response type' => [['response_type' => 'token'], 'The response_type must be code.'];
        yield 'redirect URI' => [['redirect_uri' => 'app://x'], 'The redirect_uri must be'];
        yield 'method' => [['code_challenge_method' => 'plain'], 'A code_challenge using S256 is required.'];
        yield 'challenge' => [['code_challenge' => self::CHALLENGE . 'a'], 'A code_challenge using S256 is required.'];
        yield 'resource' => [['resource' => 'https://api.example.com/'], 'The resource must be'];
        yield 'long state' => [['state' => str_repeat('a', 2001)], 'The state is not valid.'];
        yield 'unprintable state' => [['state' => "a\n"], 'The state is not valid.'];
        yield 'missing' => [['client_id' => null], 'The client_id is missing or is not text.'];
        yield 'a list' => [['state' => ['a']], 'The state is missing or is not text.'];
    }

    #[DataProvider('invalidRequests')]
    public function test_an_invalid_authorization_is_a_plain_page(array $query, string $expected): void
    {
        $response = $this->authorizeAction()($this->authorizeRequest($query));

        self::assertSame(400, $response->getStatusCode());
        self::assertStringStartsWith('This assistant could not be connected. ' . $expected, (string) $response->getContent());
        self::assertSame(['text/plain; charset=UTF-8', 'nosniff'], [$response->headers->get('Content-Type'), $response->headers->get('X-Content-Type-Options')]);
    }

    public function test_authorize_and_the_token_endpoint_are_limited_only_per_network(): void
    {
        $container = new ContainerBuilder();
        (new PhpFileLoader($container, new FileLocator(__DIR__ . '/../../../src/Resources/config')))->load('services_mcp_sign_in.php');
        $limits = static fn (string $name): array => array_map(static fn (Definition|Reference $argument): array|string => $argument instanceof Reference ? (string) $argument : $argument->getArgument(0), $container->getDefinition('silverback.api_components.mcp.sign_in.' . $name . '_limiter')->getArguments());

        self::assertSame([RequestLimiter::AUTHORIZE, ClientAddressResolverInterface::SERVICE_ID], $limits('authorize'));
        self::assertSame([RequestLimiter::TOKEN, ClientAddressResolverInterface::SERVICE_ID], $limits('token'));
    }

    public function test_the_default_resolver_answers_with_the_address_symfony_trusts(): void
    {
        $resolver = new ClientIpAddressResolver();
        $forwarded = Request::create('/', server: ['REMOTE_ADDR' => '10.0.0.1', 'HTTP_X_FORWARDED_FOR' => '203.0.113.9']);

        self::assertNull($resolver->resolve(new Request()));
        self::assertSame('10.0.0.1', $resolver->resolve($forwarded));
        Request::setTrustedProxies(['10.0.0.1'], Request::HEADER_X_FORWARDED_FOR);
        try {
            self::assertSame('203.0.113.9', $resolver->resolve($forwarded));
        } finally {
            Request::setTrustedProxies([], -1);
        }
    }

    public function test_the_address_comes_from_the_resolver_and_one_it_cannot_read_shares_one_key_per_endpoint(): void
    {
        $storage = new InMemoryStorage();
        $resolver = new class implements ClientAddressResolverInterface {
            public function resolve(Request $request): ?string
            {
                return $request->headers->get('X-Visitor');
            }
        };
        $limiter = static fn (string $endpoint): RequestLimiter => new RequestLimiter(new RateLimiterFactory(['id' => $endpoint, 'policy' => 'fixed_window', 'limit' => 1, 'interval' => '1 hour'], $storage), $resolver);
        $authorize = $limiter('authorize');
        $isRefused = static function (RequestLimiter $limiter, ?string $visitor): bool {
            try {
                $limiter->consume(Request::create('/', server: ['REMOTE_ADDR' => '192.0.2.1', ...(null === $visitor ? [] : ['HTTP_X_VISITOR' => $visitor])]));

                return false;
            } catch (HttpExceptionInterface) {
                return true;
            }
        };

        self::assertFalse($isRefused($authorize, '203.0.113.1'));
        self::assertTrue($isRefused($authorize, '203.0.113.1'));
        self::assertFalse($isRefused($authorize, '198.51.100.1'));
        self::assertFalse($isRefused($authorize, null));
        self::assertTrue($isRefused($authorize, 'not-an-address'));
        self::assertTrue($isRefused($authorize, ''));
        self::assertNotNull($storage->fetch('authorize-unknown'));
        self::assertFalse($isRefused($limiter('token'), 'not-an-address'));
        self::assertNotNull($storage->fetch('token-unknown'));
    }

    public function test_requests_are_limited_per_network(): void
    {
        $from = static fn (string $address): Request => Request::create('/', server: ['REMOTE_ADDR' => $address]);
        $isRefused = static function (RequestLimiter $limiter, Request $request): bool {
            try {
                $limiter->consume($request);

                return false;
            } catch (HttpExceptionInterface $exception) {
                self::assertSame(429, $exception->getStatusCode());
                self::assertGreaterThanOrEqual(1, $exception->getHeaders()['Retry-After']);

                return true;
            }
        };

        $perNetwork = self::limiter(1);
        self::assertFalse($isRefused($perNetwork, $from('2001:db8:1:1::1')));
        self::assertTrue($isRefused($perNetwork, $from('2001:db8:1:1:ffff::2')));
        self::assertFalse($isRefused($perNetwork, $from('2001:db8:1:2::1')));
        self::assertFalse($isRefused($perNetwork, $from('203.0.113.1')));
        self::assertFalse($isRefused($perNetwork, $from('203.0.113.2')));
        self::assertTrue($isRefused($perNetwork, $from('203.0.113.2')));

        $response = $this->authorizeAction(self::limiter(1));
        $response($this->authorizeRequest());
        $refused = $response($this->authorizeRequest());
        self::assertSame(429, $refused->getStatusCode());
        self::assertTrue($refused->headers->has('Retry-After'));
        $elsewhere = $this->authorizeRequest();
        $elsewhere->server->set('REMOTE_ADDR', '198.51.100.1');
        self::assertNotSame(429, $response($elsewhere)->getStatusCode());
    }

    public function test_a_refresh_is_limited_only_per_network_so_a_flood_elsewhere_never_blocks_it(): void
    {
        $action = new TokenAction(self::limiter(1), $this->server());
        $status = static function (string $address) use ($action): int {
            try {
                return $action(Request::create('/', 'POST', ['grant_type' => 'refresh_token', 'client_id' => 'https://claude.ai/client.json', 'refresh_token' => 'x'], server: ['REMOTE_ADDR' => $address]))->getStatusCode();
            } catch (HttpExceptionInterface $exception) {
                return $exception->getStatusCode();
            }
        };

        self::assertNotSame(429, $status('203.0.113.1'));
        self::assertSame(429, $status('203.0.113.1'));
        self::assertNotSame(429, $status('198.51.100.1'));
        self::assertNotSame(429, $status('2001:db8:1:1::1'));
    }

    public function test_the_token_action_passes_on_text_and_returns_the_answer(): void
    {
        $action = new TokenAction(self::limiter(), $this->server());
        $response = $action(Request::create('/', 'POST', ['grant_type' => 'authorization_code', 'client_id' => 'https://claude.ai/client.json', 'code' => $this->createCode(), 'code_verifier' => self::VERIFIER, 'redirect_uri' => 'https://claude.ai/callback', 'resource' => self::ENDPOINT]));

        self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());
        self::assertStringContainsString('application/json', (string) $response->headers->get('Content-Type'));
        self::assertArrayHasKey('access_token', json_decode((string) $response->getContent(), true));
        self::assertSame(400, $action(Request::create('/', 'POST', ['grant_type' => ['a']]))->getStatusCode());
    }

    public function test_the_screens_work_from_approval_to_removal(): void
    {
        [$requestAction, $connectionsAction] = $this->screens();
        $request = $this->createRequest('http://localhost:5000/callback');
        $http = $this->browserRequest($request->id);
        $read = self::json($requestAction->read($http, $request->id));
        self::assertSame(['id' => $request->id, 'status' => 'pending', 'clientName' => 'Claude', 'clientHost' => 'claude.ai', 'redirectHost' => 'localhost:5000', 'redirectUri' => 'http://localhost:5000/callback', 'permissions' => ['content:read', 'content:draft'], 'liveChangesOffered' => true, 'expiresAt' => $request->expiresAt->format(\DATE_ATOM), 'csrfToken' => (new CsrfTokens('secret'))->forRequest($request, $this->user)], $read);
        $redirectUrl = self::json($requestAction->decide($this->browserRequest($request->id, ['approved' => true, 'csrfToken' => $read['csrfToken']]), $request->id))['redirectUrl'];
        self::assertStringStartsWith('http://localhost:5000/callback?code=', $redirectUrl);
        parse_str((string) parse_url($redirectUrl, \PHP_URL_QUERY), $query);
        $this->server()->issueTokens(['grant_type' => 'authorization_code', 'client_id' => 'https://claude.ai/client.json', 'code' => $query['code'], 'code_verifier' => self::VERIFIER, 'redirect_uri' => 'http://localhost:5000/callback']);

        $settings = self::json($connectionsAction->read());
        $connection = $this->entityManager->getRepository(AssistantConnection::class)->findAll()[0];
        self::assertSame([
            '@id' => '/_api/_/assistant_connections',
            '@type' => 'AssistantConnections',
            'endpoint' => self::ENDPOINT,
            'csrfToken' => (new CsrfTokens('secret'))->forSettings($this->user),
            'liveChangesOffered' => true,
            'connections' => [['@id' => '/_api/_/assistant_connections/' . $connection->getId(), 'clientName' => 'Claude', 'clientHost' => 'claude.ai', 'redirectHost' => 'localhost:5000', 'redirectUri' => 'http://localhost:5000/callback', 'permissions' => ['content:read', 'content:draft'], 'liveChanges' => false, 'createdAt' => $connection->createdAt->format(\DATE_ATOM), 'lastUsedAt' => null]],
            'allowedHosts' => [['@id' => null, 'host' => 'claude.ai', 'builtIn' => true]],
        ], $settings);

        $id = (string) $connection->getId();
        self::assertSame(422, $connectionsAction->update($this->browserRequest('', ['csrfToken' => $settings['csrfToken']]), $id)->getStatusCode());
        self::assertSame(422, $connectionsAction->update($this->browserRequest('', ['liveChanges' => true, 'password' => 'wrong', 'csrfToken' => $settings['csrfToken']]), $id)->getStatusCode());
        self::assertSame([403, 'csrf'], self::refusalOf(fn () => $connectionsAction->update($this->browserRequest('', ['liveChanges' => true, 'password' => 'password', 'csrfToken' => 'wrong'], method: 'PATCH'), $id)));
        foreach (['application/merge-patch+jsonx', 'application/ld+json'] as $type) {
            self::assertSame(415, self::statusOf(fn () => $connectionsAction->update($this->browserRequest('', ['liveChanges' => false, 'csrfToken' => $settings['csrfToken']], $type, method: 'PATCH'), $id)), $type);
        }
        self::assertFalse(self::json($connectionsAction->update($this->browserRequest('', ['liveChanges' => false, 'csrfToken' => $settings['csrfToken']], 'application/merge-patch+json; charset=utf-8', method: 'PATCH'), $id))['liveChanges']);
        self::assertSame(404, self::statusOf(fn () => $connectionsAction->update($this->browserRequest('', ['liveChanges' => true, 'password' => 'password', 'csrfToken' => $settings['csrfToken']]), '00000000-0000-4000-8000-000000000000')));
        $on = self::json($connectionsAction->update($this->browserRequest('', ['liveChanges' => true, 'password' => 'password', 'csrfToken' => $settings['csrfToken']]), $id));
        self::assertSame([true, ['content:read', 'content:draft', 'content:live']], [$on['liveChanges'], $on['permissions']]);
        self::assertTrue($this->entityManager->find(AssistantConnection::class, $id)->liveChanges);
        $off = self::json($connectionsAction->update($this->browserRequest('', ['liveChanges' => false, 'csrfToken' => $settings['csrfToken']]), $id));
        self::assertSame([false, ['content:read', 'content:draft']], [$off['liveChanges'], $off['permissions']]);
        self::assertSame(array_keys($settings['connections'][0]), array_keys($off));

        $added = $connectionsAction->addHost($this->browserRequest('', ['host' => 'Other.example', 'csrfToken' => $settings['csrfToken']]));
        self::assertSame(201, $added->getStatusCode());
        $host = self::json($added);
        self::assertSame(['other.example', false], [$host['host'], $host['builtIn']]);
        self::assertSame($host, self::json($connectionsAction->read())['allowedHosts'][1]);
        foreach (['other.example' => 'This host is already allowed.', 'https://x' => 'Enter a host such as assistant.example, with no https://, path, wildcard or IP address.'] as $invalid => $message) {
            $refused = $connectionsAction->addHost($this->browserRequest('', ['host' => $invalid, 'csrfToken' => $settings['csrfToken']]));
            self::assertSame(422, $refused->getStatusCode());
            self::assertSame(['title' => 'An error occurred', 'status' => 422, 'detail' => 'host: ' . $message, 'violations' => [['propertyPath' => 'host', 'message' => $message]]], self::json($refused));
        }
        self::assertSame(204, $connectionsAction->removeHost(basename($host['@id']))->getStatusCode());
        self::assertSame(204, $connectionsAction->disconnect((string) $connection->getId())->getStatusCode());
        self::assertSame(404, self::statusOf(static fn () => $connectionsAction->removeHost(basename($host['@id']))));
        self::assertSame(404, self::statusOf(static fn () => $connectionsAction->disconnect((string) $connection->getId())));
    }

    public function test_a_decision_is_refused_for_the_right_reason(): void
    {
        [$action, $connectionsAction] = $this->screens();
        $request = $this->createRequest();
        $token = (new CsrfTokens('secret'))->forRequest($request, $this->user);
        $decide = fn (mixed $body, string $id, string $type = 'application/json; charset=utf-8', string $secret = 'browser'): int => self::statusOf(fn () => $action->decide($this->browserRequest($id, $body, $type, $secret), $id));

        self::assertSame(415, $decide(['approved' => true, 'csrfToken' => $token], $request->id, 'application/json+x'));
        self::assertSame(422, $decide('text', $request->id));
        self::assertSame(422, $decide(['approved' => 1, 'csrfToken' => $token], $request->id));
        self::assertSame(422, $decide(['approved' => true], $request->id));
        self::assertSame([403, 'csrf'], self::refusalOf(fn () => $action->decide($this->browserRequest($request->id, ['approved' => true, 'csrfToken' => 'wrong']), $request->id)));
        self::assertSame([403, 'csrf'], self::refusalOf(fn () => $action->decide($this->browserRequest($request->id, ['approved' => true, 'csrfToken' => (new CsrfTokens('secret'))->forRequest($request, $this->createUser('other'))]), $request->id)));
        self::assertSame(404, $decide(['approved' => true, 'csrfToken' => $token], $request->id, secret: 'another'));
        self::assertSame([403, 'csrf'], self::refusalOf(fn () => $connectionsAction->addHost($this->browserRequest('', ['host' => 'a.example', 'csrfToken' => $token]))));
        self::assertSame(415, self::statusOf(fn () => $connectionsAction->addHost($this->browserRequest('', ['host' => 'a.example', 'csrfToken' => (new CsrfTokens('secret'))->forSettings($this->user)], 'application/merge-patch+json'))));
        self::assertSame(422, self::statusOf(fn () => $connectionsAction->addHost($this->browserRequest('', ['host' => 'a.example']))));
        self::assertStringContainsString('error=access_denied', self::json($action->decide($this->browserRequest($request->id, ['approved' => false, 'csrfToken' => $token]), $request->id))['redirectUrl']);
        self::assertSame(0, $this->rows(AssistantConnection::class));

        $foreign = $this->createRequest('https://other.example/callback');
        $token = (new CsrfTokens('secret'))->forRequest($foreign, $this->user);
        $refusal = $action->decide($this->browserRequest($foreign->id, ['approved' => false, 'csrfToken' => $token]), $foreign->id);
        self::assertSame([409, ['status' => 'host_not_allowed', 'redirectHost' => 'other.example']], [$refusal->getStatusCode(), self::json($refusal)]);
        $this->allowedHosts()->add($this->user, 'other.example');
        $this->entityManager->clear();
        self::assertSame(['id' => $foreign->id, 'status' => 'host_not_allowed', 'redirectHost' => 'other.example'], self::json($action->read($this->browserRequest($foreign->id), $foreign->id)));
        self::assertSame(409, $action->decide($this->browserRequest($foreign->id, ['approved' => true, 'csrfToken' => $token]), $foreign->id)->getStatusCode());
    }

    public function test_the_screens_refuse_anyone_but_a_signed_in_editor(): void
    {
        $tokens = [
            'nobody' => [null, true],
            'an assistant' => [new AssistantToken($this->user, 'assistant', ['ROLE_ADMIN']), true],
            'not an editor' => [new UsernamePasswordToken($this->user, 'main'), false],
            'a deleted user' => [new UsernamePasswordToken(new User(), 'main'), true],
        ];
        foreach ($tokens as $name => [$token, $isGranted]) {
            if ('a deleted user' === $name) {
                $deleted = $this->createUser('deleted');
                $token = new UsernamePasswordToken(clone $deleted, 'main');
                $this->entityManager->remove($deleted);
                $this->entityManager->flush();
            }
            try {
                $this->admin($token, $isGranted)->get();
                self::fail($name);
            } catch (AccessDeniedException $exception) {
                self::assertSame('Access Denied.', $exception->getMessage());
            }
        }
        self::assertSame($this->user, $this->admin(new UsernamePasswordToken(clone $this->user, 'main'), true)->get());
    }

    public function test_the_authenticator_accepts_only_its_tokens_and_only_at_the_endpoint(): void
    {
        $authenticator = new AssistantAuthenticator($this->connections(), new SignInChallenge(self::urls()));
        $token = $this->redeem($this->createCode())['access_token'];
        $request = static function (?string $authorization, string $route = SignInUrls::ENDPOINT_ROUTE): Request {
            $request = Request::create('/mcp', server: null === $authorization ? [] : ['HTTP_AUTHORIZATION' => $authorization]);
            $request->attributes->set('_route', $route);

            return $request;
        };

        $accepted = $request('Bearer ' . $token);
        self::assertTrue($authenticator->supports($accepted));
        $passport = $authenticator->authenticate($accepted);
        $securityToken = $authenticator->createToken($passport, 'assistant');
        self::assertInstanceOf(AssistantToken::class, $securityToken);
        self::assertSame([$this->user, ['ROLE_ADMIN']], [$securityToken->getUser(), $securityToken->getRoleNames()]);
        self::assertNull($authenticator->onAuthenticationSuccess($accepted, $securityToken, 'assistant'));
        $this->entityManager->clear();
        self::assertNotNull($this->entityManager->getRepository(AssistantConnection::class)->findAll()[0]->lastUsedAt);

        $refusals = [];
        foreach ([$request(null), $request('Basic ' . $token), $request($token), $request('Bearer ' . $token . 'x'), $request('Bearer abc'), $request('Bearer ' . $token, 'api_pages'), $request('bearer ' . $token . "\n"), $request('Bearer')] as $refused) {
            try {
                $authenticator->authenticate($refused);
                self::fail();
            } catch (AuthenticationException $exception) {
                $refusals[] = $exception::class;
            }
        }
        self::assertSame([AuthenticationCredentialsNotFoundException::class, AuthenticationCredentialsNotFoundException::class, AuthenticationCredentialsNotFoundException::class, BadCredentialsException::class, BadCredentialsException::class, BadCredentialsException::class, BadCredentialsException::class, AuthenticationCredentialsNotFoundException::class], $refusals);
        $metadata = 'resource_metadata="https://api.example.com/.well-known/oauth-protected-resource/_api/mcp", scope="content:read content:draft"';
        $response = $authenticator->onAuthenticationFailure($request('Bearer abc'), new AuthenticationException());
        self::assertSame([401, 'Bearer error="invalid_token", ' . $metadata], [$response->getStatusCode(), $response->headers->get('WWW-Authenticate')]);
        self::assertSame('no-store, private', $response->headers->get('Cache-Control'));
        self::assertSame('Bearer ' . $metadata, $authenticator->onAuthenticationFailure($request(null), new AuthenticationException())->headers->get('WWW-Authenticate'));
    }

    public function test_the_authenticator_refuses_a_user_who_must_set_up_two_factor_and_has_not(): void
    {
        $authenticator = new AssistantAuthenticator($this->connections(), new SignInChallenge(self::urls()), new TwoFactorPolicy(new RoleHierarchy(AdminRoles::HIERARCHY), ['ROLE_CMS_ADMIN'], true, 30, false, true));
        $request = Request::create('/mcp', server: ['HTTP_AUTHORIZATION' => 'Bearer ' . $this->redeem($this->createCode())['access_token']]);
        $request->attributes->set('_route', SignInUrls::ENDPOINT_ROUTE);

        try {
            $authenticator->authenticate($request);
            self::fail();
        } catch (AuthenticationException) {
        }

        $this->user->setTwoFactorEnabled(true);
        self::assertSame($this->user, $authenticator->authenticate($request)->getUser());
    }

    public function test_the_authenticator_lets_in_a_user_whose_skip_of_two_factor_set_up_is_in_force(): void
    {
        $registry = $this->createStub(ManagerRegistry::class);
        $registry->method('getManagerForClass')->willReturn(null);
        $policy = new TwoFactorPolicy(new RoleHierarchy(AdminRoles::HIERARCHY), ['ROLE_CMS_ADMIN'], true, 30, false, true, new TwoFactorSetupSkip($registry, new MockClock(), 30));
        $authenticator = new AssistantAuthenticator($this->connections(), new SignInChallenge(self::urls()), $policy);
        $request = Request::create('/mcp', server: ['HTTP_AUTHORIZATION' => 'Bearer ' . $this->redeem($this->createCode())['access_token']]);
        $request->attributes->set('_route', SignInUrls::ENDPOINT_ROUTE);
        $this->user->setTwoFactorSetupSkippedAt(new \DateTimeImmutable('-1 day'));

        self::assertSame($this->user, $authenticator->authenticate($request)->getUser());
    }

    public function test_the_endpoint_is_closed_to_the_normal_sign_in_even_without_its_own_firewall(): void
    {
        $answer = function (string $route, ?object $token, bool $isGranted): ?Response {
            $request = Request::create('/mcp');
            $request->attributes->set('_route', $route);
            $event = new RequestEvent($this->createStub(HttpKernelInterface::class), $request, HttpKernelInterface::MAIN_REQUEST);
            $this->listener($token, $isGranted)->onKernelRequest($event);

            return $event->getResponse();
        };
        $normal = new UsernamePasswordToken($this->user, 'main');
        $assistant = new AssistantToken($this->user, 'assistant', []);

        self::assertNull($answer('other', null, false));
        self::assertSame(401, $answer(SignInUrls::ENDPOINT_ROUTE, null, true)?->getStatusCode());
        self::assertSame(401, $answer(SignInUrls::ENDPOINT_ROUTE, $normal, true)?->getStatusCode());
        self::assertNull($answer(SignInUrls::ENDPOINT_ROUTE, $assistant, true));
        $forbidden = $answer(SignInUrls::ENDPOINT_ROUTE, $assistant, false);
        self::assertSame([403, 'no-store, private'], [$forbidden?->getStatusCode(), $forbidden?->headers->get('Cache-Control')]);
    }

    public function test_only_the_sign_in_responses_are_made_private(): void
    {
        foreach ([true, false] as $isSignIn) {
            $request = Request::create('/');
            $isSignIn && $request->attributes->set(SignInRouteLoader::ROUTE_ATTRIBUTE, true);
            $response = new Response(headers: ['Cache-Control' => 'public']);
            $this->listener(null, false)->onKernelResponse(new ResponseEvent($this->createStub(HttpKernelInterface::class), $request, HttpKernelInterface::MAIN_REQUEST, $response));
            self::assertSame($isSignIn ? 'no-store, private' : 'public', $response->headers->get('Cache-Control'));
        }
    }

    public function test_discovery_answers_only_at_the_paths_of_this_endpoint(): void
    {
        $action = new DiscoveryAction(self::urls());

        self::assertSame(['resource' => self::ENDPOINT, 'authorization_servers' => ['https://api.example.com/_api'], 'scopes_supported' => ['content:read', 'content:draft'], 'bearer_methods_supported' => ['header']], self::json($action->resource('/_api/mcp')));
        self::assertSame([
            'issuer' => 'https://api.example.com/_api',
            'authorization_endpoint' => 'https://api.example.com/_api/_/assistant_oauth/authorize',
            'token_endpoint' => 'https://api.example.com/_api/_/assistant_oauth/token',
            'scopes_supported' => ['content:read', 'content:draft'],
            'response_types_supported' => ['code'],
            'response_modes_supported' => ['query'],
            'grant_types_supported' => ['authorization_code', 'refresh_token'],
            'token_endpoint_auth_methods_supported' => ['none'],
            'code_challenge_methods_supported' => ['S256'],
            'client_id_metadata_document_supported' => true,
            'authorization_response_iss_parameter_supported' => true,
        ], self::json($action->server('/_api')));
        self::assertSame(404, self::statusOf(static fn () => $action->resource('')));
        self::assertSame(404, self::statusOf(static fn () => $action->server('/_api/mcp')));
    }

    public function test_the_routes_exist_only_when_enabled(): void
    {
        $off = new SignInRouteLoader(false);
        $on = new SignInRouteLoader(true);

        self::assertCount(0, $off->load());
        self::assertCount(0, $off->loadDiscovery());
        self::assertCount(1, $off->load()->getResources());
        self::assertSame([
            SignInRouteLoader::AUTHORIZE => [['GET'], '/_/assistant_oauth/authorize', [], ['_controller' => AuthorizeAction::class, '_format' => 'json', SignInRouteLoader::ROUTE_ATTRIBUTE => true]],
            SignInRouteLoader::TOKEN => [['POST'], '/_/assistant_oauth/token', [], ['_controller' => TokenAction::class, '_format' => 'json', SignInRouteLoader::ROUTE_ATTRIBUTE => true]],
            SignInRouteLoader::REQUEST => [['GET'], '/_/assistant_authorization_requests/{id}', ['id' => '[A-Za-z0-9_-]+'], ['_controller' => AuthorizationRequestAction::class . '::read', '_format' => 'json', SignInRouteLoader::ROUTE_ATTRIBUTE => true]],
            SignInRouteLoader::DECISION => [['POST'], '/_/assistant_authorization_requests/{id}/decision', ['id' => '[A-Za-z0-9_-]+'], ['_controller' => AuthorizationRequestAction::class . '::decide', '_format' => 'json', SignInRouteLoader::ROUTE_ATTRIBUTE => true]],
            SignInRouteLoader::CONNECTIONS => [['GET'], '/_/assistant_connections', [], ['_controller' => ConnectionsAction::class . '::read', '_format' => 'json', SignInRouteLoader::ROUTE_ATTRIBUTE => true]],
            SignInRouteLoader::CONNECTION => [['DELETE'], '/_/assistant_connections/{id}', ['id' => self::UUID_REQUIREMENT], ['_controller' => ConnectionsAction::class . '::disconnect', '_format' => 'json', SignInRouteLoader::ROUTE_ATTRIBUTE => true]],
            'api_components_assistant_connection_update' => [['PATCH'], '/_/assistant_connections/{id}', ['id' => self::UUID_REQUIREMENT], ['_controller' => ConnectionsAction::class . '::update', '_format' => 'json', SignInRouteLoader::ROUTE_ATTRIBUTE => true]],
            'api_components_assistant_allowed_hosts' => [['POST'], '/_/assistant_allowed_hosts', [], ['_controller' => ConnectionsAction::class . '::addHost', '_format' => 'json', SignInRouteLoader::ROUTE_ATTRIBUTE => true]],
            SignInRouteLoader::ALLOWED_HOST => [['DELETE'], '/_/assistant_allowed_hosts/{id}', ['id' => self::UUID_REQUIREMENT], ['_controller' => ConnectionsAction::class . '::removeHost', '_format' => 'json', SignInRouteLoader::ROUTE_ATTRIBUTE => true]],
        ], self::routeSummary($on->load()));
        self::assertSame([
            'api_components_assistant_resource_metadata' => [['GET'], '/.well-known/oauth-protected-resource{path}', ['path' => '(?:/.*)?'], ['_controller' => DiscoveryAction::class . '::resource', '_format' => 'json', SignInRouteLoader::ROUTE_ATTRIBUTE => true]],
            'api_components_assistant_server_metadata' => [['GET'], '/.well-known/oauth-authorization-server{path}', ['path' => '(?:/.*)?'], ['_controller' => DiscoveryAction::class . '::server', '_format' => 'json', SignInRouteLoader::ROUTE_ATTRIBUTE => true]],
        ], self::routeSummary($on->loadDiscovery()));
    }

    /**
     * @return array<string, array{list<string>, string, array<string, string>, array<string, mixed>}>
     */
    private static function routeSummary(RouteCollection $routes): array
    {
        $summary = [];
        foreach ($routes->all() as $name => $route) {
            $summary[$name] = [$route->getMethods(), $route->getPath(), $route->getRequirements(), $route->getDefaults()];
        }

        return $summary;
    }

    public function test_an_origin_that_is_not_configured_is_an_error_and_never_taken_from_the_request(): void
    {
        foreach ([null, '', 'https://api.example.com/path', 'api.example.com'] as $origin) {
            try {
                (new SignInUrls(self::router(), $origin, null, '/x'))->endpoint();
                self::fail();
            } catch (InvalidArgumentException $exception) {
                self::assertSame('silverback_api_components.mcp.api_origin must be a scheme and host with an optional port.', $exception->getMessage());
            }
        }

        $this->expectExceptionMessage('silverback_api_components.mcp.front_end_origin must be');
        (new SignInUrls(self::router(), 'https://api.example.com', null, '/x'))->connect('a');
    }

    /**
     * @return array{AuthorizationRequestAction, ConnectionsAction}
     */
    private function screens(): array
    {
        $admin = $this->admin(new UsernamePasswordToken($this->user, 'main'), true);

        return [
            new AuthorizationRequestAction($admin, $this->requests(), $this->allowedHosts(), $this->connections(), new CsrfTokens('secret'), $this->server(), $this->liveChangesGrant()),
            new ConnectionsAction($admin, $this->allowedHosts(), $this->connections(), new CsrfTokens('secret'), self::urls(), self::router(), $this->liveChangesGrant()),
        ];
    }

    private function admin(?object $token, bool $isGranted): SignedInAdmin
    {
        return new SignedInAdmin(self::storage($token), $this->checker($isGranted), $this->entityManager, User::class);
    }

    private function listener(?object $token, bool $isGranted): SignInRequestListener
    {
        return new SignInRequestListener(self::storage($token), $this->checker($isGranted), new SignInChallenge(self::urls()));
    }

    private static function storage(?object $token): TokenStorage
    {
        $storage = new TokenStorage();
        $storage->setToken($token);

        return $storage;
    }

    private function checker(bool $isGranted): AuthorizationCheckerInterface
    {
        $checker = $this->createStub(AuthorizationCheckerInterface::class);
        $checker->method('isGranted')->willReturnCallback(static fn (mixed $attribute): bool => $isGranted && 'ROLE_CMS_ADMIN' === $attribute);

        return $checker;
    }

    private static function limiter(int $perNetwork = 100): RequestLimiter
    {
        return new RequestLimiter(new RateLimiterFactory(['id' => 'network', 'policy' => 'fixed_window', 'limit' => $perNetwork, 'interval' => '1 hour'], new InMemoryStorage()), new ClientIpAddressResolver());
    }

    private function authorizeAction(?RequestLimiter $limiter = null): AuthorizeAction
    {
        $client = new MockHttpClient(static fn (): MockResponse => new MockResponse(json_encode(['client_id' => 'https://claude.ai/client.json', 'client_name' => 'Claude', 'redirect_uris' => ['https://claude.ai/callback']])));

        return new AuthorizeAction($limiter ?? self::limiter(), new ClientMetadataFetcher($client), $this->requests(), self::urls());
    }

    private function authorizeRequest(array $query = []): Request
    {
        return Request::create('/', parameters: array_filter($query + ['response_type' => 'code', 'client_id' => 'https://claude.ai/client.json', 'redirect_uri' => 'https://claude.ai/callback', 'code_challenge' => self::CHALLENGE, 'code_challenge_method' => 'S256', 'resource' => self::ENDPOINT, 'state' => 'state'], static fn (mixed $value): bool => null !== $value));
    }

    private function browserRequest(string $id, mixed $body = null, string $contentType = 'application/json', string $secret = 'browser', string $method = 'POST'): Request
    {
        return Request::create('/', $method, cookies: [AuthorizeAction::COOKIE_PREFIX . $id => $secret], server: ['CONTENT_TYPE' => $contentType], content: json_encode($body));
    }

    /**
     * @return array{int, mixed}
     */
    private static function refusalOf(\Closure $call): array
    {
        $response = $call();

        return [$response->getStatusCode(), 'application/problem+json' === $response->headers->get('Content-Type') ? json_decode((string) $response->getContent(), true)['reason'] ?? null : null];
    }

    private static function statusOf(\Closure $call): int
    {
        try {
            return $call()->getStatusCode();
        } catch (HttpExceptionInterface $exception) {
            return $exception->getStatusCode();
        }
    }
}
