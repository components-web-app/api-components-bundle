<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Helper\Sso;

use Symfony\Component\HttpFoundation\RedirectResponse;

final class SsoLandings
{
    public const string ERROR = 'sso_error';
    public const string LINKED = 'sso_linked';
    public const string REAUTHENTICATED = 'sso_reauthenticated';
    public const string TWO_FACTOR = 'two_factor';
    public const string TWO_FACTOR_ENROLMENT = 'two_factor_enrolment';
    public const string CANCELLED = 'cancelled';
    public const string INVALID_STATE = 'invalid_state';
    public const string PROVIDER_ERROR = 'provider_error';
    public const string UNKNOWN_ACCOUNT = 'unknown_account';
    public const string LINK_REQUIRED = 'link_required';
    public const string ACCOUNT_DISABLED = 'account_disabled';
    public const string EMAIL_NOT_VERIFIED = 'email_not_verified';
    public const string ALREADY_LINKED = 'already_linked';
    public const string TOO_MANY_REQUESTS = 'too_many_requests';
    public const string WRONG_ACCOUNT = 'wrong_account';
    public const string REAUTHENTICATION_REQUIRED = 'reauthentication_required';

    public static function redirect(string $url): RedirectResponse
    {
        $response = new RedirectResponse($url, 302);
        $response->headers->set('Cache-Control', 'private, no-store');
        $response->headers->set('Referrer-Policy', 'no-referrer');

        return $response;
    }
}
