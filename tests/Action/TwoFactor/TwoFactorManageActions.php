<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Tests\Action\TwoFactor;

use Psr\Log\LoggerInterface;
use Silverback\ApiComponentsBundle\Action\TwoFactor\ConfirmTotpAction;
use Silverback\ApiComponentsBundle\Action\TwoFactor\DeletePasskeyAction;
use Silverback\ApiComponentsBundle\Action\TwoFactor\DisableAction;
use Silverback\ApiComponentsBundle\Action\TwoFactor\PasskeyCreationOptionsAction;
use Silverback\ApiComponentsBundle\Action\TwoFactor\RecoveryCodesAction;
use Silverback\ApiComponentsBundle\Action\TwoFactor\RegisterPasskeyAction;
use Silverback\ApiComponentsBundle\Action\TwoFactor\SkipSetupAction;
use Silverback\ApiComponentsBundle\Action\TwoFactor\StartTotpAction;
use Silverback\ApiComponentsBundle\Action\TwoFactor\StatusAction;
use Silverback\ApiComponentsBundle\Helper\AuditLog\AuditLog;
use Silverback\ApiComponentsBundle\Helper\TwoFactor\Passkeys;
use Silverback\ApiComponentsBundle\Helper\TwoFactor\SecondFactor;
use Silverback\ApiComponentsBundle\Helper\TwoFactor\SessionIssuer;
use Silverback\ApiComponentsBundle\Helper\TwoFactor\TwoFactorCookies;
use Silverback\ApiComponentsBundle\Helper\TwoFactor\TwoFactorEnrolment;
use Silverback\ApiComponentsBundle\Helper\TwoFactor\TwoFactorPolicy;
use Silverback\ApiComponentsBundle\Helper\TwoFactor\TwoFactorSessionResponder;
use Silverback\ApiComponentsBundle\Helper\TwoFactor\TwoFactorStore;
use Silverback\ApiComponentsBundle\Security\Http\AccountRequests;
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
