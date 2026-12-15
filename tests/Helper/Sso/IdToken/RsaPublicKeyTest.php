<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Tests\Helper\Sso\IdToken;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Silverback\ApiComponentsBundle\Helper\Sso\IdToken\RsaPublicKey;

final class RsaPublicKeyTest extends TestCase
{
    /**
     * @return iterable<string, array{int}>
     */
    public static function sizes(): iterable
    {
        yield '1024 bits' => [1024];
        yield '2048 bits' => [2048];
        yield '4096 bits' => [4096];
    }

    #[DataProvider('sizes')]
    public function test_a_jwk_becomes_the_pem_openssl_writes_for_the_same_key(int $bits): void
    {
        $details = openssl_pkey_get_details(openssl_pkey_new(['private_key_bits' => $bits, 'private_key_type' => \OPENSSL_KEYTYPE_RSA]));

        $pem = RsaPublicKey::fromJwk(['kty' => 'RSA', 'n' => self::base64Url($details['rsa']['n']), 'e' => self::base64Url($details['rsa']['e'])]);

        self::assertSame($details['key'], $pem);
    }

    public function test_integers_are_encoded_as_positive_der_integers(): void
    {
        self::assertSame(
            "\x30\x1b\x30\x0d\x06\x09\x2a\x86\x48\x86\xf7\x0d\x01\x01\x01\x05\x00\x03\x0a\x00\x30\x07\x02\x02\x00\x80\x02\x01\x01",
            self::der(RsaPublicKey::pem("\x00\x00\x80", "\x00\x01")),
        );
    }

    public function test_an_empty_integer_is_zero(): void
    {
        self::assertStringEndsWith("\x30\x06\x02\x01\x00\x02\x01\x01", self::der(RsaPublicKey::pem('', "\x01")));
    }

    public function test_a_length_of_128_bytes_or_more_is_written_in_long_form(): void
    {
        $der = self::der(RsaPublicKey::pem(str_repeat("\x01", 300), "\x01"));

        self::assertSame("\x30\x82\x01\x4b", substr($der, 0, 4));
        self::assertStringContainsString("\x02\x82\x01\x2c" . str_repeat("\x01", 300), $der);
        self::assertStringContainsString("\x02\x81\x80", self::der(RsaPublicKey::pem(str_repeat("\x01", 128), "\x01")));
        self::assertStringContainsString("\x02\x7f", self::der(RsaPublicKey::pem(str_repeat("\x01", 127), "\x01")));
    }

    public function test_the_pem_is_wrapped_at_64_characters(): void
    {
        $lines = explode("\n", RsaPublicKey::pem(str_repeat("\x01", 300), "\x01"));

        self::assertSame('-----BEGIN PUBLIC KEY-----', $lines[0]);
        self::assertSame(64, \strlen($lines[1]));
        self::assertSame('-----END PUBLIC KEY-----', $lines[\count($lines) - 2]);
        self::assertSame('', $lines[\count($lines) - 1]);
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function refused(): iterable
    {
        $key = ['kty' => 'RSA', 'n' => 'AQAB', 'e' => 'AQAB'];
        yield 'not an array' => ['key'];
        yield 'an elliptic curve key' => [['kty' => 'EC'] + $key];
        yield 'no key type' => [['n' => 'AQAB', 'e' => 'AQAB']];
        yield 'an encryption key' => [['use' => 'enc'] + $key];
        yield 'another algorithm' => [['alg' => 'RS512'] + $key];
        yield 'no modulus' => [['kty' => 'RSA', 'e' => 'AQAB']];
        yield 'no exponent' => [['kty' => 'RSA', 'n' => 'AQAB']];
        yield 'a modulus that is not a string' => [['n' => 1] + $key];
        yield 'an empty modulus' => [['n' => ''] + $key];
        yield 'standard base64' => [['n' => 'AQ+B'] + $key];
        yield 'padding' => [['n' => 'AQ=='] + $key];
    }

    #[DataProvider('refused')]
    public function test_only_an_rs256_signing_key_is_read(mixed $jwk): void
    {
        self::assertNull(RsaPublicKey::fromJwk($jwk));
    }

    public function test_a_key_that_names_its_use_and_algorithm_is_read(): void
    {
        self::assertNotNull(RsaPublicKey::fromJwk(['kty' => 'RSA', 'use' => 'sig', 'alg' => 'RS256', 'n' => 'AQAB', 'e' => 'AQAB']));
    }

    private static function der(string $pem): string
    {
        return (string) base64_decode(str_replace(['-----BEGIN PUBLIC KEY-----', '-----END PUBLIC KEY-----', "\n"], '', $pem), true);
    }

    private static function base64Url(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }
}
