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

use Silverback\ApiComponentsBundle\Entity\User\AbstractUser;
use Silverback\ApiComponentsBundle\Mcp\SignIn\Entity\AssistantAuthorizationRequest;
use Silverback\ApiComponentsBundle\Security\DerivedKey;

final readonly class CsrfTokens
{
    public function __construct(#[\SensitiveParameter] private string $secret)
    {
    }

    public function forRequest(AssistantAuthorizationRequest $request, AbstractUser $user): string
    {
        return $this->token('request', $request->id, $request->secretHash, (string) $user->getId());
    }

    public function forSettings(AbstractUser $user): string
    {
        return $this->token('settings', (string) $user->getId());
    }

    private function token(string ...$parts): string
    {
        return hash_hmac('sha256', implode('|', $parts), DerivedKey::from($this->secret, 'cwa-assistant-csrf'));
    }
}
