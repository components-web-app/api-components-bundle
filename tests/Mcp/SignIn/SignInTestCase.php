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

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Types\Type;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\Events;
use Doctrine\ORM\ORMSetup;
use Doctrine\ORM\Tools\SchemaTool;
use Doctrine\Persistence\ManagerRegistry;
use Lexik\Bundle\JWTAuthenticationBundle\Security\Http\Cookie\JWTCookieProvider;
use Nyholm\Psr7\Factory\Psr17Factory;
use PHPUnit\Framework\TestCase;
use Ramsey\Uuid\Doctrine\UuidType;
use Silverback\ApiComponentsBundle\Action\Sso\SsoRouteLoader;
use Silverback\ApiComponentsBundle\AttributeReader\PublishableAttributeReader;
use Silverback\ApiComponentsBundle\Helper\Publishable\PublishableStatusChecker;
use Silverback\ApiComponentsBundle\Helper\Sso\SsoProof;
use Silverback\ApiComponentsBundle\Helper\TwoFactor\SignedTokens;
use Silverback\ApiComponentsBundle\Mcp\SignIn\AllowedHosts;
use Silverback\ApiComponentsBundle\Mcp\SignIn\AuthorizationRequests;
use Silverback\ApiComponentsBundle\Mcp\SignIn\ClientMetadata;
use Silverback\ApiComponentsBundle\Mcp\SignIn\Connections;
use Silverback\ApiComponentsBundle\Mcp\SignIn\Entity\AssistantAllowedHost;
use Silverback\ApiComponentsBundle\Mcp\SignIn\Entity\AssistantAuthorizationRequest;
use Silverback\ApiComponentsBundle\Mcp\SignIn\Entity\AssistantConnection;
use Silverback\ApiComponentsBundle\Mcp\SignIn\Entity\AssistantCredential;
use Silverback\ApiComponentsBundle\Mcp\SignIn\EventListener\UserAssociationListener;
use Silverback\ApiComponentsBundle\Mcp\SignIn\LiveChangesGrant;
use Silverback\ApiComponentsBundle\Mcp\SignIn\OAuth\AssistantOAuthServer;
use Silverback\ApiComponentsBundle\Mcp\SignIn\OAuth\OAuthStorage;
use Silverback\ApiComponentsBundle\Mcp\SignIn\RedirectUri;
use Silverback\ApiComponentsBundle\Mcp\SignIn\SignInRouteLoader;
use Silverback\ApiComponentsBundle\Mcp\SignIn\SignInUrls;
use Silverback\ApiComponentsBundle\Security\AdminRoles;
use Silverback\ApiComponentsBundle\Security\PasswordAttemptLimiter;
use Silverback\ApiComponentsBundle\Security\UserChecker;
use Silverback\ApiComponentsBundle\Tests\Functional\TestBundle\Entity\User;
use Silverback\ApiComponentsBundle\Tests\Security\AttemptCounterDatabase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\Routing\Generator\UrlGenerator;
use Symfony\Component\Routing\RequestContext;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Symfony\Component\Security\Core\Role\RoleHierarchy;

abstract class SignInTestCase extends TestCase
{
    protected const string ENDPOINT = 'https://api.example.com/_api/mcp';
    protected const string VERIFIER = 'dBjftJeZ4CVP-mB92K27uhbUJU1p1r_wW1gFWFOEjXk';
    protected const string CHALLENGE = 'E9Melhoa2OwvFrEMTJguCHaoeK1t8URWbuGJSstw-cM';

    protected MockClock $clock;
    protected EntityManager $entityManager;
    protected User $user;
    protected RequestStack $requestStack;

