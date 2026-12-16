<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Tests\Mercure;

use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\GraphQl\Mutation;
use ApiPlatform\Metadata\Operation;
use ApiPlatform\Metadata\Post;
use ApiPlatform\Metadata\Resource\Factory\ResourceMetadataCollectionFactoryInterface;
use ApiPlatform\Metadata\Resource\Factory\ResourceNameCollectionFactoryInterface;
use ApiPlatform\Metadata\Resource\ResourceMetadataCollection;
use ApiPlatform\Metadata\Resource\ResourceNameCollection;
use Doctrine\Persistence\ManagerRegistry;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Silverback\ApiComponentsBundle\AttributeReader\PublishableAttributeReader;
use Silverback\ApiComponentsBundle\Entity\Component\Collection;
use Silverback\ApiComponentsBundle\Entity\Component\Form;
use Silverback\ApiComponentsBundle\Entity\Core\Layout;
use Silverback\ApiComponentsBundle\Entity\Core\Page;
use Silverback\ApiComponentsBundle\Entity\Core\Route as CwaRoute;
use Silverback\ApiComponentsBundle\Entity\Core\SiteConfigParameter;
use Silverback\ApiComponentsBundle\Helper\Publishable\PublishableStatusChecker;
use Silverback\ApiComponentsBundle\Mercure\MercureAuthorization;
use Silverback\ApiComponentsBundle\Realtime\ApiResource\RealtimeEvent;
use Silverback\ApiComponentsBundle\Tests\Functional\TestBundle\Entity\DummyPublishableComponent;
use Silverback\ApiComponentsBundle\Tests\Functional\TestBundle\Entity\DummyPublishableWithValidation;
use Silverback\ApiComponentsBundle\Tests\Functional\TestBundle\Entity\DummyTimestamped;
use Silverback\ApiComponentsBundle\Tests\Functional\TestBundle\Entity\PageDataWithComponent;
use Silverback\ApiComponentsBundle\Tests\Functional\TestBundle\Entity\User;
use Symfony\Component\ExpressionLanguage\Expression;
use Symfony\Component\ExpressionLanguage\SyntaxError;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Mercure\Authorization;
use Symfony\Component\Mercure\Exception\InvalidArgumentException as MercureInvalidArgumentException;
use Symfony\Component\Mercure\Exception\RuntimeException as MercureRuntimeException;
use Symfony\Component\Mercure\HubRegistry;
use Symfony\Component\Mercure\Jwt\DefaultClaimsTokenFactory;
use Symfony\Component\Mercure\Jwt\LcobucciFactory;
use Symfony\Component\Mercure\Jwt\StaticTokenProvider;
use Symfony\Component\Mercure\Jwt\TokenFactoryInterface;
use Symfony\Component\Mercure\MockHub;
use Symfony\Component\Mercure\ProtocolVersion;
use Symfony\Component\Routing\RequestContext;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;
use Symfony\Component\Routing\RouterInterface;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Symfony\Component\Security\Core\Exception\AuthenticationCredentialsNotFoundException;

class MercureAuthorizationTest extends TestCase
{
    private const string LIVE_TOPIC_SECURITY = "is_granted('ROLE_USER')";
    private const array SITE = ['layouts' => '_', 'pages' => '_', 'links' => 'component', 'html_contents' => 'component', 'secrets' => 'component'];
    private const array SITE_CLASSES = ['layouts' => Layout::class, 'pages' => Page::class, 'links' => DummyPublishableComponent::class, 'html_contents' => Collection::class, 'secrets' => Form::class];

    public function test_a_resource_with_no_operation_is_left_out_of_the_subscribe_topics(): void
    {
        $authorization = $this->createAuthorization(
            [
                Page::class => [],
                Layout::class => [new Get(uriTemplate: '/layouts/{id}', class: Layout::class, name: 'layout_get', mercure: true)],
            ],
            ['layout_get' => '/layouts/{id}'],
            true,
        );

        self::assertSame(['http://example.com/layouts/:id\\?{draft=1}?'], $authorization->getSubscribeTopics());
    }

    public function test_the_subscribe_topic_includes_the_prefix_the_application_imports_api_platform_routes_under(): void
    {
        $authorization = $this->createAuthorization(
            [Layout::class => [new Get(uriTemplate: '/layouts/{id}{._format}', class: Layout::class, name: 'layout_get', routePrefix: '/_', mercure: true)]],
            ['layout_get' => '/_api/_/layouts/{id}.{_format}'],
            true,
        );

        self::assertSame(['http://example.com/_api/_/layouts/:id\\?{draft=1}?'], $authorization->getSubscribeTopics());
    }

    public function test_the_draft_topic_of_a_publishable_resource_includes_the_application_route_prefix(): void
    {
        $authorization = $this->createAuthorization(
            [DummyPublishableComponent::class => [new Get(uriTemplate: '/dummy_publishable_components/{id}{._format}', class: DummyPublishableComponent::class, name: 'publishable_get', routePrefix: '/component', mercure: true)]],
            ['publishable_get' => '/_api/component/dummy_publishable_components/{id}.{_format}'],
            true,
        );

        self::assertSame(
            [
                'http://example.com/_api/component/dummy_publishable_components/:id\\?{draft=1}?',
            ],
            $authorization->getSubscribeTopics(),
        );
    }

    public function test_an_admin_is_granted_the_admin_topic_of_a_resource_class_that_is_not_publishable(): void
    {
        $authorization = $this->createAuthorization(
            [Layout::class => [new Get(uriTemplate: '/layouts/{id}', class: Layout::class, name: 'layout_get', mercure: true)]],
            ['layout_get' => '/layouts/{id}'],
            true,
        );

        self::assertSame(['http://example.com/layouts/:id\\?{draft=1}?'], $authorization->getSubscribeTopics());
    }

    public function test_a_caller_who_is_not_an_admin_is_granted_no_topic_of_content_published_publicly(): void
    {
        $authorization = $this->createAuthorization(
            [Layout::class => [new Get(uriTemplate: '/layouts/{id}', class: Layout::class, name: 'layout_get', mercure: true)]],
            ['layout_get' => '/layouts/{id}'],
        );

        self::assertSame([], $authorization->getSubscribeTopics());
    }

