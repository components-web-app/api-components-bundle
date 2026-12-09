<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Mcp\SignIn;

use Silverback\ApiComponentsBundle\Helper\RefererUrlResolver;
use Silverback\ApiComponentsBundle\Mcp\ToolGate;
use Silverback\ApiComponentsBundle\Security\AdminRoles;
use Symfony\Component\DependencyInjection\Exception\InvalidArgumentException;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

final readonly class SignInUrls
{
    public const string ENDPOINT_ROUTE = ToolGate::ENDPOINT_ROUTE;
    public const string ROLE = AdminRoles::CMS_ADMIN;
    public const array PERMISSIONS = ['content:read', 'content:draft'];

    public function __construct(
        private UrlGeneratorInterface $urlGenerator,
        private ?string $apiOrigin,
        private ?string $frontEndOrigin,
        private string $connectPath,
    ) {
    }

    public function endpoint(): string
    {
        return $this->api(self::ENDPOINT_ROUTE);
    }

    public function authorize(): string
    {
        return $this->api(SignInRouteLoader::AUTHORIZE);
    }

    public function token(): string
    {
        return $this->api(SignInRouteLoader::TOKEN);
    }

    public function issuer(): string
    {
        return substr($this->authorize(), 0, -\strlen(SignInRouteLoader::AUTHORIZE_PATH));
    }

    public function resourceMetadata(): string
    {
        return $this->apiOrigin() . SignInRouteLoader::RESOURCE_METADATA_PATH . $this->resourcePath();
    }

    public function resourcePath(): string
    {
        return substr($this->endpoint(), \strlen($this->apiOrigin()));
    }

    public function issuerPath(): string
    {
        return substr($this->issuer(), \strlen($this->apiOrigin()));
    }

    public function connect(string $requestId): string
    {
        return self::origin($this->frontEndOrigin, 'mcp.front_end_origin') . $this->connectPath . '?request=' . $requestId;
    }

    private function api(string $route): string
    {
        return $this->apiOrigin() . $this->urlGenerator->generate($route);
    }

    private function apiOrigin(): string
    {
        return self::origin($this->apiOrigin, 'mcp.api_origin');
    }

    private static function origin(?string $origin, string $option): string
    {
        return RefererUrlResolver::normaliseOrigin((string) $origin) ?? throw new InvalidArgumentException(\sprintf('silverback_api_components.%s must be a scheme and host with an optional port.', $option));
    }
}