    protected function setUp(): void
    {
        $this->clock = new MockClock();
        $this->requestStack = new RequestStack();
        if (!Type::hasType('uuid')) {
            Type::addType('uuid', UuidType::class);
        }
        $this->entityManager = self::entityManager(DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]));
        $this->entityManager->getConnection()->executeStatement('PRAGMA foreign_keys = ON');
        (new SchemaTool($this->entityManager))->createSchema(array_map($this->entityManager->getClassMetadata(...), [User::class, AssistantAuthorizationRequest::class, AssistantConnection::class, AssistantCredential::class, AssistantAllowedHost::class]));
        $this->user = $this->createUser('editor');
    }

    protected static function entityManager(Connection $connection): EntityManager
    {
        $configuration = ORMSetup::createAttributeMetadataConfig([__DIR__ . '/../../../src/Mcp/SignIn/Entity', __DIR__ . '/../../../src/Entity/User', __DIR__ . '/../../Functional/TestBundle/Entity'], true);
        $configuration->enableNativeLazyObjects(true);
        $entityManager = new EntityManager($connection, $configuration);
        $entityManager->getEventManager()->addEventListener(Events::loadClassMetadata, new UserAssociationListener(User::class));

        return $entityManager;
    }

    protected function createUser(string $username): User
    {
        $user = new User();
        $user->setUsername($username)->setEmailAddress($username . '@example.com')->setPassword('hash')->setRoles(['ROLE_ADMIN'])->setEnabled(true)->setEmailAddressVerified(true);
        $this->entityManager->persist($user);
        $this->entityManager->flush();

        return $user;
    }

    protected static function router(): UrlGenerator
    {
        $routes = (new SignInRouteLoader(true))->load();
        $routes->add(SignInUrls::ENDPOINT_ROUTE, new Route('/mcp'));
        $routes->addPrefix('/_api');

        return new UrlGenerator($routes, new RequestContext(host: 'attacker.example'));
    }

    protected static function urls(): SignInUrls
    {
        return new SignInUrls(self::router(), 'https://api.example.com', 'https://www.example.com', '/_cwa/connect');
    }

    protected function allowedHosts(?EntityManager $entityManager = null): AllowedHosts
    {
        return new AllowedHosts($entityManager ?? $this->entityManager, ['claude.ai']);
    }

    protected function connections(?EntityManager $entityManager = null): Connections
    {
        return new Connections($entityManager ?? $this->entityManager, $this->clock, $this->allowedHosts($entityManager), new UserChecker(), new RoleHierarchy(AdminRoles::HIERARCHY), self::urls());
    }

    protected function liveChangesGrant(bool $isEnabled = true, bool $isGranted = true, bool $mayEditDrafts = false): LiveChangesGrant
    {
        $registry = $this->createStub(ManagerRegistry::class);
        $checker = $this->createStub(AuthorizationCheckerInterface::class);
        $checker->method('isGranted')->willReturnCallback(static fn (mixed $attribute): bool => $isGranted || ($mayEditDrafts && 'publish' !== (string) $attribute));
        $hasher = $this->createStub(UserPasswordHasherInterface::class);
        $hasher->method('isPasswordValid')->willReturnCallback(static fn (object $user, string $password): bool => 'password' === $password);

        return new LiveChangesGrant(new PublishableStatusChecker($registry, new PublishableAttributeReader($registry), $checker, 'draft', 'publish'), $hasher, new PasswordAttemptLimiter(AttemptCounterDatabase::inMemoryCounter()), $isEnabled, null, $this->ssoProof());
    }

    protected function ssoProof(): SsoProof
    {
        $routes = new RouteCollection();
        $routes->add(SsoRouteLoader::PROVIDERS, new Route('/sso/providers'));

        return new SsoProof(new SignedTokens('secret', $this->clock), new UrlGenerator($routes, new RequestContext()), new JWTCookieProvider('api_components'), $this->clock, $this->requestStack);
    }

    /**
     * @return array<array-key, mixed>
     */
    protected static function json(Response $response): array
    {
        return json_decode((string) $response->getContent(), true, 512, \JSON_THROW_ON_ERROR);
    }

    protected function requests(?EntityManager $entityManager = null): AuthorizationRequests
    {
        return new AuthorizationRequests($entityManager ?? $this->entityManager, $this->clock);
    }

    protected function server(?EntityManager $entityManager = null): AssistantOAuthServer
    {
        return new AssistantOAuthServer(new OAuthStorage($this->connections($entityManager)), self::urls(), new Psr17Factory(), new Psr17Factory(), 'secret');
    }

    protected function createRequest(string $redirectUri = 'https://claude.ai/callback', string $secret = 'browser', ?string $state = 'state'): AssistantAuthorizationRequest
    {
        return $this->requests()->create($secret, new ClientMetadata('https://claude.ai/client.json', 'Claude', 'claude.ai'), RedirectUri::fromString($redirectUri), self::CHALLENGE, $state, self::ENDPOINT);
    }

    protected function createCode(): string
    {
        $request = $this->createRequest();
        parse_str((string) parse_url($this->server()->approve($request, $this->connections()->create($this->user, $request)), \PHP_URL_QUERY), $query);

        return $query['code'];
    }

    /**
     * @return array<string, mixed>
     */
    protected function redeem(string $code, ?AssistantOAuthServer $server = null): array
    {
        return self::decode(($server ?? $this->server())->issueTokens(['grant_type' => 'authorization_code', 'client_id' => 'https://claude.ai/client.json', 'code' => $code, 'code_verifier' => self::VERIFIER, 'redirect_uri' => 'https://claude.ai/callback', 'scope' => 'anything', 'client_secret' => 'ignored']));
    }

    /**
     * @return array<string, mixed>
     */
    protected static function decode(\Psr\Http\Message\ResponseInterface $response): array
    {
        return json_decode((string) $response->getBody(), true, 512, \JSON_THROW_ON_ERROR);
    }

    protected function rows(string $class): int
    {
        return $this->entityManager->getRepository($class)->count();
    }
}
