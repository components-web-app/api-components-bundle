<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Cwa\ApiBundle\Factory\User\Mailer;

use Cwa\ApiBundle\Entity\User\AbstractUser;
use Cwa\ApiBundle\Exception\InvalidArgumentException;
use Symfony\Component\Mime\RawMessage;

/**
 * @author Daniel West <daniel@silverback.is>
 */
final class ChangeEmailConfirmationEmailFactory extends AbstractUserEmailFactory
{
    public const MESSAGE_ID_PREFIX = 'cec';

    public function create(AbstractUser $user, array $context = []): ?RawMessage
    {
        if (!$this->enabled) {
            return null;
        }

        $this->initUser($user);

        $token = $user->plainNewEmailConfirmationToken;
        $user->plainNewEmailConfirmationToken = null;
        if (!$token) {
            throw new InvalidArgumentException('A `new email confirmation token` must be set to send the confirmation email');
        }

        $context['redirect_url'] = $this->getTokenUrl($token, $user->getUsername(), $user->getNewEmailAddress());

        return $this->createEmailMessage($context);
    }

    protected function getRecipientAddress(AbstractUser $user): ?string
    {
        return $user->getNewEmailAddress();
    }

    protected static function getContextKeys(): ?array
    {
        return array_merge(
            parent::getContextKeys(),
            [
                'redirect_url',
            ]
        );
    }

    protected function getTemplate(): string
    {
        return 'user_change_email_confirmation.html.twig';
    }
}
