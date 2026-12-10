<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Tests\DependencyInjection;

use ApiPlatform\Mcp\Capability\Registry\Loader;
use ApiPlatform\Metadata\McpTool;
use Composer\InstalledVersions;
use League\OAuth2\Server\AuthorizationServer;
use Mcp\Server;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Silverback\ApiComponentsBundle\DependencyInjection\CompilerPass\McpCompilerPass;
use Silverback\ApiComponentsBundle\DependencyInjection\McpRequirements;
use Silverback\ApiComponentsBundle\Security\ClientAddressResolverInterface;
use Silverback\ApiComponentsBundle\Security\ClientIpAddressResolver;
use Symfony\AI\McpBundle\Http\MiddlewareFactory;
use Symfony\AI\McpBundle\McpBundle;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Exception\LogicException;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\HtmlSanitizer\HtmlSanitizer;
use Symfony\Component\HttpClient\NoPrivateNetworkHttpClient;
use Symfony\Component\ObjectMapper\ObjectMapper;

#[CoversClass(McpRequirements::class)]
#[CoversClass(McpCompilerPass::class)]
final class McpRequirementsTest extends TestCase
{
    public static function missingRequirements(): iterable
    {
        yield 'API Platform without MCP' => [[McpTool::class], true, true, 'an api-platform/core version with MCP support'];
        yield 'no SDK and no bundle' => [[Server::class, McpBundle::class], true, true, 'mcp/sdk, symfony/mcp-bundle'];
        yield 'no HTML sanitizer' => [[HtmlSanitizer::class], true, true, 'symfony/html-sanitizer'];
        yield 'no object mapper' => [[ObjectMapper::class], true, true, 'symfony/object-mapper'];
        yield 'no PSR-17 implementation' => [[], false, true, 'a PSR-17 implementation such as nyholm/psr7'];
        yield 'no OAuth server' => [[AuthorizationServer::class], true, true, 'league/oauth2-server for mcp.sign_in', true];
        yield 'no HTTP client' => [[NoPrivateNetworkHttpClient::class], true, true, 'symfony/http-client for mcp.sign_in', true];
        yield 'bundle not registered' => [[], true, false, 'McpBundle in config/bundles.php'];
    }

    #[DataProvider('missingRequirements')]
    public function test_what_is_missing_is_named(array $missingClasses, bool $hasPsr17, bool $isBundleRegistered, string $expected, bool $isSignInEnabled = false): void
    {
        $this->expectExceptionObject(new LogicException('silverback_api_components.mcp.enabled needs ' . $expected . '.'));

        McpRequirements::assertMet(
            static fn (string $class): bool => !\in_array($class, $missingClasses, true),
            static fn (string $package): bool => 'psr/http-factory-implementation' !== $package || $hasPsr17,
            $isBundleRegistered,
            $isSignInEnabled,
        );
    }

    public static function apiPlatformVersions(): iterable
    {
        $loads = static fn (): bool => true;
        $needsAnotherSdk = static fn (string $class): bool => Loader::class !== $class || throw new \Error('Interface "Mcp\Server\Capability\Registry\Loader\LoaderInterface" not found');

        yield 'the first 4.4 without the registry method of mcp/sdk 0.9' => ['4.4.5.0', $loads, false];
        yield 'the last 4.4 without it' => ['4.4.7.0', $loads, false];
        yield 'the first 4.4 with it' => ['4.4.8.0', $loads, true];
        yield 'a later 4.4' => ['4.4.11.0', $loads, true];
        yield 'the 4.4 branch' => ['4.4.9999999.9999999-dev', $loads, true];
        yield 'the lowest 5.0 the bundle allows' => ['5.0.7.0', $loads, true];
        yield 'the 5.0 made for mcp/sdk 0.10' => ['5.0.12.0', $needsAnotherSdk, false];
        yield 'the main branch made for mcp/sdk 0.10' => ['dev-main', $needsAnotherSdk, false];
        yield 'the main branch with the mcp/sdk it was made for' => ['dev-main', $loads, true];
        yield 'an unknown version' => [null, $loads, true];
    }

    #[DataProvider('apiPlatformVersions')]
    public function test_an_api_platform_version_that_does_not_fit_the_mcp_sdk_is_named_before_it_can_crash(?string $version, \Closure $classExists, bool $isSupported): void
    {
        self::assertSame($isSupported, McpRequirements::supportsApiPlatform($classExists, $version));
        if (!$isSupported) {
            $this->expectExceptionObject(new LogicException('silverback_api_components.mcp.enabled needs an api-platform/core version that works with the installed mcp/sdk (with mcp/sdk 0.9, from 4.4.8 or 5.0.7, except 5.0.12).'));
        }

        McpRequirements::assertMet($classExists, static fn (): bool => true, true, apiPlatformVersion: $version);
    }

