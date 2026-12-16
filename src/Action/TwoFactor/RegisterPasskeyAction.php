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

use Cwa\ApiBundle\Entity\TwoFactor\TwoFactorPasskey;
use Cwa\ApiBundle\Helper\TwoFactor\Passkeys;
use Cwa\ApiBundle\Helper\TwoFactor\TwoFactorEnrolment;
use Cwa\ApiBundle\Helper\TwoFactor\TwoFactorManageResponses;
use Cwa\ApiBundle\Helper\TwoFactor\TwoFactorSessionResponder;
use Cwa\ApiBundle\Helper\TwoFactor\TwoFactorStore;
use Cwa\ApiBundle\Security\Http\AccountRequests;
use Cwa\ApiBundle\Security\Http\ProblemResponses;
use Psr\Log\LoggerInterface;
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
