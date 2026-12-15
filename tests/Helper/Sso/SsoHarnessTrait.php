<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Tests\Helper\Sso;

use Doctrine\ORM\Tools\SchemaTool;
use Lexik\Bundle\JWTAuthenticationBundle\Security\Http\Authentication\AuthenticationSuccessHandler;
use Lexik\Bundle\JWTAuthenticationBundle\Security\Http\Cookie\JWTCookieProvider;
use Lexik\Bundle\JWTAuthenticationBundle\Services\JWTTokenManagerInterface;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Log\AbstractLogger;
use Silverback\ApiComponentsBundle\Action\Sso\CallbackAction;
use Silverback\ApiComponentsBundle\Action\Sso\IdentitiesAction;
use Silverback\ApiComponentsBundle\Action\Sso\SsoRouteLoader;
use Silverback\ApiComponentsBundle\Action\Sso\StartAction;
use Silverback\ApiComponentsBundle\Entity\Sso\SsoAuthorizationRequest;
use Silverback\ApiComponentsBundle\Entity\Sso\SsoIdentity;
use Silverback\ApiComponentsBundle\Entity\User\AbstractUser;
use Silverback\ApiComponentsBundle\Helper\Sso\AuthorizationRequests;
use Silverback\ApiComponentsBundle\Helper\Sso\SsoAccounts;
use Silverback\ApiComponentsBundle\Helper\Sso\SsoProof;
use Silverback\ApiComponentsBundle\Helper\Sso\SsoProviders;
use Silverback\ApiComponentsBundle\Helper\Sso\SsoRateLimiter;
use Silverback\ApiComponentsBundle\Helper\Sso\SsoSessionStarter;
use Silverback\ApiComponentsBundle\Helper\Sso\SsoUrls;
use Silverback\ApiComponentsBundle\Helper\Sso\StateCookie;
use Silverback\ApiComponentsBundle\Helper\TwoFactor\StepUp;
use Silverback\ApiComponentsBundle\Helper\User\UserMailer;
use Silverback\ApiComponentsBundle\Repository\Sso\SsoAuthorizationRequestRepository;
use Silverback\ApiComponentsBundle\Repository\Sso\SsoIdentityRepository;
use Silverback\ApiComponentsBundle\Repository\User\UserRepository;
use Silverback\ApiComponentsBundle\Security\AdminRoles;
use Silverback\ApiComponentsBundle\Security\AttemptLimiter;
use Silverback\ApiComponentsBundle\Security\ClientIpAddressResolver;
use Silverback\ApiComponentsBundle\Security\TwoFactorAuthenticationSuccessHandler;
use Silverback\ApiComponentsBundle\Security\UserChecker;
use Silverback\ApiComponentsBundle\Tests\Functional\TestBundle\Entity\User;
use Silverback\ApiComponentsBundle\Tests\Helper\TwoFactor\TwoFactorHarnessTrait;
use Silverback\ApiComponentsBundle\Tests\Security\AttemptCounterDatabase;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Routing\Generator\UrlGenerator;
use Symfony\Component\Routing\RequestContext;
use Symfony\Component\Security\Core\Role\RoleHierarchy;

trait SsoHarnessTrait
{
    use SsoDatabaseTrait, TwoFactorHarnessTrait {
        SsoDatabaseTrait::entityManager insteadof TwoFactorHarnessTrait;
    }

    private const string API = 'https://api.example.com';
    private const string CLIENT_ADDRESS = '192.0.2.1';

    private FakeSsoProvider $provider;
    private SsoUrls $urls;
    private StateCookie $stateCookie;
    private AuthorizationRequests $authorizationRequests;
    private SsoAccounts $accounts;
    private SsoRateLimiter $limiter;
    private SsoSessionStarter $sessionStarter;
    private SsoProviders $providers;
    private UserMailer $mailer;

    /** @var list<array{string, string}> */
    private array $logs = [];

