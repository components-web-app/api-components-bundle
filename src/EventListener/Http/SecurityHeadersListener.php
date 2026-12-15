<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\EventListener\Http;

use Silverback\ApiComponentsBundle\Action\Sso\SsoRouteLoader;
use Silverback\ApiComponentsBundle\Mcp\SignIn\SignInRouteLoader;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ResponseEvent;

final readonly class SecurityHeadersListener
{
    public const string BUNDLE_ROUTE_PREFIX = 'api_components_';

    public const array SECRET_URL_ROUTES = [
        SignInRouteLoader::AUTHORIZE,
        SignInRouteLoader::REQUEST,
        SignInRouteLoader::DECISION,
        SignInRouteLoader::TOKEN,
        SsoRouteLoader::START,
        SsoRouteLoader::CALLBACK,
        SsoRouteLoader::LINK,
        SsoRouteLoader::REAUTHENTICATE,
        'api_components_verify_email',
        'api_components_confirm_email',
    ];

    private const array HTML_MEDIA_TYPES = ['text/html', 'application/xhtml+xml'];

    public function onKernelResponse(ResponseEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }

        $response = $event->getResponse();
        $route = $event->getRequest()->attributes->get('_route');
        $route = \is_string($route) ? $route : '';

        $headers = ['X-Content-Type-Options' => 'nosniff'];
        if (!self::isHtml($response) || str_starts_with($route, self::BUNDLE_ROUTE_PREFIX)) {
            $headers['Content-Security-Policy'] = "frame-ancestors 'none'";
            $headers['X-Frame-Options'] = 'DENY';
        }
        if (\in_array($route, self::SECRET_URL_ROUTES, true)) {
            $headers['Referrer-Policy'] = 'no-referrer';
        }

        foreach ($headers as $name => $value) {
            if (!$response->headers->has($name)) {
                $response->headers->set($name, $value);
            }
        }
    }

    private static function isHtml(Response $response): bool
    {
        $mediaType = strtolower(trim(explode(';', $response->headers->get('Content-Type') ?? '')[0]));

        return \in_array($mediaType, self::HTML_MEDIA_TYPES, true);
    }
}
