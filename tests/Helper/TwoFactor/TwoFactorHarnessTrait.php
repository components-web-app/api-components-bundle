<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Tests\Helper\TwoFactor;

use Doctrine\ORM\EntityManager;
use Doctrine\ORM\Tools\SchemaTool;
use Lexik\Bundle\JWTAuthenticationBundle\Security\Http\Authentication\AuthenticationSuccessHandler;
use Lexik\Bundle\JWTAuthenticationBundle\Security\Http\Cookie\JWTCookieProvider;
use Lexik\Bundle\JWTAuthenticationBundle\Services\JWTTokenManagerInterface;
use Silverback\ApiComponentsBundle\Action\Sso\SsoRouteLoader;
use Silverback\ApiComponentsBundle\Entity\Security\AttemptCount;
use Silverback\ApiComponentsBundle\Entity\TwoFactor\TwoFactorPasskey;
use Silverback\ApiComponentsBundle\Entity\TwoFactor\TwoFactorRecoveryCode;
use Silverback\ApiComponentsBundle\Entity\User\AbstractUser;
use Silverback\ApiComponentsBundle\Helper\Sso\SsoProof;
use Silverback\ApiComponentsBundle\Helper\TwoFactor\FailedCodeLimiter;
use Silverback\ApiComponentsBundle\Helper\TwoFactor\Passkeys;
use Silverback\ApiComponentsBundle\Helper\TwoFactor\SecondFactor;
use Silverback\ApiComponentsBundle\Helper\TwoFactor\SecretBox;
use Silverback\ApiComponentsBundle\Helper\TwoFactor\SessionIssuer;
use Silverback\ApiComponentsBundle\Helper\TwoFactor\SignedTokens;
use Silverback\ApiComponentsBundle\Helper\TwoFactor\TotpAuthenticator;
use Silverback\ApiComponentsBundle\Helper\TwoFactor\TwoFactorCookies;
use Silverback\ApiComponentsBundle\Helper\TwoFactor\TwoFactorPolicy;
use Silverback\ApiComponentsBundle\Helper\TwoFactor\TwoFactorProof;
use Silverback\ApiComponentsBundle\Helper\TwoFactor\TwoFactorStore;
use Silverback\ApiComponentsBundle\RefreshToken\Storage\RefreshTokenStorageInterface;
use Silverback\ApiComponentsBundle\Repository\TwoFactor\TwoFactorPasskeyRepository;
use Silverback\ApiComponentsBundle\Repository\TwoFactor\TwoFactorRecoveryCodeRepository;
use Silverback\ApiComponentsBundle\Security\AdminRoles;
use Silverback\ApiComponentsBundle\Security\AttemptCounter;
use Silverback\ApiComponentsBundle\Security\AttemptLimiter;
use Silverback\ApiComponentsBundle\Security\ClientIpAddressResolver;
use Silverback\ApiComponentsBundle\Security\Http\AccountRequests;
use Silverback\ApiComponentsBundle\Security\JWTManager;
use Silverback\ApiComponentsBundle\Security\PasswordAttemptLimiter;
use Silverback\ApiComponentsBundle\Tests\Functional\TestBundle\Entity\User;
use Silverback\ApiComponentsBundle\Tests\Security\AttemptCounterDatabase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\Routing\Generator\UrlGenerator;
use Symfony\Component\Routing\RequestContext;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorage;
use Symfony\Component\Security\Core\Role\RoleHierarchy;
use Symfony\Component\Security\Http\Authenticator\Token\PostAuthenticationToken;

trait TwoFactorHarnessTrait
{
    use TwoFactorDatabaseTrait;

    private const string KERNEL_SECRET = 'kernel-secret';
    private const string RP_ID = 'example.com';
    private const string FRONT_END = 'https://app.example.com';

    private EntityManager $entityManager;
    private MockClock $clock;
    private AttemptCounter $attempts;
    private FailedCodeLimiter $codeLimiter;
    private TokenStorage $tokenStorage;
    private TwoFactorStore $store;
    private TwoFactorProof $proof;
    private SignedTokens $tokens;
    private TwoFactorCookies $cookies;
    private Passkeys $passkeys;
    private SecondFactor $secondFactor;
    private AccountRequests $requests;
    private RequestStack $requestStack;
    private SsoProof $ssoProof;
    private SessionIssuer $sessions;
    private TwoFactorPolicy $policy;
    /** @var list<string> */
    private array $expiredSessions = [];
    /** @var list<string> */
    private array $issuedTokens = [];

