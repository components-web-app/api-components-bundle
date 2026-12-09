<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Action\User;

use Doctrine\ORM\EntityManagerInterface;
use Silverback\ApiComponentsBundle\Exception\InvalidArgumentException;
use Silverback\ApiComponentsBundle\Exception\RequestLimitReachedException;
use Silverback\ApiComponentsBundle\Exception\UnparseableRequestHeaderException;
use Silverback\ApiComponentsBundle\Helper\User\UserDataProcessor;
use Silverback\ApiComponentsBundle\Helper\User\UserMailer;
use Silverback\ApiComponentsBundle\Security\Login\EmailRequestLimiter;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * @author Daniel West <daniel@silverback.is>
 */
final readonly class ResendVerifyNewEmailAddressAction
{
    public function __construct(
        private UserMailer $userMailer,
        private UserDataProcessor $userDataProcessor,
        private EntityManagerInterface $entityManager,
        private ?EmailRequestLimiter $networkLimiter = null,
    ) {
    }

    public function __invoke(Request $request, string $username): Response
    {
        if (null !== $limit = $this->networkLimiter?->consume($request)) {
            return UserEmailResponse::tooManyRequests($limit);
        }
        try {
            $user = $this->userDataProcessor->updateNewEmailToken($username);
        } catch (InvalidArgumentException) {
            return new Response(null, Response::HTTP_NOT_FOUND);
        } catch (RequestLimitReachedException $exception) {
            $this->networkLimiter?->refund($request);

            return UserEmailResponse::tooManyRequests($exception);
        }

        try {
            $emailSuccess = $this->userMailer->sendChangeEmailConfirmationEmail($user);
        } catch (UnparseableRequestHeaderException) {
            $this->entityManager->refresh($user);

            return new Response(null, Response::HTTP_BAD_REQUEST);
        }

        if (!$emailSuccess) {
            $this->entityManager->refresh($user);
        }

        return UserEmailResponse::sent($emailSuccess);
    }
}
