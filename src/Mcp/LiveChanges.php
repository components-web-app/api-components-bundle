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

use Silverback\ApiComponentsBundle\Entity\Core\Page;
use Silverback\ApiComponentsBundle\Helper\Publishable\PublishableStatusChecker;
use Silverback\ApiComponentsBundle\Mcp\SignIn\Security\AssistantToken;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;

final readonly class LiveChanges
{
    public const string PARAMETER = 'silverback.api_components.mcp.sign_in.live_changes';
    public const string PERMISSION = 'content:live';

    public function __construct(
        private TokenStorageInterface $tokenStorage,
        private PublishableStatusChecker $publishableStatusChecker,
        private bool $isEnabled,
    ) {
    }

    public function isAllowed(): bool
    {
        $token = $this->tokenStorage->getToken();

        return $this->isEnabled
            && $token instanceof AssistantToken
            && $token->hasAttribute(AssistantToken::LIVE_CHANGES)
            && true === $token->getAttribute(AssistantToken::LIVE_CHANGES)
            && $this->publishableStatusChecker->isPublishGranted(Page::class);
    }

    public function assertAllowed(): void
    {
        if (!$this->isAllowed()) {
            throw new ToolRefusedException('This needs the permission to make live changes, which the admin turns on for this assistant in the CMS.', 403);
        }
    }
}
