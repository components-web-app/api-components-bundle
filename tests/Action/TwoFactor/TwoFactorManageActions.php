<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Cwa\ApiBundle\Tests\Action\TwoFactor;

use Cwa\ApiBundle\Action\TwoFactor\ConfirmTotpAction;
use Cwa\ApiBundle\Action\TwoFactor\DeletePasskeyAction;
use Cwa\ApiBundle\Action\TwoFactor\DisableAction;
use Cwa\ApiBundle\Action\TwoFactor\PasskeyCreationOptionsAction;
use Cwa\ApiBundle\Action\TwoFactor\RecoveryCodesAction;
use Cwa\ApiBundle\Action\TwoFactor\RegisterPasskeyAction;
use Cwa\ApiBundle\Action\TwoFactor\SkipSetupAction;
use Cwa\ApiBundle\Action\TwoFactor\StartTotpAction;
use Cwa\ApiBundle\Action\TwoFactor\StatusAction;
use Cwa\ApiBundle\Helper\AuditLog\AuditLog;
use Cwa\ApiBundle\Helper\TwoFactor\Passkeys;
use Cwa\ApiBundle\Helper\TwoFactor\SecondFactor;
use Cwa\ApiBundle\Helper\TwoFactor\SessionIssuer;
use Cwa\ApiBundle\Helper\TwoFactor\TwoFactorCookies;
use Cwa\ApiBundle\Helper\TwoFactor\TwoFactorEnrolment;
use Cwa\ApiBundle\Helper\TwoFactor\TwoFactorPolicy;
use Cwa\ApiBundle\Helper\TwoFactor\TwoFactorSessionResponder;
use Cwa\ApiBundle\Helper\TwoFactor\TwoFactorStore;
use Cwa\ApiBundle\Security\Http\AccountRequests;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

final readonly class TwoFactorManageActions
{
    private TwoFactorEnrolment $enrolment;
    private TwoFactorSessionResponder $responder;

    public function __construct(
        private AccountRequests $requests,
        private TwoFactorCookies $cookies,
        private TwoFactorStore $store,
        private SecondFactor $secondFactor,
        private Passkeys $passkeys,
        private SessionIssuer $sessions,
        private TwoFactorPolicy $policy,
        private string $issuer,
        private ?LoggerInterface $logger = null,
        private ?AuditLog $auditLog = null,
    ) {
        $this->enrolment = new TwoFactorEnrolment($requests, $cookies, $secondFactor);
        $this->responder = new TwoFactorSessionResponder($cookies, $store, $sessions, $logger);
    }

    public function status(Request $request): Response
    {
        return (new StatusAction($this->enrolment, $this->store, $this->secondFactor, $this->passkeys, $this->policy))($request);
    }

    public function skip(Request $request): Response
    {
        return (new SkipSetupAction($this->enrolment, $this->responder, $this->cookies, $this->store, $this->policy, $this->logger, $this->auditLog))($request);
    }

    public function startTotp(Request $request): Response
    {
        return (new StartTotpAction($this->enrolment, $this->store, $this->issuer))($request);
    }

    public function confirmTotp(Request $request): Response
    {
        return (new ConfirmTotpAction($this->enrolment, $this->requests, $this->responder, $this->store, $this->secondFactor, $this->logger))($request);
    }

    public function disable(Request $request): Response
    {
        return (new DisableAction($this->enrolment, $this->requests, $this->responder, $this->sessions, $this->store, $this->policy, $this->logger))($request);
    }

    public function recoveryCodes(Request $request): Response
    {
        return (new RecoveryCodesAction($this->enrolment, $this->requests, $this->store))($request);
    }

    public function passkeyCreationOptions(Request $request): Response
    {
        return (new PasskeyCreationOptionsAction($this->enrolment, $this->passkeys))($request);
    }

    public function registerPasskey(Request $request): Response
    {
        return (new RegisterPasskeyAction($this->enrolment, $this->requests, $this->responder, $this->store, $this->passkeys, $this->logger))($request);
    }

    public function deletePasskey(Request $request, string $id): Response
    {
        return (new DeletePasskeyAction($this->enrolment, $this->requests, $this->store, $this->logger))($request, $id);
    }
}
