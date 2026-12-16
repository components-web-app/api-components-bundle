<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Helper\TwoFactor;

use Silverback\ApiComponentsBundle\Entity\TwoFactor\TwoFactorPasskey;
use Silverback\ApiComponentsBundle\Security\Http\ProblemResponses;
use Symfony\Component\HttpFoundation\JsonResponse;

final class TwoFactorManageResponses
{
    /**
     * @return array<string, mixed>
     */
    public static function passkey(TwoFactorPasskey $passkey): array
    {
        return [
            'id' => (string) $passkey->getId(),
            'name' => $passkey->name,
            'createdAt' => $passkey->createdAt->format(\DATE_ATOM),
            'lastUsedAt' => $passkey->lastUsedAt?->format(\DATE_ATOM),
        ];
    }

    public static function signIn(): JsonResponse
    {
        return ProblemResponses::unauthorized('Sign in to manage two-factor sign-in.');
    }

    public static function alreadyOn(): JsonResponse
    {
        return ProblemResponses::private(new JsonResponse(['title' => 'An error occurred', 'status' => 409, 'detail' => 'Two-factor sign-in is already on.'], 409, ['Content-Type' => 'application/problem+json']));
    }

    public static function off(): JsonResponse
    {
        return ProblemResponses::private(new JsonResponse(['title' => 'An error occurred', 'status' => 409, 'detail' => 'Two-factor sign-in is off.'], 409, ['Content-Type' => 'application/problem+json']));
    }

    public static function noPasskeys(): JsonResponse
    {
        return ProblemResponses::private(new JsonResponse(['title' => 'An error occurred', 'status' => 404, 'detail' => 'Passkeys are not set up for this site.'], 404, ['Content-Type' => 'application/problem+json']));
    }
}
