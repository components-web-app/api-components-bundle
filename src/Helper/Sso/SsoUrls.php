<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Helper\Sso;

use Silverback\ApiComponentsBundle\Action\Sso\SsoRouteLoader;
use Silverback\ApiComponentsBundle\Helper\RefererUrlResolver;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

final readonly class SsoUrls
{
    public function __construct(
        private UrlGeneratorInterface $urlGenerator,
        private ?string $apiOrigin,
        private ?string $frontEndOrigin,
        private string $loginPath,
        private string $defaultRedirectPath,
    ) {
    }

    public function start(string $provider): string
    {
        return self::origin($this->apiOrigin, 'sso.api_origin') . $this->urlGenerator->generate(SsoRouteLoader::START, ['provider' => $provider]);
    }

    public function callback(string $provider): string
    {
        return self::origin($this->apiOrigin, 'sso.api_origin') . $this->urlGenerator->generate(SsoRouteLoader::CALLBACK, ['provider' => $provider]);
    }

    public function cookiePath(): string
    {
        return $this->apiPrefix() . '/sso/';
    }

    public function redirectPath(mixed $path): string
    {
        return RedirectPath::normalise($path, $this->defaultRedirectPath, $this->apiPrefix());
    }

    /**
     * @param array<string, string> $query
     */
    public function land(string $path, array $query = []): string
    {
        $url = self::origin($this->frontEndOrigin, 'sso.front_end_origin') . $path;
        if ([] === $query) {
            return $url;
        }

        return $url . (str_contains($path, '?') ? '&' : '?') . http_build_query($query, '', '&', \PHP_QUERY_RFC3986);
    }

    /**
     * @param array<string, string> $query
     */
    public function login(array $query): string
    {
        return $this->land($this->loginPath, $query);
    }

    private function apiPrefix(): string
    {
        return substr($this->urlGenerator->generate(SsoRouteLoader::PROVIDERS), 0, -\strlen(SsoRouteLoader::PROVIDERS_PATH));
    }

    private static function origin(?string $origin, string $option): string
    {
        return RefererUrlResolver::normaliseOrigin((string) $origin) ?? throw new \LogicException(\sprintf('silverback_api_components.%s must be a scheme and host with an optional port.', $option));
    }
}
