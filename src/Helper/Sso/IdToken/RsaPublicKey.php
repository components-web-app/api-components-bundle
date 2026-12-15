<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Helper\Sso\IdToken;

final class RsaPublicKey
{
    private const string RSA_ALGORITHM = "\x30\x0d\x06\x09\x2a\x86\x48\x86\xf7\x0d\x01\x01\x01\x05\x00";

    public static function fromJwk(mixed $jwk): ?string
    {
        if (!\is_array($jwk) || 'RSA' !== ($jwk['kty'] ?? null) || !\in_array($jwk['use'] ?? 'sig', ['sig'], true) || !\in_array($jwk['alg'] ?? 'RS256', ['RS256'], true)) {
            return null;
        }
        $modulus = self::base64UrlDecode($jwk['n'] ?? null);
        $exponent = self::base64UrlDecode($jwk['e'] ?? null);
        if (null === $modulus || null === $exponent) {
            return null;
        }

        return self::pem($modulus, $exponent);
    }

    public static function pem(string $modulus, string $exponent): string
    {
        $key = self::sequence(self::integer($modulus) . self::integer($exponent));
        $info = self::sequence(self::RSA_ALGORITHM . "\x03" . self::length(\strlen($key) + 1) . "\x00" . $key);

        return "-----BEGIN PUBLIC KEY-----\n" . chunk_split(base64_encode($info), 64, "\n") . "-----END PUBLIC KEY-----\n";
    }

    private static function base64UrlDecode(mixed $value): ?string
    {
        if (!\is_string($value) || 1 !== preg_match('/\A[A-Za-z0-9_-]+\z/', $value)) {
            return null;
        }
        $bytes = base64_decode(strtr($value, '-_', '+/'), true);

        return false === $bytes ? null : $bytes;
    }

    private static function integer(string $bytes): string
    {
        $bytes = ltrim($bytes, "\x00");
        if ('' === $bytes || \ord($bytes[0]) > 0x7F) {
            $bytes = "\x00" . $bytes;
        }

        return "\x02" . self::length(\strlen($bytes)) . $bytes;
    }

    private static function sequence(string $content): string
    {
        return "\x30" . self::length(\strlen($content)) . $content;
    }

    private static function length(int $length): string
    {
        if ($length < 0x80) {
            return \chr($length);
        }
        $bytes = ltrim(pack('N', $length), "\x00");

        return \chr(0x80 | \strlen($bytes)) . $bytes;
    }
}
