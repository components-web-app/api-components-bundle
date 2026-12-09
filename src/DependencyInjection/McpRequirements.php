<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\DependencyInjection;

use ApiPlatform\Mcp\Capability\Registry\Loader;
use ApiPlatform\Metadata\McpTool;
use League\OAuth2\Server\AuthorizationServer;
use Mcp\Server;
use Symfony\AI\McpBundle\McpBundle;
use Symfony\Component\DependencyInjection\Exception\LogicException;
use Symfony\Component\HtmlSanitizer\HtmlSanitizer;
use Symfony\Component\HttpClient\NoPrivateNetworkHttpClient;
use Symfony\Component\ObjectMapper\ObjectMapper;

final class McpRequirements
{
    private const string FIRST_API_PLATFORM_VERSION = '4.4.8';

    /**
     * @param \Closure(string): bool $classExists
     */
    public static function supportsApiPlatform(\Closure $classExists, ?string $version): bool
    {
        if (1 === preg_match('/\A\d/', (string) $version) && version_compare((string) $version, self::FIRST_API_PLATFORM_VERSION, '<')) {
            return false;
        }
        try {
            return $classExists(Loader::class);
        } catch (\Error) {
            return false;
        }
    }

    /**
     * @param \Closure(string): bool $classExists
     * @param \Closure(string): bool $isPackageInstalled
     */
    public static function assertMet(\Closure $classExists, \Closure $isPackageInstalled, bool $isBundleRegistered, bool $isSignInEnabled = false, ?string $apiPlatformVersion = null): void
    {
        $missing = array_keys(array_filter([
            'an api-platform/core version with MCP support' => !$classExists(McpTool::class),
            'an api-platform/core version that works with the installed mcp/sdk (with mcp/sdk 0.9, from 4.4.8 or 5.0.7, except 5.0.12)' => $classExists(McpTool::class) && $classExists(Server::class) && !self::supportsApiPlatform($classExists, $apiPlatformVersion),
            'mcp/sdk' => !$classExists(Server::class),
            'symfony/mcp-bundle' => !$classExists(McpBundle::class),
            'symfony/html-sanitizer' => !$classExists(HtmlSanitizer::class),
            'symfony/object-mapper' => !$classExists(ObjectMapper::class),
            'a PSR-17 implementation such as nyholm/psr7' => !$isPackageInstalled('psr/http-factory-implementation'),
            'McpBundle in config/bundles.php' => !$isBundleRegistered,
            'league/oauth2-server for mcp.sign_in' => $isSignInEnabled && !$classExists(AuthorizationServer::class),
            'symfony/http-client for mcp.sign_in' => $isSignInEnabled && !$classExists(NoPrivateNetworkHttpClient::class),
        ]));

        if ([] !== $missing) {
            throw new LogicException(\sprintf('silverback_api_components.mcp.enabled needs %s.', implode(', ', $missing)));
        }
    }
}
