<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Cwa\ApiBundle\Action\User;

use Cwa\ApiBundle\Exception\InvalidArgumentException;
use Cwa\ApiBundle\Exception\RequestLimitReachedException;
use Cwa\ApiBundle\Exception\UnparseableRequestHeaderException;
use Cwa\ApiBundle\Helper\Login\EmailRequestLimiter;
use Cwa\ApiBundle\Helper\User\UserDataProcessor;
use Cwa\ApiBundle\Helper\User\UserMailer;
use Doctrine\ORM\EntityManagerInterface;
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
