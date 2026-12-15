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

/**
 * @internal
 */
final class RealtimeHubCopy
{
    public const string HUB_NAME = 'cwa_realtime';
    public const string HTTP_CLIENT = 'cwa_realtime.mercure_client';
    public const array HTTP_CLIENT_OPTIONS = ['timeout' => 1, 'max_duration' => 1, 'retry_failed' => false];
    private const array COPIED_KEYS = ['url', 'public_url', 'protocol_version', 'cookie_name', 'jwt', 'jwt_provider', 'publisher', 'subscriber'];

    /**
     * @param list<array<string, mixed>> $mercureConfigs
     *
     * @return array{mercure: array<string, mixed>, framework: array<string, mixed>}|null
     */
    public static function prependedConfigs(array $mercureConfigs, ?string $hubName): ?array
    {
        $hubs = [];
        $defaultHub = null;
        foreach ($mercureConfigs as $config) {
            foreach ($config['hubs'] ?? [] as $name => $hub) {
                $hubs[$name] = array_replace_recursive($hubs[$name] ?? [], $hub ?? []);
            }
            $defaultHub = $config['default_hub'] ?? $defaultHub;
        }

        $defaultHub ??= array_key_first($hubs);
        $copied = $hubs[$hubName ?? $defaultHub ?? ''] ?? null;
        if (!\is_array($copied) || !isset($copied['url']) || isset($hubs[self::HUB_NAME])) {
            return null;
        }

        return [
            'mercure' => [
                'default_hub' => $defaultHub,
                'hubs' => [self::HUB_NAME => array_intersect_key($copied, array_flip(self::COPIED_KEYS)) + ['http_client' => self::HTTP_CLIENT]],
            ],
            'framework' => [
                'http_client' => ['scoped_clients' => [self::HTTP_CLIENT => ['base_uri' => $copied['url']] + self::HTTP_CLIENT_OPTIONS]],
            ],
        ];
    }
}
