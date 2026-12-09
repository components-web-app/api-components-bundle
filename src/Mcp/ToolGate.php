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
use Silverback\ApiComponentsBundle\Security\AdminRoles;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;

final readonly class ToolGate
{
    public const string ENDPOINT_ROUTE = '_mcp_endpoint_cwa';
    public const string SECURITY = AdminRoles::CMS_ADMIN_SECURITY . " and request?.attributes?.get('_route') === '" . self::ENDPOINT_ROUTE . "'";

    public function __construct(
        private RequestStack $requestStack,
        private TokenStorageInterface $tokenStorage,
        private bool $isSignInEnabled,
    ) {
    }

    public function assertOpen(): void
    {
        if (
            self::ENDPOINT_ROUTE !== $this->requestStack->getMainRequest()?->attributes->get('_route')
            || ($this->isSignInEnabled && !$this->tokenStorage->getToken() instanceof AssistantToken)
        ) {
            throw new ToolRefusedException('This tool runs only at the MCP endpoint of the site.', 403);
        }
    }
}
