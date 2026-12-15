<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Tests\Helper\Sso;

use PHPUnit\Framework\TestCase;
use Silverback\ApiComponentsBundle\Helper\Sso\Pkce;

final class PkceTest extends TestCase
{
    public function test_the_challenge_is_the_s256_of_rfc_7636(): void
    {
        self::assertSame('E9Melhoa2OwvFrEMTJguCHaoeK1t8URWbuGJSstw-cM', Pkce::challenge('dBjftJeZ4CVP-mB92K27uhbUJU1p1r_wW1gFWFOEjXk'));
    }

    public function test_a_token_is_32_random_bytes_in_base64url_without_padding(): void
    {
        $first = Pkce::randomToken();

        self::assertMatchesRegularExpression('/\A[A-Za-z0-9_-]{43}\z/', $first);
        self::assertNotSame($first, Pkce::randomToken());
        self::assertSame(32, \strlen(base64_decode(strtr($first, '-_', '+/'), true)));
    }
}
