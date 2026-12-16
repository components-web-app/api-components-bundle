<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Action\TwoFactor;

use Psr\Log\LoggerInterface;
use Silverback\ApiComponentsBundle\Helper\AuditLog\AuditLog;
use Silverback\ApiComponentsBundle\Helper\TwoFactor\TwoFactorCookies;
use Silverback\ApiComponentsBundle\Helper\TwoFactor\TwoFactorEnrolment;
use Silverback\ApiComponentsBundle\Helper\TwoFactor\TwoFactorManageResponses;
use Silverback\ApiComponentsBundle\Helper\TwoFactor\TwoFactorPolicy;
use Silverback\ApiComponentsBundle\Helper\TwoFactor\TwoFactorSessionResponder;
use Silverback\ApiComponentsBundle\Helper\TwoFactor\TwoFactorStore;
use Silverback\ApiComponentsBundle\Security\Http\AccountRequests;
use Silverback\ApiComponentsBundle\Security\Http\ProblemResponses;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

final readonly class SkipSetupAction
{
    public function __construct(
        private TwoFactorEnrolment $enrolment,
        private TwoFactorSessionResponder $sessions,
        private TwoFactorCookies $cookies,
        private TwoFactorStore $store,
        private TwoFactorPolicy $policy,
        private ?LoggerInterface $logger = null,
        private ?AuditLog $auditLog = null,
    ) {
    }

    public function __invoke(Request $request): Response
    {
        AccountRequests::json($request);
        $user = $this->enrolment->enrolling($request);
        if (null === $user) {
            return TwoFactorManageResponses::signIn();
        }
        if (!$this->policy->canSkipSetup($user)) {
            return ProblemResponses::forbidden(ProblemResponses::SETUP_SKIP_NOT_ALLOWED, 'Two-factor sign-in must be set up now.');
        }
        $this->store->skipSetup($user);
        $this->auditLog?->record(AuditLog::TWO_FACTOR_SETUP_SKIPPED, $user, actor: $user);
        $this->logger?->notice('Setting up two-factor sign-in was skipped by {username}.', ['username' => $user->getUsername()]);
        $response = $this->sessions->withSession($request, new JsonResponse(null, 204), $user, false, true);
        $response->headers->setCookie($this->cookies->clearEnrolment());

        return $response;
    }
}
