<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\EventListener\TwoFactor;

use Silverback\ApiComponentsBundle\Entity\User\AbstractUser;
use Silverback\ApiComponentsBundle\Helper\TwoFactor\TwoFactorPolicy;
use Silverback\ApiComponentsBundle\Helper\TwoFactor\TwoFactorProof;
use Silverback\ApiComponentsBundle\Security\Http\AccountRequests;
use Silverback\ApiComponentsBundle\Security\Http\ProblemResponses;
use Silverback\ApiComponentsBundle\Security\JWTManager;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;

final readonly class TwoFactorSessionListener
{
    public const array ENROLMENT_ROUTES = ['api_components_two_factor_status', 'api_components_two_factor_totp', 'api_components_two_factor_totp_confirm', 'api_components_two_factor_passkey_creation_options', 'api_components_two_factor_passkeys', 'api_components_two_factor_skip'];

    public function __construct(
        private TokenStorageInterface $tokenStorage,
        private TwoFactorPolicy $policy,
        private AccountRequests $requests,
    ) {
    }

    public function onKernelRequest(RequestEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }
        $token = $this->tokenStorage->getToken();
        $user = $token?->getUser();
        if (!$user instanceof AbstractUser || !$token->hasAttribute(JWTManager::SESSION_CLAIM) || true === ($token->getAttributes()[TwoFactorProof::CLAIM] ?? null) || !$this->policy->isRequired($user)) {
            return;
        }
        $stored = $this->requests->signedInUser();
        if ($stored?->isTwoFactorEnabled()) {
            $event->setResponse(ProblemResponses::unauthorized('Sign in again with your second factor.'));

            return;
        }
        if (null !== $stored && !$this->policy->isRequiredNow($stored)) {
            return;
        }
        if (!\in_array($event->getRequest()->attributes->get('_route'), self::ENROLMENT_ROUTES, true)) {
            $event->setResponse(ProblemResponses::forbidden(ProblemResponses::ENROLMENT_REQUIRED, 'Set up two-factor sign-in to continue.'));
        }
    }
}
