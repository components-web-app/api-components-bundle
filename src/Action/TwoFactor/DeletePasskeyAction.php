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
use Silverback\ApiComponentsBundle\Helper\TwoFactor\TwoFactorEnrolment;
use Silverback\ApiComponentsBundle\Helper\TwoFactor\TwoFactorManageResponses;
use Silverback\ApiComponentsBundle\Helper\TwoFactor\TwoFactorStore;
use Silverback\ApiComponentsBundle\Security\Http\AccountRequests;
use Silverback\ApiComponentsBundle\Security\Http\ProblemResponses;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

final readonly class DeletePasskeyAction
{
    public function __construct(
        private TwoFactorEnrolment $enrolment,
        private AccountRequests $requests,
        private TwoFactorStore $store,
        private ?LoggerInterface $logger = null,
    ) {
    }

    public function __invoke(Request $request, string $id): Response
    {
        $user = $this->requests->signedInUser();
        if (null === $user) {
            return TwoFactorManageResponses::signIn();
        }
        $passkey = $this->store->passkey($user, $id);
        if (null === $passkey) {
            return ProblemResponses::private(new JsonResponse(['title' => 'An error occurred', 'status' => 404, 'detail' => 'Not Found'], 404, ['Content-Type' => 'application/problem+json']));
        }
        if (!TwoFactorStore::hasTotp($user) && \count($this->store->passkeys($user)) < 2) {
            return ProblemResponses::conflict(ProblemResponses::LAST_FACTOR, 'This passkey is your only second factor. Add an authenticator app first, or turn two-factor sign-in off.');
        }
        $refusal = $this->enrolment->refuse($user, AccountRequests::json($request), $request);
        if (null !== $refusal) {
            return $refusal;
        }
        $this->store->removePasskey($passkey);
        $this->store->bumpStamp($user);
        $this->logger?->notice('A passkey was removed by {username}.', ['username' => $user->getUsername()]);

        return ProblemResponses::private(new JsonResponse(null, 204));
    }
}