    public function test_the_subscribe_topic_is_built_from_the_operation_when_its_route_is_not_registered(): void
    {
        $authorization = $this->createAuthorization(
            [Layout::class => [new Get(uriTemplate: '/layouts/{id}{._format}', class: Layout::class, name: 'layout_get', routePrefix: '/_', mercure: true)]],
            ['another_route' => '/_api/_/layouts/{id}.{_format}'],
            true,
        );

        self::assertSame(['http://example.com/_/layouts/:id\\?{draft=1}?'], $authorization->getSubscribeTopics());
    }

    public function test_the_subscribe_topic_is_built_from_the_operation_when_it_has_no_route_name(): void
    {
        $authorization = $this->createAuthorization(
            [Layout::class => [new Get(uriTemplate: '/layouts/{id}{._format}', class: Layout::class, routePrefix: '/_', mercure: true)]],
            ['layout_get' => '/_api/_/layouts/{id}.{_format}'],
            true,
        );

        self::assertSame(['http://example.com/_/layouts/:id\\?{draft=1}?'], $authorization->getSubscribeTopics());
    }

    public function test_the_cookie_grants_the_subscribe_topics_as_url_patterns(): void
    {
        $authorization = $this->createAuthorization(
            [DummyPublishableComponent::class => [new Get(uriTemplate: '/dummy_publishable_components/{id}{._format}', class: DummyPublishableComponent::class, name: 'publishable_get', routePrefix: '/component', mercure: true)]],
            ['publishable_get' => '/component/dummy_publishable_components/{id}.{_format}'],
            true,
        );

        $cookie = $authorization->getAuthorizationCookie();

        self::assertSame('__Secure-mercure_access_token', $cookie->getName());
        self::assertTrue($cookie->isSecure());
        $payload = json_decode(base64_decode(strtr(explode('.', (string) $cookie->getValue())[1], '-_', '+/'), true), true);
        self::assertSame(
            [[
                'type' => 'https://mercure.rocks/authorization-detail',
                'actions' => ['subscribe'],
                'topics' => [
                    ['match' => 'http://example.com/component/dummy_publishable_components/:id\\?{draft=1}?', 'match_type' => 'urlpattern'],
                ],
            ]],
            $payload['authorization_details'],
        );
    }

    public function test_the_whole_cookie_of_an_admin_is_under_the_browser_limit_with_60_resources_and_a_long_host_name(): void
    {
        $host = 'a-long-review-app-name-for-a-feature-branch.staging.components-web-app.example.com';
        $operations = [RealtimeEvent::class => [self::realtimeOperation()]];
        $routes = [RealtimeEvent::OPERATION_NAME => '/_api/_/realtime.{_format}'];
        $operations[CwaRoute::class] = [self::routeOperation()];
        $routes['route_get'] = '/_api/_/routes/{id}.{_format}';
        foreach (['_' => 5, 'page_data' => 14, 'component' => 40] as $prefix => $count) {
            for ($i = 1; $i <= $count; ++$i) {
                $name = \sprintf('%s_resource_number_%d', $prefix, $i);
                $operations[$name] = [new Get(uriTemplate: '/' . $name . '/{id}{._format}', class: Layout::class, name: $name, routePrefix: '/' . $prefix, mercure: true)];
                $routes[$name] = \sprintf('/_api/%s/%s/{id}.{_format}', $prefix, $name);
            }
        }
        $checker = $this->createStub(AuthorizationCheckerInterface::class);
        $checker->method('isGranted')->willReturn(true);
        $authorization = $this->createAuthorization($operations, $routes, true, hubHost: $host, authorizationChecker: $checker, requestHost: $host, requestContext: new RequestContext(host: $host, scheme: 'https'));

        self::assertContains('https://' . $host . '/_api/_/routes//*\\?draft=1', $authorization->getSubscribeTopics());
        self::assertLessThan(4096, \strlen((string) $authorization->getAuthorizationCookie()));
    }

    public static function callers(): iterable
    {
        yield 'a user granted the live topic each class names: every resource they may read, live only' => [
            [],
            false,
            ['https://example.com/_api/(_/(?:layouts|pages)|component/(?:links|html_contents))/:id\\?'],
        ];
        yield 'a CMS admin: every resource, live and draft, then the realtime topic' => [
            ['layouts', 'pages', 'links', 'html_contents', 'secrets'],
            true,
            ['https://example.com/_api/(_/(?:layouts|pages)|component/(?:links|html_contents|secrets))/:id\\?{draft=1}?', 'https://example.com/_api/_/realtime\\?'],
        ];
        yield 'a caller granted the drafts of some classes' => [
            ['layouts', 'links'],
            false,
            ['https://example.com/_api/(_/(?:layouts)|component/(?:links))/:id\\?{draft=1}?', 'https://example.com/_api/(_/(?:pages)|component/(?:html_contents))/:id\\?'],
        ];
        yield 'a class hidden by secure_subscriptions, though its drafts are granted' => [
            ['layouts', 'pages', 'links', 'html_contents', 'secrets'],
            false,
            ['https://example.com/_api/(_/(?:layouts|pages)|component/(?:links|html_contents))/:id\\?{draft=1}?'],
        ];
    }

    /**
     * @param list<string> $draftClasses
     * @param list<string> $expected
     */
    #[DataProvider('callers')]
    public function test_the_merged_patterns_grant_each_resource_only_what_the_caller_may_receive(array $draftClasses, bool $admin, array $expected): void
    {
        $topics = $this->createAuthorizationForSite($draftClasses, $admin)->getSubscribeTopics();

        self::assertSame($expected, $topics);
        $patterns = array_map(static fn (string $pattern): GrantedUrlPattern => new GrantedUrlPattern($pattern), $topics);
        $granted = static fn (string $topic): bool => array_any($patterns, static fn (GrantedUrlPattern $pattern): bool => $pattern->matches($topic));

        foreach (self::SITE as $name => $prefix) {
            $topic = \sprintf('https://example.com/_api/%s/%s/1', $prefix, $name);
            $readable = $admin || 'secrets' !== $name;
            self::assertSame($readable, $granted($topic), $topic);
            self::assertSame($readable && \in_array($name, $draftClasses, true), $granted($topic . '?draft=1'), $topic);
            self::assertFalse($granted($topic . '?draft=10'), $topic);
            self::assertFalse($granted($topic . '/2'), $topic);
            self::assertFalse($granted(str_replace('/_api/', '/', $topic)), $topic);
            self::assertFalse($granted(str_replace('/' . $name, '/' . $name . '_other', $topic)), $topic);
            self::assertFalse($granted(str_replace('/' . $prefix . '/', '/page_data/', $topic)), $topic);
        }
        self::assertSame($admin, $granted('https://example.com/_api/_/realtime'));
    }

