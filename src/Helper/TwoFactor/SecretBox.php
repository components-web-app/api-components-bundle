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

use Silverback\ApiComponentsBundle\Security\DerivedKey;

final readonly class SecretBox
{
    public const string PURPOSE = 'cwa-two-factor-secret';

    private string $key;

    public function __construct(#[\SensitiveParameter] string $secret)
    {
        $this->key = DerivedKey::from($secret, self::PURPOSE, \SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_KEYBYTES);
    }

    public function encrypt(#[\SensitiveParameter] string $plaintext, string $context): string
    {
        $nonce = random_bytes(\SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES);

        return sodium_bin2base64($nonce . sodium_crypto_aead_xchacha20poly1305_ietf_encrypt($plaintext, $context, $nonce, $this->key), \SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING);
    }

    public function decrypt(string $ciphertext, string $context): ?string
    {
        try {
            $bytes = sodium_base642bin($ciphertext, \SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING);
        } catch (\SodiumException) {
            return null;
        }
        if (\strlen($bytes) <= \SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES) {
            return null;
        }
        $plaintext = sodium_crypto_aead_xchacha20poly1305_ietf_decrypt(substr($bytes, \SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES), $context, substr($bytes, 0, \SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES), $this->key);

        return false === $plaintext ? null : $plaintext;
    }
}
