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
use Silverback\ApiComponentsBundle\Helper\TwoFactor\SecretBox;
use Silverback\ApiComponentsBundle\Security\DerivedKey;

#[CoversClass(SecretBox::class)]
final class SecretBoxTest extends TestCase
{
    private const string SECRET = 'JBSWY3DPEHPK3PXPJBSWY3DPEHPK3PXP';

    public function test_a_secret_is_encrypted_with_a_fresh_nonce_and_decrypts_in_its_own_context(): void
    {
        $box = new SecretBox('kernel-secret');

        $first = $box->encrypt(self::SECRET, 'user:1');
        $second = $box->encrypt(self::SECRET, 'user:1');

        self::assertNotSame($first, $second);
        self::assertStringNotContainsString(self::SECRET, $first);
        self::assertMatchesRegularExpression('/\A[A-Za-z0-9_-]+\z/', $first);
        self::assertSame(self::SECRET, $box->decrypt($first, 'user:1'));
        self::assertNull($box->decrypt($first, 'user:2'));
        self::assertNull((new SecretBox('another-secret'))->decrypt($first, 'user:1'));
    }

    public function test_the_key_is_derived_for_this_purpose_only(): void
    {
        $nonce = str_repeat("\0", \SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES);
        $ciphertext = sodium_bin2base64($nonce . sodium_crypto_aead_xchacha20poly1305_ietf_encrypt(self::SECRET, 'user:1', $nonce, DerivedKey::from('kernel-secret', SecretBox::PURPOSE)), \SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING);

        self::assertSame(self::SECRET, (new SecretBox('kernel-secret'))->decrypt($ciphertext, 'user:1'));
        self::assertSame('cwa-two-factor-secret', SecretBox::PURPOSE);
    }

    public function test_a_tampered_or_malformed_ciphertext_decrypts_to_nothing(): void
    {
        $box = new SecretBox('kernel-secret');
        $ciphertext = $box->encrypt(self::SECRET, 'user:1');

        self::assertNull($box->decrypt(substr($ciphertext, 0, -2) . ('AA' === substr($ciphertext, -2) ? 'BB' : 'AA'), 'user:1'));
        self::assertNull($box->decrypt('not base64!', 'user:1'));
        self::assertNull($box->decrypt(sodium_bin2base64(str_repeat('a', \SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES), \SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING), 'user:1'));
    }
}
