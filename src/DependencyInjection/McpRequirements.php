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
    /**
     * @param \Closure(string): bool $classExists
     * @param \Closure(string): bool $isPackageInstalled
     */
    public static function assertMet(\Closure $classExists, \Closure $isPackageInstalled, bool $isBundleRegistered, bool $isSignInEnabled = false): void
    {
        $missing = array_keys(array_filter([
            'an api-platform/core version with MCP support' => !$classExists(McpTool::class),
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
