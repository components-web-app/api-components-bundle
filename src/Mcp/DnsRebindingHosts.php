<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Mcp;

use Symfony\AI\McpBundle\Http\MiddlewareFactory;

final readonly class DnsRebindingHosts
{
    public function __construct(private ?string $apiOrigin)
    {
    }

    /**
     * @param list<string>|false|null $applicationHosts
     *
     * @return list<string>|false|null
     */
    public function allowedHosts(array|false|null $applicationHosts): array|false|null
    {
        $host = null === $this->apiOrigin ? null : parse_url($this->apiOrigin, \PHP_URL_HOST);
        if (false === $applicationHosts || !\is_string($host)) {
            return $applicationHosts;
        }

        return array_values(array_unique([$host, ...$applicationHosts ?? []]));
    }

    /**
     * @param list<string>|false|null $allowedHosts
     * @param list<string>            $allowedOrigins
     */
    public function middlewareFactory(array|false|null $allowedHosts, array $allowedOrigins): MiddlewareFactory
    {
        return new MiddlewareFactory($this->allowedHosts($allowedHosts), $allowedOrigins);
    }
}
