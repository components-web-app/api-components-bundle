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

use Cwa\ApiBundle\Helper\TwoFactor\TwoFactorEnrolment;
use Cwa\ApiBundle\Helper\TwoFactor\TwoFactorManageResponses;
use Cwa\ApiBundle\Helper\TwoFactor\TwoFactorStore;
use Cwa\ApiBundle\Security\Http\AccountRequests;
use Cwa\ApiBundle\Security\Http\ProblemResponses;
use Psr\Log\LoggerInterface;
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
