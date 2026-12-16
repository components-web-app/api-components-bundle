<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Cwa\ApiBundle\EventListener\Form\User;

use Cwa\ApiBundle\Entity\User\AbstractUser;
use Cwa\ApiBundle\Event\FormSuccessEvent;
use Cwa\ApiBundle\EventListener\Form\EntityPersistFormListener;
use Cwa\ApiBundle\Form\Type\User\PasswordUpdateType;
use Cwa\ApiBundle\Helper\User\UserDataProcessor;
use Symfony\Component\HttpFoundation\Response;

/**
 * @author Daniel West <daniel@silverback.is>
 */
final class PasswordUpdateListener extends EntityPersistFormListener
{
    public function __construct(private readonly UserDataProcessor $userDataProcessor)
    {
        parent::__construct(PasswordUpdateType::class, AbstractUser::class, false);
    }

    public function __invoke(FormSuccessEvent $event): void
    {
        $formDataUser = $event->getFormData();
        if (
            !$formDataUser instanceof AbstractUser
            || PasswordUpdateType::class !== $event->getForm()->formType
        ) {
            return;
        }

        $user = $this->userDataProcessor->passwordReset($formDataUser->getUsername(), (string) $formDataUser->plainNewPasswordConfirmationToken, (string) $formDataUser->getPlainPassword());

        if (!$user) {
            $event->result = new Response(null, Response::HTTP_NOT_FOUND);

            return;
        }

        parent::__invoke($event);
    }
}
