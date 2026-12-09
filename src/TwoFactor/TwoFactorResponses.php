<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\TwoFactor;

use Symfony\Component\HttpFoundation\JsonResponse;

final class TwoFactorResponses
{
    public const string ENROLMENT_REQUIRED = 'two_factor_enrolment_required';
    public const string REQUIRED = 'two_factor_required';
    public const string CODE_REQUIRED = '3c9a6a40-5f7e-4f4b-9d1e-2f6c1d0b8a17';
    public const string CODE_PROPERTY = 'twoFactorCode';
    private const array METHOD_NAMES = [TwoFactorStore::TOTP => 'a code from your authenticator app', TwoFactorStore::PASSKEY => 'a passkey', TwoFactorStore::RECOVERY => 'a recovery code'];

    /**
     * @param list<string> $methods
     */
    public static function challenge(array $methods): JsonResponse
    {
        return self::private(new JsonResponse(['twoFactor' => ['methods' => $methods]]));
    }

    public static function forbidden(string $reason, string $detail): JsonResponse
    {
        return self::private(new JsonResponse(['title' => 'An error occurred', 'status' => 403, 'detail' => $detail, 'reason' => $reason], 403, ['Content-Type' => 'application/problem+json']));
    }

    public static function unauthorized(string $detail): JsonResponse
    {
        return self::private(new JsonResponse(['title' => 'An error occurred', 'status' => 401, 'detail' => $detail], 401, ['Content-Type' => 'application/problem+json']));
    }

    public static function violation(string $propertyPath, string $message, ?string $code = null, ?string $hint = null): JsonResponse
    {
        $violation = ['propertyPath' => $propertyPath, 'message' => $message, 'code' => $code];
        if (null !== $hint) {
            $violation['hint'] = $hint;
        }

        return self::private(new JsonResponse(['title' => 'An error occurred', 'status' => 422, 'detail' => $propertyPath . ': ' . $message, 'violations' => [$violation]], 422, ['Content-Type' => 'application/problem+json']));
    }

    /**
     * @param list<string> $methods
     */
    public static function codeViolation(array $methods, bool $wasSent, string $propertyPath = self::CODE_PROPERTY): JsonResponse
    {
        return self::violation($propertyPath, self::codeMessage($methods, $wasSent), self::CODE_REQUIRED, implode(',', $methods));
    }

    /**
     * @param list<string> $methods
     */
    public static function codeMessage(array $methods, bool $wasSent): string
    {
        $names = array_map(static fn (string $method): string => self::METHOD_NAMES[$method] ?? $method, $methods);
        $last = array_pop($names);
        $list = [] === $names ? (string) $last : implode(', ', $names) . ' or ' . $last;

        return ($wasSent ? 'That code is not valid. ' : '') . 'Confirm with ' . $list . '.';
    }

    public static function private(JsonResponse $response): JsonResponse
    {
        $response->headers->set('Cache-Control', 'private, no-store');

        return $response;
    }
}