    /**
     * @param list<string> $requiredRoles
     */
    private function setUpSso(array $requiredRoles = [], bool $trustedDevices = true): void
    {
        $this->setUpTwoFactor($requiredRoles, $trustedDevices);
        (new SchemaTool($this->entityManager))->createSchema(array_map($this->entityManager->getClassMetadata(...), [SsoIdentity::class, SsoAuthorizationRequest::class]));
        $registry = AttemptCounterDatabase::registry($this->entityManager);
        $routes = (new SsoRouteLoader(true))->load();
        $routes->addPrefix('/_api');
        $this->urls = new SsoUrls(new UrlGenerator($routes, new RequestContext()), self::API, self::FRONT_END, '/login', '/');
        $this->stateCookie = new StateCookie($this->urls, new JWTCookieProvider('api_components', 3600, 'none', '/', 'example.com'), $this->clock);
        $this->authorizationRequests = new AuthorizationRequests(new SsoAuthorizationRequestRepository($registry), $this->clock, self::KERNEL_SECRET);
        $this->accounts = new SsoAccounts($registry, new SsoIdentityRepository($registry), new UserRepository($registry, User::class, 3600, 3600), new RoleHierarchy(AdminRoles::HIERARCHY), $this->clock);
        $this->limiter = new SsoRateLimiter(new AttemptLimiter($this->attempts, $this->clock), new ClientIpAddressResolver());
        $jwt = $this->createStub(JWTTokenManagerInterface::class);
        $jwt->method('create')->willReturn('eyJhbGciOiJIUzI1NiJ9.' . rtrim(base64_encode('{"exp":4102444800}'), '=') . '.signature');
        $this->sessionStarter = new SsoSessionStarter(
            new TwoFactorAuthenticationSuccessHandler(new AuthenticationSuccessHandler($jwt, new EventDispatcher(), [new JWTCookieProvider('api_components')]), $this->policy, $this->secondFactor, $this->cookies, $this->sessions),
            $this->tokenStorage,
            new UserChecker(true),
        );
        $this->provider = new FakeSsoProvider();
        $this->providers = new SsoProviders([$this->provider, new FakeSsoProvider('github')]);
        $this->mailer = $this->createStub(UserMailer::class);
    }

    private function expectMailer(): UserMailer&MockObject
    {
        $mailer = $this->createMock(UserMailer::class);
        $this->mailer = $mailer;

        return $mailer;
    }

    private function startAction(): StartAction
    {
        return new StartAction($this->providers, $this->authorizationRequests, $this->stateCookie, $this->urls, $this->limiter, $this->requests, new StepUp($this->secondFactor, $this->requests, new RequestStack()), $this->accounts);
    }

    private function callbackAction(): CallbackAction
    {
        return new CallbackAction($this->providers, $this->authorizationRequests, $this->stateCookie, $this->urls, $this->limiter, $this->accounts, $this->sessionStarter, $this->requests, $this->entityManager, $this->mailer, $this->ssoProof, $this->logger());
    }

    private function identitiesAction(): IdentitiesAction
    {
        return new IdentitiesAction($this->requests, $this->accounts, $this->entityManager, $this->mailer, new StepUp($this->secondFactor, $this->requests, new RequestStack()), $this->providers, $this->logger());
    }

    private function logger(): AbstractLogger
    {
        return new class($this->logs) extends AbstractLogger {
            /**
             * @param list<array{string, string}> $logs
             */
            public function __construct(private array &$logs)
            {
            }

            public function log($level, \Stringable|string $message, array $context = []): void
            {
                $this->logs[] = [(string) $level, strtr((string) $message, array_map(strval(...), array_filter(array_combine(array_map(static fn (string $key): string => '{' . $key . '}', array_keys($context)), $context), is_scalar(...))))];
            }
        };
    }

    private function proveWithProvider(AbstractUser $user): void
    {
        $request = self::jsonRequest();
        $request->cookies->set(SsoProof::COOKIE, $this->ssoProof->issue($user, 'google')->getValue());
        $this->requestStack->push($request);
    }

    private function link(AbstractUser $user, string $provider = 'google', string $subject = 'subject'): SsoIdentity
    {
        $identity = new SsoIdentity($user, $provider, $subject, null, $this->clock->now());
        $this->entityManager->persist($identity);
        $this->entityManager->flush();

        return $identity;
    }

    /**
     * @param array<string, mixed> $query
     */
    private function callbackRequest(array $query, ?string $cookie = null): Request
    {
        $request = Request::create(self::API . '/_api/sso/google/callback', 'GET', $query, [], [], ['REMOTE_ADDR' => self::CLIENT_ADDRESS]);
        if (null !== $cookie) {
            $request->cookies->set(StateCookie::NAME, $cookie);
        }

        return $request;
    }

    /**
     * @return array<string, string>
     */
    private static function queryOf(string $url): array
    {
        parse_str((string) parse_url($url, \PHP_URL_QUERY), $query);

        return array_map(strval(...), $query);
    }
}
