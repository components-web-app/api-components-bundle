<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Tests\Helper\Sso;

use Silverback\ApiComponentsBundle\Exception\ProviderException;
use Silverback\ApiComponentsBundle\Helper\Sso\Provider\ProviderIdentity;
use Silverback\ApiComponentsBundle\Helper\Sso\Provider\SsoProviderInterface;
use Silverback\ApiComponentsBundle\Helper\Sso\SsoProviders;

final class FakeSsoProvider implements SsoProviderInterface
{
    public ?ProviderIdentity $identity = null;

    public bool $reportsAuthenticationTime = true;

    /** @var list<array{string, string, string, string}> */
    public array $identified = [];

    public function __construct(private readonly string $id = 'google', private readonly ?string $label = null)
    {
    }

    public function id(): string
    {
        return $this->id;
    }

    public function label(): string
    {
        return $this->label ?? SsoProviders::PRESETS[$this->id] ?? $this->id;
    }

    public function authorizationUrl(string $redirectUri, string $state, string $codeChallenge, string $nonce, bool $isReauthentication = false): string
    {
        return 'https://provider.example/authorize?' . http_build_query(['redirect_uri' => $redirectUri, 'state' => $state, 'code_challenge' => $codeChallenge, 'nonce' => $nonce] + ($isReauthentication ? ['reauthenticate' => '1'] : []));
    }

    public function reportsAuthenticationTime(): bool
    {
        return $this->reportsAuthenticationTime;
    }

    public function identify(string $code, string $codeVerifier, string $nonce, string $redirectUri): ProviderIdentity
    {
        $this->identified[] = [$code, $codeVerifier, $nonce, $redirectUri];

        return $this->identity ?? throw new ProviderException('The provider refused the code.');
    }
}