    public function test_the_mcp_tests_are_skipped_for_no_released_api_platform_version_that_works(): void
    {
        $version = (string) InstalledVersions::getVersion('api-platform/core');
        if (!ctype_digit($version[0])) {
            self::markTestSkipped('A development branch of API Platform may need another mcp/sdk.');
        }

        self::assertSame(version_compare($version, '4.4.8', '>=') && '5.0.12.0' !== $version, McpRequirements::supportsApiPlatform(class_exists(...), $version));
    }

    public function test_the_tools_alone_need_neither_package_of_the_sign_in(): void
    {
        McpRequirements::assertMet(static fn (string $class): bool => !\in_array($class, [AuthorizationServer::class, NoPrivateNetworkHttpClient::class], true), static fn (): bool => true, true);

        $this->expectNotToPerformAssertions();
    }

    public function test_the_tools_need_the_mcp_handler_of_api_platform(): void
    {
        $container = new ContainerBuilder();
        (new McpCompilerPass())->process($container);
        $container->register(McpCompilerPass::TOOLS_ID, \stdClass::class);
        $container->register(McpCompilerPass::HANDLER_ID, \stdClass::class);
        (new McpCompilerPass())->process($container);
        $container->removeDefinition(McpCompilerPass::HANDLER_ID);

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('silverback_api_components.mcp.enabled needs the MCP support of API Platform.');
        (new McpCompilerPass())->process($container);
    }

    public function test_the_client_address_resolver_must_exist_and_implement_the_interface(): void
    {
        $container = new ContainerBuilder();
        (new McpCompilerPass())->process($container);
        $container->setParameter('app.resolver_class', ClientIpAddressResolver::class);
        $container->register('app.resolver', '%app.resolver_class%');
        $container->setAlias(ClientAddressResolverInterface::SERVICE_ID, 'app.resolver');
        (new McpCompilerPass())->process($container);

        $refusals = [];
        foreach (['app.missing' => null, 'app.other' => \stdClass::class, 'app.unknown_class' => 'App\\Missing'] as $id => $class) {
            if (null !== $class) {
                $container->register($id, $class);
            }
            $container->setAlias(ClientAddressResolverInterface::SERVICE_ID, $id);
            try {
                (new McpCompilerPass())->process($container);
            } catch (LogicException $exception) {
                $refusals[] = $exception->getMessage();
            }
        }

        self::assertSame([
            'silverback_api_components.client_address_resolver names the service "app.missing", which does not exist.',
            'silverback_api_components.client_address_resolver names the service "app.other", which does not implement ' . ClientAddressResolverInterface::class . '.',
            'silverback_api_components.client_address_resolver names the service "app.unknown_class", which does not implement ' . ClientAddressResolverInterface::class . '.',
        ], $refusals);
    }

    public function test_the_cwa_server_allows_the_api_origin_host_through_the_bundle_factory(): void
    {
        $container = new ContainerBuilder();
        $container->register('mcp.server.cwa.middleware_factory', MiddlewareFactory::class)->setArguments([['www.example.com'], []]);
        $container->register('mcp.server.default.middleware_factory', MiddlewareFactory::class)->setArguments([null, []]);
        (new McpCompilerPass())->process($container);
        self::assertNull($container->getDefinition('mcp.server.cwa.middleware_factory')->getFactory());

        $container->register(McpCompilerPass::TOOLS_ID, \stdClass::class);
        $container->register(McpCompilerPass::HANDLER_ID, \stdClass::class);
        (new McpCompilerPass())->process($container);

        $factory = $container->getDefinition('mcp.server.cwa.middleware_factory')->getFactory();
        self::assertSame([McpCompilerPass::DNS_REBINDING_HOSTS_ID, 'middlewareFactory'], [(string) $factory[0], $factory[1]]);
        self::assertInstanceOf(Reference::class, $factory[0]);
        self::assertSame([['www.example.com'], []], $container->getDefinition('mcp.server.cwa.middleware_factory')->getArguments());
        self::assertNull($container->getDefinition('mcp.server.default.middleware_factory')->getFactory());
    }

    public function test_a_cwa_server_without_http_needs_no_middleware_factory(): void
    {
        $container = new ContainerBuilder();
        $container->register(McpCompilerPass::TOOLS_ID, \stdClass::class);
        $container->register(McpCompilerPass::HANDLER_ID, \stdClass::class);
        (new McpCompilerPass())->process($container);

        self::assertFalse($container->hasDefinition('mcp.server.cwa.middleware_factory'));
    }
}