    public function test_an_unusual_path_keeps_its_own_pattern_with_the_same_queries(): void
    {
        $authorization = $this->createAuthorization(
            [
                'layouts' => [new Get(class: Layout::class, name: 'layouts', mercure: true)],
                'lines' => [new Get(class: DummyPublishableComponent::class, name: 'lines', mercure: true)],
                'pages' => [new Get(class: Page::class, name: 'pages', mercure: true)],
            ],
            ['layouts' => '/_/layouts/{id}', 'lines' => '/orders/{order}/lines/{id}', 'pages' => '/_/pages/{id}'],
            true,
        );

        self::assertSame(['http://example.com/_/(layouts|pages)/:id\\?{draft=1}?', 'http://example.com/orders/:order/lines/:id\\?{draft=1}?'], $authorization->getSubscribeTopics());
    }

    /**
     * @return iterable<string, array{class-string, bool}>
     */
    public static function resourceClasses(): iterable
    {
        yield 'a layout' => [Layout::class, true];
        yield 'a page' => [Page::class, true];
        yield 'a route' => [CwaRoute::class, true];
        yield 'a component' => [Form::class, true];
        yield 'page data' => [PageDataWithComponent::class, true];
        yield 'a site config parameter' => [SiteConfigParameter::class, true];
        yield 'a publishable class that is not a component' => [DummyPublishableWithValidation::class, true];
        yield 'a user' => [User::class, false];
        yield 'any other application class' => [DummyTimestamped::class, false];
    }

    /**
     * @param class-string $resourceClass
     */
    #[DataProvider('resourceClasses')]
    public function test_the_publishable_permission_grants_the_draft_topic_of_cms_resources_alone(string $resourceClass, bool $granted): void
    {
        $authorization = $this->createAuthorization(
            [$resourceClass => [new Get(class: $resourceClass, name: 'get', mercure: true)]],
            ['get' => '/things/{id}'],
            true,
            realtimeEnabled: false,
        );

        self::assertSame($granted, \in_array('http://example.com/things/:id\\?{draft=1}?', $authorization->getSubscribeTopics(), true));
        self::assertSame($granted, [] !== $authorization->getSubscribeTopics());
    }

    public function test_the_security_a_resource_names_for_its_private_updates_is_what_grants_them(): void
    {
        foreach ([true, false] as $granted) {
            $checker = $this->createMock(AuthorizationCheckerInterface::class);
            $checker->expects(self::once())->method('isGranted')->with(new Expression("is_granted('ROLE_USER_ADMIN')"))->willReturn($granted);

            self::assertSame($granted ? ['http://example.com/users/:id\\?{draft=1}?'] : [], $this->createUserAuthorization("is_granted('ROLE_USER_ADMIN')", $checker)->getSubscribeTopics());
        }
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function privateUpdatesSecurityThatNeedsAnObject(): iterable
    {
        yield 'object' => ["is_granted('view', object)"];
        yield 'a negated object check' => ['object != user'];
        yield 'subject' => ['subject != user'];
        yield 'not an expression' => [true];
    }

    #[DataProvider('privateUpdatesSecurityThatNeedsAnObject')]
    public function test_private_updates_security_that_needs_an_object_is_denied_without_being_evaluated(mixed $security): void
    {
        $checker = $this->createMock(AuthorizationCheckerInterface::class);
        $checker->expects(self::never())->method('isGranted');

        self::assertSame([], $this->createUserAuthorization($security, $checker)->getSubscribeTopics());
    }

    public function test_private_updates_security_that_cannot_be_evaluated_is_denied(): void
    {
        $checker = $this->createStub(AuthorizationCheckerInterface::class);
        $checker->method('isGranted')->willThrowException(new SyntaxError('Variable "previous_object" is not valid'));

        self::assertSame([], $this->createUserAuthorization('previous_object == user', $checker)->getSubscribeTopics());
    }

    /**
     * @return iterable<string, array{class-string, bool|string|array<string, mixed>, bool}>
     */
    public static function classesNamingNoLiveTopicSecurity(): iterable
    {
        foreach (['a component' => Form::class, 'a page' => Page::class, 'page data' => PageDataWithComponent::class, 'a site config parameter' => SiteConfigParameter::class, 'a publishable class' => DummyPublishableWithValidation::class] as $description => $class) {
            yield $description . ' published publicly' => [$class, true, true];
            yield $description . ' with options that are not private' => [$class, ['private' => false, 'hub' => 'default'], true];
            yield $description . ' published privately' => [$class, ['private' => true], true];
            yield $description . ' whose options are an expression' => [$class, "object.isSecret ? {'private': true} : true", true];
        }
        yield 'an application class published publicly' => [DummyTimestamped::class, true, false];
        yield 'an application class published privately' => [DummyTimestamped::class, ['private' => true], false];
    }

    /**
     * @param class-string                     $resourceClass
     * @param bool|string|array<string, mixed> $mercure
     */
    #[DataProvider('classesNamingNoLiveTopicSecurity')]
    public function test_the_live_topic_of_a_class_naming_no_security_is_granted_only_with_its_drafts(string $resourceClass, bool|string|array $mercure, bool $followsThePublishablePermission): void
    {
        foreach ([true, false] as $permission) {
            $patterns = $this->createAuthorization([$resourceClass => [new Get(class: $resourceClass, name: 'get', mercure: $mercure)]], ['get' => '/things/{id}'], $permission, realtimeEnabled: false)->getSubscribeTopics();

            foreach (['http://example.com/things/1', 'http://example.com/things/1?draft=1'] as $topic) {
                self::assertSame($permission && $followsThePublishablePermission, self::isGranted($patterns, $topic), $topic);
            }
        }
    }

    /**
     * @return iterable<string, array{class-string}>
     */
    public static function classesNamingLiveTopicSecurity(): iterable
    {
        yield 'content' => [Form::class];
        yield 'an application class' => [DummyTimestamped::class];
    }

    /**
     * @param class-string $resourceClass
     */
    #[DataProvider('classesNamingLiveTopicSecurity')]
    public function test_the_security_a_resource_names_for_its_live_topic_grants_that_topic_alone(string $resourceClass): void
    {
        foreach ([true, false] as $granted) {
            $checker = $this->createMock(AuthorizationCheckerInterface::class);
            $checker->expects(self::once())->method('isGranted')->with(new Expression("is_granted('ROLE_USER')"))->willReturn($granted);
            $operation = new Get(class: $resourceClass, name: 'get', mercure: true, extraProperties: [MercureAuthorization::LIVE_TOPIC_SECURITY_EXTRA_PROPERTY => "is_granted('ROLE_USER')"]);
            $authorization = $this->createAuthorization([$resourceClass => [$operation]], ['get' => '/things/{id}'], authorizationChecker: $checker, realtimeEnabled: false);

            self::assertSame($granted ? ['http://example.com/things/:id\\?'] : [], $authorization->getSubscribeTopics());
        }
    }

    public function test_a_cookie_that_grants_nothing_still_identifies_the_user_to_a_hub_that_refuses_anonymous_subscribers(): void
    {
        $cookie = $this->createAuthorization([], [])->getAuthorizationCookie();

        $payload = json_decode(base64_decode(strtr(explode('.', (string) $cookie->getValue())[1], '-_', '+/'), true), true);
        self::assertArrayHasKey('sub', $payload);
        self::assertArrayNotHasKey('authorization_details', $payload);
    }

    public function test_a_cookie_of_4096_bytes_is_not_logged(): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::never())->method(self::anything());

