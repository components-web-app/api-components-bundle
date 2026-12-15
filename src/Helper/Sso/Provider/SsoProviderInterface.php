<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Helper\Sso\Provider;

use Silverback\ApiComponentsBundle\Exception\ProviderException;

interface SsoProviderInterface
{
    public function id(): string;

    public function label(): string;

    /**
     * @throws ProviderException
     */
    public function authorizationUrl(string $redirectUri, string $state, string $codeChallenge, string $nonce, bool $isReauthentication = false): string;

    public function reportsAuthenticationTime(): bool;

    /**
     * @throws ProviderException
     */
    public function identify(string $code, #[\SensitiveParameter] string $codeVerifier, string $nonce, string $redirectUri): ProviderIdentity;
}
