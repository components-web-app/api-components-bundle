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

use ApiPlatform\Metadata\McpTool;
use League\OAuth2\Server\AuthorizationServer;
use Mcp\Server;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Silverback\ApiComponentsBundle\DependencyInjection\CompilerPass\McpCompilerPass;
use Silverback\ApiComponentsBundle\DependencyInjection\McpRequirements;
use Symfony\AI\McpBundle\McpBundle;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Exception\LogicException;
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
}
