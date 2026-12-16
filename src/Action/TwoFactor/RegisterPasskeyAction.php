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
use Silverback\ApiComponentsBundle\Entity\TwoFactor\TwoFactorPasskey;
use Silverback\ApiComponentsBundle\Helper\TwoFactor\Passkeys;
use Silverback\ApiComponentsBundle\Helper\TwoFactor\TwoFactorEnrolment;
use Silverback\ApiComponentsBundle\Helper\TwoFactor\TwoFactorManageResponses;
use Silverback\ApiComponentsBundle\Helper\TwoFactor\TwoFactorSessionResponder;
use Silverback\ApiComponentsBundle\Helper\TwoFactor\TwoFactorStore;
use Silverback\ApiComponentsBundle\Security\Http\AccountRequests;
use Silverback\ApiComponentsBundle\Security\Http\ProblemResponses;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

final readonly class RegisterPasskeyAction
{
    public function __construct(
        private TwoFactorEnrolment $enrolment,
        private AccountRequests $requests,
        private TwoFactorSessionResponder $sessions,
        private TwoFactorStore $store,
        private Passkeys $passkeys,
        private ?LoggerInterface $logger = null,
    ) {
    }

    public function __invoke(Request $request): Response
    {
        $enrolling = $this->enrolment->enrolling($request);
        $user = $enrolling ?? $this->requests->signedInUser();
        if (null === $user) {
            return TwoFactorManageResponses::signIn();
        }
        if (!$this->passkeys->isEnabled()) {
            return TwoFactorManageResponses::noPasskeys();
        }
        $body = AccountRequests::json($request);
        $name = $body['name'] ?? 'Passkey';
        if (!\is_string($name) || '' === trim($name) || mb_strlen($name) > TwoFactorPasskey::NAME_MAX_LENGTH) {
            return ProblemResponses::violation('name', \sprintf('Name the passkey in 1 to %d characters.', TwoFactorPasskey::NAME_MAX_LENGTH));
        }
        $passkey = $this->passkeys->register($user, $body['credential'] ?? null, $this->enrolment->registrationBinding($request, $user), trim($name));
        if (null === $passkey) {
            return ProblemResponses::violation('credential', 'The passkey could not be added. Ask for new options and try again.');
        }
        $this->logger?->notice('A passkey was added by {username}.', ['username' => $user->getUsername()]);
        if (!$user->isTwoFactorEnabled()) {
            return $this->sessions->turnOn($request, $user, null !== $enrolling);
        }
        $this->store->bumpStamp($user);

        return ProblemResponses::private(new JsonResponse(TwoFactorManageResponses::passkey($passkey), 201));
    }
}