        $cookie = $this->createAuthorization([], [], tokenFactory: $this->tokenFactoryForACookieOf(4096), logger: $logger)->getAuthorizationCookie();

        self::assertSame(4096, \strlen($cookie->getName() . $cookie->getValue()));
    }

    public function test_a_cookie_over_4096_bytes_is_logged_as_an_error_and_still_returned(): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('error')->with(
            'The Mercure subscriber cookie is {size} bytes, over the {limit} bytes browsers accept: they drop it, so the user gets no private real-time updates. Enable Mercure on fewer API resources.',
            ['size' => 4097, 'limit' => 4096],
        );

        $cookie = $this->createAuthorization([], [], tokenFactory: $this->tokenFactoryForACookieOf(4097), logger: $logger)->getAuthorizationCookie();

        self::assertSame(4097, \strlen($cookie->getName() . $cookie->getValue()));
    }

    public function test_a_cookie_over_4096_bytes_is_returned_with_no_logger(): void
    {
        $cookie = $this->createAuthorization([], [], tokenFactory: $this->tokenFactoryForACookieOf(4097))->getAuthorizationCookie();

        self::assertSame(4097, \strlen($cookie->getName() . $cookie->getValue()));
    }

    public function test_the_url_patterns_are_built_once_per_process_and_each_caller_is_still_granted_only_their_own_topics(): void
    {
        $resourceNames = $this->createMock(ResourceNameCollectionFactoryInterface::class);
        $resourceNames->expects(self::once())->method('create')->willReturn(new ResourceNameCollection([Layout::class, Page::class, CwaRoute::class, RealtimeEvent::class]));
        $routes = new RouteCollection();
        foreach (['layout_get' => '/_api/_/layouts/{id}.{_format}', 'page_get' => '/_api/_/pages/{id}.{_format}', 'route_get' => '/_api/_/routes/{id}.{_format}', RealtimeEvent::OPERATION_NAME => '/_api/_/realtime.{_format}'] as $name => $path) {
            $routes->add($name, new Route($path));
        }
        $router = $this->createMock(RouterInterface::class);
        $router->expects(self::once())->method('getRouteCollection')->willReturn($routes);
        $draftClasses = [];
        $publishableStatusChecker = $this->createStub(PublishableStatusChecker::class);
        $publishableStatusChecker->method('isGranted')->willReturnCallback(static function (string $class) use (&$draftClasses): bool {
            return \in_array($class, $draftClasses, true);
        });
        $publishableStatusChecker->method('getAttributeReader')->willReturn(new PublishableAttributeReader($this->createStub(ManagerRegistry::class)));
        $admin = false;
        $checker = $this->createStub(AuthorizationCheckerInterface::class);
        $checker->method('isGranted')->willReturnCallback(static function () use (&$admin): bool {
            return $admin;
        });
        $authorization = $this->createAuthorization(
            [
                Layout::class => [new Get(uriTemplate: '/layouts/{id}{._format}', class: Layout::class, name: 'layout_get', routePrefix: '/_', mercure: true)],
                Page::class => [new Get(uriTemplate: '/pages/{id}{._format}', class: Page::class, name: 'page_get', routePrefix: '/_', mercure: true)],
                CwaRoute::class => [self::routeOperation()],
                RealtimeEvent::class => [self::realtimeOperation()],
            ],
            [],
            resourceNames: $resourceNames,
            publishableStatusChecker: $publishableStatusChecker,
            authorizationChecker: $checker,
            router: $router,
        );

        $draftClasses = [Layout::class, Page::class, CwaRoute::class];
        $admin = true;
        self::assertSame([
            'http://example.com/_api/_/(layouts|pages|routes)/:id\\?{draft=1}?',
            'http://example.com/_api/_/routes//*\\?draft=1',
            'http://example.com/_api/_/realtime\\?',
        ], $authorization->getSubscribeTopics());

        $draftClasses = [Page::class];
        $admin = false;
        self::assertSame(['http://example.com/_api/_/pages/:id\\?{draft=1}?'], $authorization->getSubscribeTopics());

        $draftClasses = [Layout::class, Page::class, CwaRoute::class];
        $admin = true;
        self::assertSame([
            'http://example.com/_api/_/(layouts|pages|routes)/:id\\?{draft=1}?',
            'http://example.com/_api/_/routes//*\\?draft=1',
            'http://example.com/_api/_/realtime\\?',
        ], $authorization->getSubscribeTopics());
        self::assertSame('http://example.com/_api/_/realtime', $authorization->getRealtimeTopic());
    }

    public function test_the_realtime_topic_is_the_absolute_url_of_the_realtime_operations_route(): void
    {
        $authorization = $this->createAuthorization(
            [RealtimeEvent::class => [self::realtimeOperation()]],
            [RealtimeEvent::OPERATION_NAME => '/_/realtime.{_format}'],
        );

        self::assertSame('http://example.com/_/realtime', $authorization->getRealtimeTopic());
    }

    public function test_a_realtime_operation_that_is_not_an_http_operation_is_refused(): void
    {
        $metadata = $this->createStub(ResourceMetadataCollectionFactoryInterface::class);
        $metadata->method('create')->willReturn(new ResourceMetadataCollection(RealtimeEvent::class, [
            new ApiResource(operations: [], graphQlOperations: [RealtimeEvent::OPERATION_NAME => new Mutation(name: RealtimeEvent::OPERATION_NAME)]),
        ]));
        $authorization = $this->createAuthorization([], [], resourceMetadata: $metadata);

        $this->expectExceptionObject(new \LogicException(\sprintf('The real-time event resource "%s" has no HTTP operation.', RealtimeEvent::class)));

        $authorization->getRealtimeTopic();
    }

    public function test_the_realtime_topic_includes_the_prefix_the_application_imports_api_platform_routes_under(): void
    {
        $authorization = $this->createAuthorization(
            [RealtimeEvent::class => [self::realtimeOperation()]],
            [RealtimeEvent::OPERATION_NAME => '/_api/_/realtime.{_format}'],
        );

        self::assertSame('http://example.com/_api/_/realtime', $authorization->getRealtimeTopic());
    }

    public function test_a_caller_granted_the_realtime_operations_security_is_granted_the_realtime_topic_after_every_resource_topic(): void
    {
        $checker = $this->createMock(AuthorizationCheckerInterface::class);
        $checker->expects(self::once())->method('isGranted')->with(new Expression(RealtimeEvent::SECURITY))->willReturn(true);
        $authorization = $this->createAuthorization(
            [
                Layout::class => [new Get(uriTemplate: '/layouts/{id}', class: Layout::class, name: 'layout_get', mercure: true)],
                RealtimeEvent::class => [self::realtimeOperation()],
            ],
            ['layout_get' => '/layouts/{id}', RealtimeEvent::OPERATION_NAME => '/_/realtime.{_format}'],
            true,
            authorizationChecker: $checker,
        );

        self::assertSame(['http://example.com/layouts/:id\\?{draft=1}?', 'http://example.com/_/realtime\\?'], $authorization->getSubscribeTopics());
    }

    public function test_a_caller_not_granted_the_realtime_operations_security_is_not_granted_the_realtime_topic(): void
    {
        $checker = $this->createMock(AuthorizationCheckerInterface::class);
        $checker->expects(self::once())->method('isGranted')->with(new Expression(RealtimeEvent::SECURITY))->willReturn(false);
        $authorization = $this->createAuthorization(
            [RealtimeEvent::class => [self::realtimeOperation()]],
            [RealtimeEvent::OPERATION_NAME => '/_/realtime.{_format}'],
            authorizationChecker: $checker,
        );

        self::assertSame([], $authorization->getSubscribeTopics());
    }

    public function test_a_caller_with_no_token_is_not_granted_the_realtime_topic(): void
    {
        $checker = $this->createStub(AuthorizationCheckerInterface::class);
        $checker->method('isGranted')->willThrowException(new AuthenticationCredentialsNotFoundException());
        $authorization = $this->createAuthorization(
            [RealtimeEvent::class => [self::realtimeOperation()]],
            [RealtimeEvent::OPERATION_NAME => '/_/realtime.{_format}'],
            authorizationChecker: $checker,
        );

        self::assertSame([], $authorization->getSubscribeTopics());
    }

    public function test_the_realtime_topic_is_granted_only_on_its_own_security_never_on_an_error_evaluating_it(): void
    {
        $checker = $this->createStub(AuthorizationCheckerInterface::class);
        $checker->method('isGranted')->willThrowException(new \RuntimeException('broken'));
        $authorization = $this->createAuthorization(
            [RealtimeEvent::class => [self::realtimeOperation()]],
            [RealtimeEvent::OPERATION_NAME => '/_/realtime.{_format}'],
            authorizationChecker: $checker,
        );

        $this->expectException(\RuntimeException::class);
        $authorization->getSubscribeTopics();
    }

    public function test_the_realtime_topic_is_granted_on_the_security_it_is_given(): void
    {
        $checker = $this->createMock(AuthorizationCheckerInterface::class);
        $checker->expects(self::once())->method('isGranted')->with(new Expression("is_granted('ROLE_DRAFTER')"))->willReturn(true);
        $authorization = $this->createAuthorization(
            [RealtimeEvent::class => [self::realtimeOperation()]],
            [RealtimeEvent::OPERATION_NAME => '/_/realtime.{_format}'],
            authorizationChecker: $checker,
            realtimeSecurity: "is_granted('ROLE_DRAFTER')",
        );

        self::assertSame(['http://example.com/_/realtime\\?'], $authorization->getSubscribeTopics());
    }

    public function test_with_the_realtime_channel_switched_off_no_caller_is_granted_its_topic_or_asked_about_it(): void
    {
        $checker = $this->createMock(AuthorizationCheckerInterface::class);
        $checker->expects(self::never())->method('isGranted');
        $metadata = [Layout::class => [new Get(uriTemplate: '/layouts/{id}', class: Layout::class, name: 'layout_get', mercure: true)]];
        $authorization = $this->createAuthorization($metadata, ['layout_get' => '/layouts/{id}'], true, authorizationChecker: $checker, realtimeEnabled: false);

        self::assertSame(['http://example.com/layouts/:id\\?{draft=1}?'], $authorization->getSubscribeTopics());
    }

    public function test_the_cookie_grants_the_realtime_topic_as_a_url_pattern_with_no_query(): void
    {
        $checker = $this->createStub(AuthorizationCheckerInterface::class);
        $checker->method('isGranted')->willReturn(true);
        $authorization = $this->createAuthorization(
            [RealtimeEvent::class => [self::realtimeOperation()]],
            [RealtimeEvent::OPERATION_NAME => '/_/realtime.{_format}'],
            authorizationChecker: $checker,
        );

        $payload = json_decode(base64_decode(strtr(explode('.', (string) $authorization->getAuthorizationCookie()->getValue())[1], '-_', '+/'), true), true);

        self::assertSame([['match' => 'http://example.com/_/realtime\\?', 'match_type' => 'urlpattern']], $payload['authorization_details'][0]['topics']);
    }

    #[DataProvider('importPrefixes')]
    public function test_an_admins_grants_match_the_draft_topic_of_a_route_at_any_depth(string $importPrefix): void
    {
        $topics = $this->createRouteAuthorization($importPrefix, true)->getSubscribeTopics();

        self::assertSame(
            [
                'http://example.com' . $importPrefix . '/_/routes/:id\\?{draft=1}?',
                'http://example.com' . $importPrefix . '/_/routes//*\\?draft=1',
            ],
            $topics,
        );
        foreach (['/', '/blog', '/blog/article'] as $path) {
            self::assertTrue(self::isGranted($topics, 'http://example.com' . $importPrefix . '/_/routes/' . $path . '?draft=1'), $path);
        }
    }

    #[DataProvider('importPrefixes')]
    public function test_the_route_path_grant_matches_no_other_topic(string $importPrefix): void
    {
        $topics = $this->createRouteAuthorization($importPrefix, true)->getSubscribeTopics();
        $grant = [end($topics)];
        $api = 'http://example.com' . $importPrefix;

        self::assertTrue(self::isGranted($grant, $api . '/_/routes//blog?draft=1'));
        foreach ([
            $api . '/_/routes//blog',
            $api . '/_/routes//blog?draft=10',
            $api . '/_/routes//blog?draft=1&x=1',
            $api . '/_/routes//blog?x=1&draft=1',
            $api . '/_/routes?draft=1',
            $api . '/_/routes/blog?draft=1',
            $api . '/_/routes_other//blog?draft=1',
            $api . '/_/pages/1?draft=1',
            $api . '/_/pages//routes//blog?draft=1',
            $api . '/component/links/1?draft=1',
            $api . '/_/realtime',
            $api . '/_/realtime?draft=1',
            'http://example.com/other' . $importPrefix . '/_/routes//blog?draft=1',
            'http://example.org' . $importPrefix . '/_/routes//blog?draft=1',
            'https://example.com' . $importPrefix . '/_/routes//blog?draft=1',
        ] as $topic) {
            self::assertFalse(self::isGranted($grant, $topic), $topic);
        }
    }

    #[DataProvider('importPrefixes')]
    public function test_a_caller_who_is_not_an_admin_is_granted_no_topic_of_a_route_path(string $importPrefix): void
    {
        $topics = $this->createRouteAuthorization($importPrefix, false)->getSubscribeTopics();

        self::assertSame([], $topics);
        foreach (['/', '/blog', '/blog/article'] as $path) {
            self::assertFalse(self::isGranted($topics, 'http://example.com' . $importPrefix . '/_/routes/' . $path . '?draft=1'), $path);
        }
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function importPrefixes(): iterable
    {
        yield 'no import prefix' => [''];
        yield 'imported under /_api' => ['/_api'];
    }

    public function test_the_route_path_grant_is_decided_by_the_publishable_permission_of_the_route_class(): void
    {
        $publishableStatusChecker = $this->createStub(PublishableStatusChecker::class);
        $publishableStatusChecker->method('isGranted')->willReturnCallback(static fn (string|object $class): bool => CwaRoute::class !== $class);
        $authorization = $this->createAuthorization(
            [
                Layout::class => [new Get(uriTemplate: '/layouts/{id}', class: Layout::class, name: 'layout_get', mercure: true)],
                CwaRoute::class => [self::routeOperation()],
            ],
            ['layout_get' => '/layouts/{id}', 'route_get' => '/_/routes/{id}.{_format}'],
            publishableStatusChecker: $publishableStatusChecker,
        );

        self::assertSame(['http://example.com/layouts/:id\\?{draft=1}?'], $authorization->getSubscribeTopics());
    }

    public function test_the_route_path_grant_is_its_own_pattern_between_the_merged_patterns_and_the_realtime_topic(): void
    {
        $checker = $this->createStub(AuthorizationCheckerInterface::class);
        $checker->method('isGranted')->willReturn(true);
        $authorization = $this->createAuthorization(
            [
                Layout::class => [new Get(uriTemplate: '/layouts/{id}', class: Layout::class, name: 'layout_get', mercure: true)],
                CwaRoute::class => [self::routeOperation()],
                RealtimeEvent::class => [self::realtimeOperation()],
            ],
            ['layout_get' => '/_api/_/layouts/{id}', 'route_get' => '/_api/_/routes/{id}.{_format}', RealtimeEvent::OPERATION_NAME => '/_api/_/realtime.{_format}'],
            true,
            authorizationChecker: $checker,
        );

        self::assertSame(
            ['http://example.com/_api/_/(layouts|routes)/:id\\?{draft=1}?', 'http://example.com/_api/_/routes//*\\?draft=1', 'http://example.com/_api/_/realtime\\?'],
            $authorization->getSubscribeTopics(),
        );
    }

    public function test_secure_subscriptions_hiding_the_route_resource_leaves_out_the_route_path_grant(): void
    {
        self::assertSame([], $this->createRouteAuthorization('', true, true, false)->getSubscribeTopics());
    }

    public function test_secure_subscriptions_allowing_the_route_resource_keeps_the_route_path_grant(): void
    {
        self::assertContains('http://example.com/_/routes//*\\?draft=1', $this->createRouteAuthorization('', true, true, true)->getSubscribeTopics());
    }

    public function test_without_secure_subscriptions_the_route_operations_security_does_not_decide_the_route_path_grant(): void
    {
        self::assertContains('http://example.com/_/routes//*\\?draft=1', $this->createRouteAuthorization('', true, false, false)->getSubscribeTopics());
    }

    public function test_the_cookie_and_its_token_expire_after_the_lifetime_it_is_given(): void
    {
        $authorization = $this->createAuthorization(
            [Layout::class => [new Get(uriTemplate: '/layouts/{id}', class: Layout::class, name: 'layout_get', mercure: true)]],
            ['layout_get' => '/layouts/{id}'],
            cookieLifetime: 86400,
        );

        $before = time();
        $cookie = $authorization->getAuthorizationCookie();
        $after = time();

        $payload = json_decode(base64_decode(strtr(explode('.', (string) $cookie->getValue())[1], '-_', '+/'), true), true);
        $tokenExpiry = (int) $payload['exp'];
        self::assertGreaterThanOrEqual($before + 86400, $tokenExpiry);
        self::assertLessThanOrEqual($after + 86400, $tokenExpiry);
        self::assertGreaterThanOrEqual($before + 86400, $cookie->getExpiresTime());
        self::assertLessThanOrEqual($after + 86400, $cookie->getExpiresTime());
        self::assertLessThanOrEqual(1, abs($cookie->getExpiresTime() - $tokenExpiry));
    }

    public function test_the_cookie_lifetime_follows_the_configured_ttl(): void
    {
        $authorization = $this->createAuthorization(
            [Layout::class => [new Get(uriTemplate: '/layouts/{id}', class: Layout::class, name: 'layout_get', mercure: true)]],
            ['layout_get' => '/layouts/{id}'],
            cookieLifetime: 60,
        );

        $cookie = $authorization->getAuthorizationCookie();

        self::assertLessThanOrEqual(time() + 60, $cookie->getExpiresTime());
        self::assertGreaterThanOrEqual(time() + 58, $cookie->getExpiresTime());
        self::assertSame(Cookie::SAMESITE_STRICT, $cookie->getSameSite());
    }

    public function test_the_clear_cookie_expires_the_authorization_cookie_and_grants_nothing(): void
    {
        $authorization = $this->createAuthorization(
            [DummyPublishableComponent::class => [new Get(uriTemplate: '/dummy_publishable_components/{id}{._format}', class: DummyPublishableComponent::class, name: 'publishable_get', routePrefix: '/component', mercure: true)]],
            ['publishable_get' => '/component/dummy_publishable_components/{id}.{_format}'],
            true,
            Cookie::SAMESITE_LAX,
            'mercure.example.com',
        );

        $authorizationCookie = $authorization->getAuthorizationCookie();
        $clearCookie = $authorization->getClearAuthorizationCookie();

        self::assertNull($clearCookie->getValue());
        self::assertTrue($clearCookie->isCleared());
        self::assertSame(0, $clearCookie->getMaxAge());
        self::assertSame($authorizationCookie->getName(), $clearCookie->getName());
        self::assertSame($authorizationCookie->getPath(), $clearCookie->getPath());
        self::assertSame($authorizationCookie->getDomain(), $clearCookie->getDomain());
        self::assertSame($authorizationCookie->isSecure(), $clearCookie->isSecure());
        self::assertSame($authorizationCookie->isHttpOnly(), $clearCookie->isHttpOnly());
        self::assertSame($authorizationCookie->isPartitioned(), $clearCookie->isPartitioned());
        self::assertSame(Cookie::SAMESITE_LAX, $clearCookie->getSameSite());
        self::assertSame('/.well-known/mercure', $clearCookie->getPath());
        self::assertSame('example.com', $clearCookie->getDomain());
        self::assertTrue($clearCookie->isSecure());
    }

    public function test_the_clear_cookie_does_not_read_the_security_context(): void
    {
        $publishableStatusChecker = $this->createMock(PublishableStatusChecker::class);
        $publishableStatusChecker->expects(self::never())->method('isGranted');
        $resourceNames = $this->createMock(ResourceNameCollectionFactoryInterface::class);
        $resourceNames->expects(self::never())->method('create');

        $authorization = $this->createAuthorization([], [], true, resourceNames: $resourceNames, publishableStatusChecker: $publishableStatusChecker);

        self::assertTrue($authorization->getClearAuthorizationCookie()->isCleared());
    }

    public function test_on_a_host_outside_the_hubs_domain_no_cookie_is_built_and_a_warning_is_logged(): void
    {
        $authorization = $this->createAuthorization([], [], requestHost: 'example.org', logger: $this->loggerExpectingForeignHostWarning());

        self::assertNull($authorization->getAuthorizationCookie());
    }

    public function test_on_a_host_outside_the_hubs_domain_no_clear_cookie_is_built_and_a_warning_is_logged(): void
    {
        $authorization = $this->createAuthorization([], [], requestHost: 'example.org', logger: $this->loggerExpectingForeignHostWarning());

        self::assertNull($authorization->getClearAuthorizationCookie());
    }

    public function test_on_a_host_outside_the_hubs_domain_no_cookie_is_built_with_no_logger(): void
    {
        $authorization = $this->createAuthorization([], [], requestHost: 'example.org');

        self::assertNull($authorization->getAuthorizationCookie());
        self::assertNull($authorization->getClearAuthorizationCookie());
    }

    public function test_a_mercure_runtime_exception_on_a_host_inside_the_hubs_domain_is_not_swallowed(): void
    {
        $failure = new MercureRuntimeException('Failed to fetch the JWK Set.');
        $tokenFactory = $this->createStub(TokenFactoryInterface::class);
        $tokenFactory->method('create')->willThrowException($failure);
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::never())->method('warning');
        $authorization = $this->createAuthorization([], [], requestHost: 'www.example.com', tokenFactory: $tokenFactory, logger: $logger);

        try {
            $authorization->getAuthorizationCookie();
            self::fail('The token factory\'s failure was swallowed.');
        } catch (MercureRuntimeException $exception) {
            self::assertSame($failure, $exception);
        }
    }

    public function test_an_invalid_hub_configuration_on_a_host_outside_the_hubs_domain_is_not_swallowed(): void
    {
        $tokenFactory = $this->createStub(TokenFactoryInterface::class);
        $tokenFactory->method('create')->willThrowException(new MercureInvalidArgumentException('Invalid JWT configuration.'));
        $authorization = $this->createAuthorization([], [], requestHost: 'example.org', tokenFactory: $tokenFactory);

        $this->expectException(MercureInvalidArgumentException::class);
        $this->expectExceptionMessage('Invalid JWT configuration.');

        $authorization->getAuthorizationCookie();
    }

    private function loggerExpectingForeignHostWarning(): LoggerInterface
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('warning')->with(
            'No Mercure subscriber cookie can be set for the host "{host}": it is outside the domain of the hub\'s public URL "{hub_url}", so real-time updates are unavailable on it.',
            self::callback(static fn (array $context): bool => 'example.org' === $context['host'] && 'https://example.com/.well-known/mercure' === $context['hub_url'] && $context['exception'] instanceof MercureRuntimeException),
        );

        return $logger;
    }

    private function createUserAuthorization(mixed $privateUpdatesSecurity, AuthorizationCheckerInterface $checker): MercureAuthorization
    {
        return $this->createAuthorization(
            [User::class => [new Get(class: User::class, name: 'user_get', mercure: true, extraProperties: [MercureAuthorization::PRIVATE_UPDATES_SECURITY_EXTRA_PROPERTY => $privateUpdatesSecurity])]],
            ['user_get' => '/users/{id}'],
            true,
            authorizationChecker: $checker,
            realtimeEnabled: false,
        );
    }

    private function createRouteAuthorization(string $importPrefix, bool $draftsGranted, bool $secureSubscriptions = false, bool $operationGranted = true): MercureAuthorization
    {
        $checker = $this->createStub(AuthorizationCheckerInterface::class);
        $checker->method('isGranted')->willReturn($operationGranted);

        return $this->createAuthorization(
            [CwaRoute::class => [self::routeOperation()]],
            ['route_get' => $importPrefix . '/_/routes/{id}.{_format}'],
            $draftsGranted,
            authorizationChecker: $checker,
            realtimeEnabled: false,
            secureSubscriptions: $secureSubscriptions,
        );
    }

    private static function routeOperation(): Get
    {
        return new Get(uriTemplate: '/routes/{id}{._format}', class: CwaRoute::class, name: 'route_get', routePrefix: '/_', security: "is_granted('ROLE_ROUTES')", mercure: true);
    }

    /**
     * @param list<string> $patterns
     */
    private static function isGranted(array $patterns, string $topic): bool
    {
        return array_any($patterns, static fn (string $pattern): bool => new GrantedUrlPattern($pattern)->matches($topic));
    }

    private function tokenFactoryForACookieOf(int $bytes): TokenFactoryInterface
    {
        $tokenFactory = $this->createStub(TokenFactoryInterface::class);
        $tokenFactory->method('create')->willReturn(str_repeat('a', $bytes - \strlen('__Secure-mercure_access_token')));

        return $tokenFactory;
    }

    /**
     * @param list<string> $draftClasses
     */
    private function createAuthorizationForSite(array $draftClasses, bool $admin): MercureAuthorization
    {
        $operations = [RealtimeEvent::class => [self::realtimeOperation()]];
        $routes = [RealtimeEvent::OPERATION_NAME => '/_api/_/realtime.{_format}'];
        foreach (self::SITE as $name => $prefix) {
            $operations[$name] = [new Get(class: self::SITE_CLASSES[$name], security: 'secrets' === $name ? "is_granted('ROLE_ADMIN')" : null, name: $name, mercure: ['private' => true], extraProperties: [MercureAuthorization::LIVE_TOPIC_SECURITY_EXTRA_PROPERTY => self::LIVE_TOPIC_SECURITY])];
            $routes[$name] = \sprintf('/_api/%s/%s/{id}.{_format}', $prefix, $name);
        }
        $publishableStatusChecker = $this->createStub(PublishableStatusChecker::class);
        $publishableStatusChecker->method('isGranted')->willReturnCallback(static fn (string $class): bool => \in_array(array_search($class, self::SITE_CLASSES, true), $draftClasses, true));
        $authorizationChecker = $this->createStub(AuthorizationCheckerInterface::class);
        $authorizationChecker->method('isGranted')->willReturnCallback(static fn (Expression $expression): bool => $admin || self::LIVE_TOPIC_SECURITY === (string) $expression);

        return $this->createAuthorization($operations, $routes, publishableStatusChecker: $publishableStatusChecker, authorizationChecker: $authorizationChecker, requestContext: new RequestContext(host: 'example.com', scheme: 'https'), secureSubscriptions: true);
    }

    private static function realtimeOperation(): Post
    {
        return new Post(uriTemplate: '/realtime', class: RealtimeEvent::class, name: RealtimeEvent::OPERATION_NAME, routePrefix: '/_', security: RealtimeEvent::SECURITY);
    }

    /**
     * @param array<class-string, list<Operation>> $operations
     * @param array<string, string>                $routes
     */
    private function createAuthorization(
        array $operations,
        array $routes,
        bool $draftsGranted = false,
        string $cookieSameSite = Cookie::SAMESITE_STRICT,
        string $hubHost = 'example.com',
        ?ResourceNameCollectionFactoryInterface $resourceNames = null,
        ?PublishableStatusChecker $publishableStatusChecker = null,
        int $cookieLifetime = 604800,
        ?AuthorizationCheckerInterface $authorizationChecker = null,
        ?bool $realtimeEnabled = null,
        string $requestHost = 'example.com',
        ?TokenFactoryInterface $tokenFactory = null,
        ?LoggerInterface $logger = null,
        ?RequestContext $requestContext = null,
        bool $secureSubscriptions = false,
        string $realtimeSecurity = RealtimeEvent::SECURITY,
        ?RouterInterface $router = null,
        ?ResourceMetadataCollectionFactoryInterface $resourceMetadata = null,
    ): MercureAuthorization {
        if (null === $resourceNames) {
            $resourceNames = $this->createStub(ResourceNameCollectionFactoryInterface::class);
            $resourceNames->method('create')->willReturn(new ResourceNameCollection(array_keys($operations)));
        }

        $metadata = $resourceMetadata;
        if (null === $metadata) {
            $metadata = $this->createStub(ResourceMetadataCollectionFactoryInterface::class);
            $metadata->method('create')->willReturnCallback(static fn (string $resourceClass): ResourceMetadataCollection => new ResourceMetadataCollection(
                $resourceClass,
                ($operations[$resourceClass] ?? []) ? [new ApiResource(operations: $operations[$resourceClass])] : [],
            ));
        }

        $routeCollection = new RouteCollection();
        foreach ($routes as $name => $path) {
            $routeCollection->add($name, new Route($path));
        }
        if (null === $router) {
            $router = $this->createStub(RouterInterface::class);
            $router->method('getRouteCollection')->willReturn($routeCollection);
        }

        if (null === $publishableStatusChecker) {
            $publishableStatusChecker = $this->createStub(PublishableStatusChecker::class);
            $publishableStatusChecker->method('isGranted')->willReturn($draftsGranted);
            $publishableStatusChecker->method('getAttributeReader')->willReturn(new PublishableAttributeReader($this->createStub(ManagerRegistry::class)));
        }

        $factory = new DefaultClaimsTokenFactory(
            new LcobucciFactory('ab0a54cf2375ab2368d97166b94e108cab0a54cf2375ab2368d97166b94e108c', protocolVersion: ProtocolVersion::V1),
            ['iss' => 'https://example.com', 'sub' => 'api', 'client_id' => 'api', 'aud' => 'https://example.com/.well-known/mercure'],
        );
        $hub = new MockHub('https://' . $hubHost . '/.well-known/mercure', new StaticTokenProvider('jwt'), static fn (): string => 'id', $tokenFactory ?? $factory, protocolVersion: ProtocolVersion::V1);
        $hubRegistry = new HubRegistry($hub);
        $requestStack = new RequestStack();
        $requestStack->push(Request::create('https://' . $requestHost . '/login'));

        return new MercureAuthorization(
            $resourceNames,
            $metadata,
            $publishableStatusChecker,
            $requestContext ?? new RequestContext(host: 'example.com'),
            new Authorization($hubRegistry),
            $hubRegistry,
            $requestStack,
            $authorizationChecker ?? $this->createStub(AuthorizationCheckerInterface::class),
            $router,
            $cookieLifetime,
            $cookieSameSite,
            null,
            $secureSubscriptions,
            $realtimeEnabled ?? true,
            $logger,
            $realtimeSecurity,
        );
    }
}
