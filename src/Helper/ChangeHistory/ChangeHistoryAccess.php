<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Helper\ChangeHistory;

use Silverback\ApiComponentsBundle\Entity\Core\Page;
use Silverback\ApiComponentsBundle\Helper\Publishable\PublishableStatusChecker;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

final readonly class ChangeHistoryAccess
{
    public const string MESSAGE = 'Only an account that can edit drafts can read and restore the change history.';

    public function __construct(
        private PublishableStatusChecker $publishableStatusChecker,
        private TokenStorageInterface $tokenStorage,
    ) {
    }

    public function assertGranted(): void
    {
        if (null === $this->tokenStorage->getToken() || !$this->publishableStatusChecker->isGranted(Page::class)) {
            throw new AccessDeniedException(self::MESSAGE);
        }
    }
}
