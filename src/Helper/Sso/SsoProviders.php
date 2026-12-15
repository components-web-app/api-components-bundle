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

use Silverback\ApiComponentsBundle\Helper\Sso\Provider\SsoProviderInterface;

final readonly class SsoProviders
{
    public const string GOOGLE = 'google';
    public const string MICROSOFT = 'microsoft';
    public const string GITHUB = 'github';
    public const string OIDC = 'oidc';
    public const array PRESETS = [self::GOOGLE => 'Google', self::MICROSOFT => 'Microsoft', self::GITHUB => 'GitHub'];

    /** @var array<string, SsoProviderInterface> */
    private array $providers;

    /**
     * @param iterable<SsoProviderInterface> $providers
     */
    public function __construct(iterable $providers)
    {
        $byId = [];
        foreach ($providers as $provider) {
            $byId[$provider->id()] = $provider;
        }
        $this->providers = array_intersect_key(array_replace(self::PRESETS, $byId), $byId);
    }

    public function get(string $id): ?SsoProviderInterface
    {
        return $this->providers[$id] ?? null;
    }

    /**
     * @return list<SsoProviderInterface>
     */
    public function all(): array
    {
        return array_values($this->providers);
    }

    public function label(string $id): string
    {
        return $this->get($id)?->label() ?? self::PRESETS[$id] ?? $id;
    }

    public static function preset(string $id): string
    {
        return \array_key_exists($id, self::PRESETS) ? $id : self::OIDC;
    }
}
