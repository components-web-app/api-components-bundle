<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Helper\SubRequest;

use Silverback\ApiComponentsBundle\Mercure\AnonymousResourceReader;
use Symfony\Component\HttpFoundation\Request;

final class SubRequests
{
    private const string ACCEPT = 'application/ld+json';

    /**
     * @param array<string, mixed>|null $body
     * @param array<string, string>     $server
     */
    public static function json(?Request $mainRequest, string $method, string $uri, ?string $contentType = null, ?array $body = null, array $server = []): Request
    {
        $server = [...AnonymousResourceReader::deploymentServer($mainRequest), ...$server, 'HTTP_ACCEPT' => self::ACCEPT];
        if (null === $contentType) {
            return Request::create($uri, $method, [], [], [], $server);
        }
        $server['CONTENT_TYPE'] = $contentType;

        return Request::create($uri, $method, [], [], [], $server, json_encode((object) ($body ?? []), \JSON_THROW_ON_ERROR | \JSON_PRESERVE_ZERO_FRACTION));
    }
}
