<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Tests\Helper\TwoFactor;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Silverback\ApiComponentsBundle\Helper\TwoFactor\SignedTokens;
use Symfony\Component\Clock\MockClock;

#[CoversClass(SignedTokens::class)]
final class SignedTokensTest extends TestCase
{
    public function test_a_token_reads_back_for_its_purpose_until_it_expires(): void
    {
        $clock = new MockClock('2026-12-09 12:00:00.250');
        $tokens = new SignedTokens('kernel-secret', $clock);
        $token = $tokens->issue('challenge', 'user-1', 300, ['s' => 3]);

        $read = $tokens->read('challenge', $token);
        self::assertSame('user-1', $read['sub']);
        self::assertSame(1_796_817_600_250, $read['iat']);
        self::assertSame(1_796_817_900, $read['exp']);
        self::assertSame(['s' => 3], $read['c']);
        self::assertMatchesRegularExpression('/\A[0-9a-f]{32}\z/', $read['n']);
        self::assertNotSame($read['n'], $tokens->read('challenge', $tokens->issue('challenge', 'user-1', 300))['n']);

        $clock->modify('+299 seconds');
        self::assertNotNull($tokens->read('challenge', $token));
        $clock->modify('+1 second');
        self::assertNull($tokens->read('challenge', $token));
    }

    public function test_a_token_for_another_purpose_or_with_another_key_is_refused(): void
    {
        $clock = new MockClock();
        $token = (new SignedTokens('kernel-secret', $clock))->issue('enrolment', 'user-1', 300);

        self::assertNull((new SignedTokens('kernel-secret', $clock))->read('challenge', $token));
        self::assertNull((new SignedTokens('another-secret', $clock))->read('enrolment', $token));
    }

    public function test_a_tampered_or_malformed_token_is_refused(): void
    {
        $tokens = new SignedTokens('kernel-secret', new MockClock());
        $token = $tokens->issue('challenge', 'user-1', 300);
        [$payload, $signature] = explode('.', $token);
        $forged = rtrim(strtr(base64_encode((string) json_encode(['p' => 'challenge', 'sub' => 'user-2', 'iat' => 1, 'exp' => \PHP_INT_MAX, 'n' => 'x', 'c' => []])), '+/', '-_'), '=');

        self::assertNull($tokens->read('challenge', $forged . '.' . $signature));
        self::assertNull($tokens->read('challenge', $payload . '.' . strrev($signature)));
        self::assertNull($tokens->read('challenge', $payload));
        self::assertNull($tokens->read('challenge', $token . '.x'));
        self::assertNull($tokens->read('challenge', null));
        self::assertNull($tokens->read('challenge', ['token' => $token]));
    }
}
