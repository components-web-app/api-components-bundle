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

use Silverback\ApiComponentsBundle\Mcp\SignIn\Security\AssistantToken;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;

final readonly class AssistantContext
{
    public function __construct(
        private RequestStack $requestStack,
        private TokenStorageInterface $tokenStorage,
    ) {
    }

    public function isActive(): bool
    {
        return $this->isSignedIn() || $this->isAtEndpoint();
    }

    public function isAtEndpoint(): bool
    {
        return ToolGate::ENDPOINT_ROUTE === $this->requestStack->getMainRequest()?->attributes->get('_route');
    }

    public function isSignedIn(): bool
    {
        return $this->tokenStorage->getToken() instanceof AssistantToken;
    }
}
