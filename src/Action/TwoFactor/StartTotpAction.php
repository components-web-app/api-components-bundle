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

use Cwa\ApiBundle\Entity\User\AbstractUser;
use Cwa\ApiBundle\Helper\TwoFactor\TotpAuthenticator;
use Cwa\ApiBundle\Helper\TwoFactor\TwoFactorEnrolment;
use Cwa\ApiBundle\Helper\TwoFactor\TwoFactorManageResponses;
use Cwa\ApiBundle\Helper\TwoFactor\TwoFactorStore;
use Cwa\ApiBundle\Security\Http\ProblemResponses;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

final readonly class StartTotpAction
{
    public function __construct(
        private TwoFactorEnrolment $enrolment,
        private TwoFactorStore $store,
        private string $issuer,
    ) {
    }

    public function __invoke(Request $request): Response
    {
        $user = $this->enrolment->enrollingOrSignedIn($request);
        if (null === $user) {
            return TwoFactorManageResponses::signIn();
        }
        if (self::isTotpOn($user)) {
            return TwoFactorManageResponses::alreadyOn();
        }
        $refusal = $this->enrolment->refuseToEnrol($user, $request);
        if (null !== $refusal) {
            return $refusal;
        }
        $secret = $this->store->startEnrolment($user);

        return ProblemResponses::private(new JsonResponse(['otpauthUri' => TotpAuthenticator::provisioningUri($secret, $user->getUsername(), $this->issuer)]));
    }

    public static function isTotpOn(AbstractUser $user): bool
    {
        return $user->isTwoFactorEnabled() && TwoFactorStore::hasTotp($user);
    }
}
