<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Cwa\ApiBundle\Action\TwoFactor;

use Cwa\ApiBundle\Helper\AuditLog\AuditLog;
use Cwa\ApiBundle\Helper\TwoFactor\TwoFactorCookies;
use Cwa\ApiBundle\Helper\TwoFactor\TwoFactorEnrolment;
use Cwa\ApiBundle\Helper\TwoFactor\TwoFactorManageResponses;
use Cwa\ApiBundle\Helper\TwoFactor\TwoFactorPolicy;
use Cwa\ApiBundle\Helper\TwoFactor\TwoFactorSessionResponder;
use Cwa\ApiBundle\Helper\TwoFactor\TwoFactorStore;
use Cwa\ApiBundle\Security\Http\AccountRequests;
use Cwa\ApiBundle\Security\Http\ProblemResponses;
use Psr\Log\LoggerInterface;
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
