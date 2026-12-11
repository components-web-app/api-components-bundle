<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Tests\Security;

trait ForgedTokenTrait
{
    /**
     * @param array<string, mixed> $claims
     */
    protected static function forgeToken(string $forgery, string $genuine, array $claims, string $publicKey): string
    {
        [$header, , $signature] = explode('.', $genuine);
        $payload = self::encodePart(json_encode($claims, \JSON_THROW_ON_ERROR));
        $none = self::encodePart('{"typ":"JWT","alg":"none"}');
        $hmac = self::encodePart('{"typ":"JWT","alg":"HS256"}');

        return match ($forgery) {
            'garbage signature' => "$header.$payload." . self::encodePart(random_bytes(256)),
            'empty signature' => "$header.$payload.",
            'alg none' => "$none.$payload." . self::encodePart(random_bytes(256)),
            'alg none, empty signature' => "$none.$payload.",
            'another key' => "$header.$payload." . self::encodePart(self::rsaSignature("$header.$payload", self::newRsaPrivateKey())),
            'altered payload' => "$header.$payload.$signature",
            'public key as HMAC secret' => "$hmac.$payload." . self::encodePart(hash_hmac('sha256', "$hmac.$payload", $publicKey, true)),
        };
    }

    protected static function newRsaPrivateKey(): string
    {
        $key = openssl_pkey_new(['private_key_type' => \OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 2048]);
        \assert(false !== $key);
        openssl_pkey_export($key, $pem);

        return $pem;
    }

    protected static function publicKeyOf(string $privateKey): string
    {
        $key = openssl_pkey_get_private($privateKey);
        \assert(false !== $key);

        return openssl_pkey_get_details($key)['key'];
    }

    /**
     * @template T
     *
     * @param list<string>              $keys
     * @param callable(list<string>): T $callback
     *
     * @return T
     */
    protected static function withKeyFiles(array $keys, callable $callback): mixed
    {
        $files = [];
        foreach ($keys as $key) {
            $files[] = $file = (string) tempnam(sys_get_temp_dir(), 'acb-key-');
            file_put_contents($file, $key);
        }

        try {
            return $callback($files);
        } finally {
            array_map(unlink(...), $files);
        }
    }

    private static function rsaSignature(string $data, string $privateKey): string
    {
        openssl_sign($data, $signature, $privateKey, \OPENSSL_ALGO_SHA256);

        return $signature;
    }

    private static function encodePart(string $data): string
    {
        return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
    }
}
