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
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Silverback\ApiComponentsBundle\Helper\TwoFactor\TotpAuthenticator;
use Symfony\Component\Clock\MockClock;

#[CoversClass(TotpAuthenticator::class)]
final class TotpAuthenticatorTest extends TestCase
{
    private const string SECRET = 'JBSWY3DPEHPK3PXP';
    private const int NOW = 1_800_000_015;
    private const int STEP = 60_000_000;

    public function test_a_code_matches_the_rfc_6238_reference_value(): void
    {
        self::assertSame('287082', TotpAuthenticator::codeAt('GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ', 59));
    }

    /**
     * @return iterable<string, array{int, int|null}>
     */
    public static function offsets(): iterable
    {
        yield 'the current step' => [0, self::STEP];
        yield 'one step earlier' => [-1, self::STEP - 1];
        yield 'one step later' => [1, self::STEP + 1];
        yield 'two steps earlier' => [-2, null];
        yield 'two steps later' => [2, null];
    }

    #[DataProvider('offsets')]
    public function test_a_code_one_step_either_side_matches_and_two_steps_do_not(int $offset, ?int $expected): void
    {
        $totp = new TotpAuthenticator(new MockClock('@' . self::NOW));

        self::assertSame($expected, $totp->matchingStep(self::SECRET, TotpAuthenticator::codeAt(self::SECRET, self::NOW + $offset * 30), null));
    }

    public function test_a_used_step_and_an_earlier_one_do_not_match(): void
    {
        $totp = new TotpAuthenticator(new MockClock('@' . self::NOW));

        self::assertNull($totp->matchingStep(self::SECRET, TotpAuthenticator::codeAt(self::SECRET, self::NOW), self::STEP));
        self::assertNull($totp->matchingStep(self::SECRET, TotpAuthenticator::codeAt(self::SECRET, self::NOW - 30), self::STEP));
        self::assertSame(self::STEP + 1, $totp->matchingStep(self::SECRET, TotpAuthenticator::codeAt(self::SECRET, self::NOW + 30), self::STEP));
    }

    public function test_every_step_of_the_window_is_compared_in_constant_time_even_after_a_match(): void
    {
        $compared = [];
        $totp = new TotpAuthenticator(new MockClock('@' . self::NOW), static function (string $known, string $user) use (&$compared): bool {
            $compared[] = $known;

            return hash_equals($known, $user);
        });

        self::assertSame(self::STEP - 1, $totp->matchingStep(self::SECRET, TotpAuthenticator::codeAt(self::SECRET, self::NOW - 30), null));
        self::assertSame([
            TotpAuthenticator::codeAt(self::SECRET, self::NOW - 30),
            TotpAuthenticator::codeAt(self::SECRET, self::NOW),
            TotpAuthenticator::codeAt(self::SECRET, self::NOW + 30),
        ], $compared);
    }

    public function test_the_default_comparison_is_hash_equals(): void
    {
        $totp = new TotpAuthenticator(new MockClock('@' . self::NOW));

        self::assertNull($totp->matchingStep(self::SECRET, '000000', null));
        self::assertSame(self::STEP, $totp->currentStep());
    }

    public function test_a_new_secret_is_160_bits_of_base32(): void
    {
        $secret = TotpAuthenticator::newSecret();

        self::assertMatchesRegularExpression('/\A[A-Z2-7]{32}\z/', $secret);
        self::assertNotSame($secret, TotpAuthenticator::newSecret());
    }

    public function test_the_provisioning_uri_names_the_issuer_and_the_account(): void
    {
        self::assertSame('otpauth://totp/New%20Website%3Aeditor?issuer=New%20Website&secret=' . self::SECRET, TotpAuthenticator::provisioningUri(self::SECRET, 'editor', 'New Website'));
    }
}
