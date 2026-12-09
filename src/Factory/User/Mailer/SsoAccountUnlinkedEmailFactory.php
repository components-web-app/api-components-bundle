<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Factory\User\Mailer;

use Silverback\ApiComponentsBundle\Entity\User\AbstractUser;
use Symfony\Component\Mime\RawMessage;

final class SsoAccountUnlinkedEmailFactory extends AbstractUserEmailFactory
{
    public const MESSAGE_ID_PREFIX = 'ssu';

    public function create(AbstractUser $user, array $context = []): ?RawMessage
    {
        if (!$this->enabled) {
            return null;
        }
        $this->initUser($user);

        return $this->createEmailMessage($context);
    }

    protected static function getContextKeys(): array
    {
        return array_merge(parent::getContextKeys(), ['provider_name', 'masked_provider_email']);
    }

    protected function getTemplate(): string
    {
        return 'user_sso_unlinked.html.twig';
    }
}
