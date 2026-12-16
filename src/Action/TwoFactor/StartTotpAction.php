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

use Silverback\ApiComponentsBundle\Entity\User\AbstractUser;
use Silverback\ApiComponentsBundle\Helper\TwoFactor\TotpAuthenticator;
use Silverback\ApiComponentsBundle\Helper\TwoFactor\TwoFactorEnrolment;
use Silverback\ApiComponentsBundle\Helper\TwoFactor\TwoFactorManageResponses;
use Silverback\ApiComponentsBundle\Helper\TwoFactor\TwoFactorStore;
use Silverback\ApiComponentsBundle\Security\Http\ProblemResponses;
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
