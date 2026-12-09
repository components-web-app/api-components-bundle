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
use Silverback\ApiComponentsBundle\Exception\UnexpectedValueException;
use Silverback\ApiComponentsBundle\Exception\UnparseableRequestHeaderException;
use Silverback\ApiComponentsBundle\Helper\User\UserDataProcessor;
use Silverback\ApiComponentsBundle\Helper\User\UserMailer;
use Silverback\ApiComponentsBundle\Security\Login\EmailRequestLimiter;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * @author Daniel West <daniel@silverback.is>
 */
final class PasswordRequestAction
{
    private UserDataProcessor $userDataProcessor;
    private EntityManagerInterface $entityManager;
    private UserMailer $mailer;

    public function __construct(UserDataProcessor $userDataProcessor, EntityManagerInterface $entityManager, UserMailer $mailer, private readonly ?EmailRequestLimiter $networkLimiter = null)
    {
        $this->userDataProcessor = $userDataProcessor;
        $this->entityManager = $entityManager;
        $this->mailer = $mailer;
    }

    public function __invoke(Request $request, string $username)
    {
        if (null !== $limit = $this->networkLimiter?->consume($request)) {
            return UserEmailResponse::tooManyRequests($limit);
        }
        try {
            $user = $this->userDataProcessor->updatePasswordConfirmationToken($username);
        } catch (InvalidArgumentException $e) {
            return new Response(null, Response::HTTP_NOT_FOUND);
        } catch (UnexpectedValueException $e) {
            $this->networkLimiter?->refund($request);

            return new Response(null, Response::HTTP_UNPROCESSABLE_ENTITY);
        } catch (RequestLimitReachedException $e) {
            $this->networkLimiter?->refund($request);

            return UserEmailResponse::tooManyRequests($e);
        }

        if ($user->isSsoOnly()) {
            $this->entityManager->refresh($user);

            return UserEmailResponse::sent(true);
        }

        try {
            $passwordResetSuccess = $this->mailer->sendPasswordResetEmail($user);
        } catch (UnparseableRequestHeaderException) {
            $this->entityManager->refresh($user);

            return new Response(null, Response::HTTP_BAD_REQUEST);
        }

        if (!$passwordResetSuccess) {
            $this->entityManager->refresh($user);
        }

        return UserEmailResponse::sent($passwordResetSuccess);
    }
}