    /**
     * @param list<string> $requiredRoles
     */
    private function setUpTwoFactor(array $requiredRoles = [], bool $trustedDevices = true, bool $trustedDevicesForRequiredRoles = false, ?string $rpId = self::RP_ID): void
    {
        $this->entityManager = self::entityManager(['driver' => 'pdo_sqlite', 'memory' => true]);
        (new SchemaTool($this->entityManager))->createSchema(array_map($this->entityManager->getClassMetadata(...), [User::class, TwoFactorRecoveryCode::class, TwoFactorPasskey::class, AttemptCount::class]));
        $this->clock = new MockClock();
        $this->attempts = new AttemptCounter(AttemptCounterDatabase::store($this->entityManager), $this->clock);
        $this->codeLimiter = new FailedCodeLimiter(new AttemptLimiter($this->attempts, $this->clock), new ClientIpAddressResolver(), AttemptCounterDatabase::store($this->entityManager));
        $this->tokenStorage = new TokenStorage();
        $this->store = new TwoFactorStore($this->entityManager, new TwoFactorRecoveryCodeRepository(AttemptCounterDatabase::registry($this->entityManager)), new TwoFactorPasskeyRepository(AttemptCounterDatabase::registry($this->entityManager)), new SecretBox(self::KERNEL_SECRET), $this->clock, self::KERNEL_SECRET);
        $this->proof = new TwoFactorProof();
        $this->tokens = new SignedTokens(self::KERNEL_SECRET, $this->clock);
        $routes = new RouteCollection();
        $routes->add(TwoFactorCookies::VERIFY_ROUTE, new Route('/_api/2fa/verify'));
        $routes->add(TwoFactorCookies::LOGIN_ROUTE, new Route('/_api/login'));
        $routes->add(SsoRouteLoader::PROVIDERS, new Route('/_api/sso/providers'));
        $this->cookies = new TwoFactorCookies($this->tokens, new UrlGenerator($routes, new RequestContext()), new JWTCookieProvider('api_components', 3600, 'none', '/', 'example.com'), $this->clock);
        $this->passkeys = new Passkeys($rpId, 'New Website', [self::FRONT_END], $this->tokens, $this->store, $this->clock);
        $this->secondFactor = new SecondFactor(
            $this->store,
            new TotpAuthenticator($this->clock),
            $this->passkeys,
            $this->codeLimiter,
        );
        $hasher = $this->createStub(UserPasswordHasherInterface::class);
        $hasher->method('isPasswordValid')->willReturnCallback(static fn (mixed $user, string $password): bool => 'password' === $password);
        $this->requestStack = new RequestStack();
        $this->ssoProof = new SsoProof($this->tokens, new UrlGenerator($routes, new RequestContext()), new JWTCookieProvider('api_components', 3600, 'none', '/', 'example.com'), $this->clock, $this->requestStack);
        $this->requests = new AccountRequests($this->tokenStorage, $this->entityManager, $hasher, new PasswordAttemptLimiter(new AttemptLimiter($this->attempts, $this->clock), AccountRequests::PASSWORD_KEY_PREFIX), User::class, $this->ssoProof);
        $jwt = $this->createStub(JWTTokenManagerInterface::class);
        $jwt->method('create')->willReturnCallback(function (AbstractUser $user): string {
            $this->issuedTokens[] = $user->getUsername() . ($this->proof->isProven($user) ? '+tfa' : '');

            return 'eyJhbGciOiJIUzI1NiJ9.' . rtrim(base64_encode((string) json_encode(['username' => $user->getUsername(), 'exp' => 4102444800])), '=') . '.signature';
        });
        $refreshTokens = $this->createStub(RefreshTokenStorageInterface::class);
        $refreshTokens->method('expireAll')->willReturnCallback(function (AbstractUser $user): void {
            $this->expiredSessions[] = $user->getUsername();
        });
        $this->sessions = new SessionIssuer(new AuthenticationSuccessHandler($jwt, new EventDispatcher(), [new JWTCookieProvider('api_components')]), $this->proof, $refreshTokens, $this->tokenStorage);
        $this->policy = new TwoFactorPolicy(new RoleHierarchy(AdminRoles::HIERARCHY), $requiredRoles, $trustedDevices, 30, $trustedDevicesForRequiredRoles, true);
    }

    /**
     * @return array{User, string, list<string>}
     */
    private function enrolledUser(string $username = 'user', array $roles = ['ROLE_USER']): array
    {
        $user = $this->persistUser($username)->setRoles($roles);
        $secret = $this->store->startEnrolment($user);
        $this->store->claimTotpStep($user, 1);

        return [$user, $secret, $this->store->enable($user)];
    }

    private function signInWithSession(AbstractUser $user, bool $isTwoFactorProven = true, string $sessionId = 'session-1'): void
    {
        $token = new PostAuthenticationToken($user, 'main', $user->getRoles());
        $token->setAttribute(JWTManager::SESSION_CLAIM, $sessionId);
        $token->setAttribute(TwoFactorProof::CLAIM, $isTwoFactorProven);
        $this->tokenStorage->setToken($token);
    }

    private function code(string $secret, int $offsetSteps = 0): string
    {
        return TotpAuthenticator::codeAt($secret, $this->clock->now()->getTimestamp() + $offsetSteps * TotpAuthenticator::PERIOD);
    }

    /**
     * @param array<string, mixed>|null $body
     * @param list<Cookie>              $cookies
     */
    private static function jsonRequest(?array $body = null, array $cookies = []): Request
    {
        $request = Request::create('https://example.com/_api/2fa', 'POST', [], [], [], ['CONTENT_TYPE' => 'application/json', 'REMOTE_ADDR' => '192.0.2.1'], null === $body ? '' : (string) json_encode($body));
        foreach ($cookies as $cookie) {
            $request->cookies->set($cookie->getName(), $cookie->getValue());
        }

        return $request;
    }

    private static function cookie(Response $response, string $name): ?Cookie
    {
        foreach ($response->headers->getCookies() as $cookie) {
            if ($cookie->getName() === $name) {
                return $cookie;
            }
        }

        return null;
    }

    /**
     * @return array<string, mixed>
     */
    private static function body(Response $response): array
    {
        return (array) json_decode((string) $response->getContent(), true);
    }
}
