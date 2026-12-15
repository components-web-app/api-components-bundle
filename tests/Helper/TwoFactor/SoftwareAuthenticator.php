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

use CBOR\ByteStringObject;
use CBOR\MapObject;
use CBOR\NegativeIntegerObject;
use CBOR\TextStringObject;
use CBOR\UnsignedIntegerObject;

final class SoftwareAuthenticator
{
    public string $credentialId;
    public int $signCount = 0;
    private \OpenSSLAsymmetricKey $key;

    public function __construct()
    {
        $this->credentialId = random_bytes(16);
        $key = openssl_pkey_new(['curve_name' => 'prime256v1', 'private_key_type' => \OPENSSL_KEYTYPE_EC]);
        \assert($key instanceof \OpenSSLAsymmetricKey);
        $this->key = $key;
    }

    /**
     * @param array<string, mixed> $options
     *
     * @return array<string, mixed>
     */
    public function register(array $options, string $origin, ?string $rpId = null): array
    {
        $clientData = self::clientData('webauthn.create', $options['challenge'], $origin);
        $details = openssl_pkey_get_details($this->key);
        $coseKey = MapObject::create()
            ->add(UnsignedIntegerObject::create(1), UnsignedIntegerObject::create(2))
            ->add(UnsignedIntegerObject::create(3), NegativeIntegerObject::create(-7))
            ->add(NegativeIntegerObject::create(-1), UnsignedIntegerObject::create(1))
            ->add(NegativeIntegerObject::create(-2), ByteStringObject::create(str_pad($details['ec']['x'], 32, "\0", \STR_PAD_LEFT)))
            ->add(NegativeIntegerObject::create(-3), ByteStringObject::create(str_pad($details['ec']['y'], 32, "\0", \STR_PAD_LEFT)));
        $authenticatorData = hash('sha256', $rpId ?? $options['rp']['id'], true)
            . \chr(0x45)
            . pack('N', $this->signCount)
            . str_repeat("\0", 16)
            . pack('n', \strlen($this->credentialId))
            . $this->credentialId
            . $coseKey;
        $attestation = MapObject::create()
            ->add(TextStringObject::create('fmt'), TextStringObject::create('none'))
            ->add(TextStringObject::create('attStmt'), MapObject::create())
            ->add(TextStringObject::create('authData'), ByteStringObject::create($authenticatorData));

        return [
            'id' => self::encode($this->credentialId),
            'rawId' => self::encode($this->credentialId),
            'type' => 'public-key',
            'response' => [
                'clientDataJSON' => self::encode($clientData),
                'attestationObject' => self::encode((string) $attestation),
                'transports' => ['internal'],
            ],
        ];
    }

    /**
     * @param array<string, mixed> $options
     *
     * @return array<string, mixed>
     */
    public function assert(array $options, string $origin, string $userHandle, ?string $rpId = null, ?int $signCount = null): array
    {
        $this->signCount = $signCount ?? $this->signCount + 1;
        $clientData = self::clientData('webauthn.get', $options['challenge'], $origin);
        $authenticatorData = hash('sha256', $rpId ?? $options['rpId'], true) . \chr(0x05) . pack('N', $this->signCount);
        openssl_sign($authenticatorData . hash('sha256', $clientData, true), $signature, $this->key, \OPENSSL_ALGO_SHA256);

        return [
            'id' => self::encode($this->credentialId),
            'rawId' => self::encode($this->credentialId),
            'type' => 'public-key',
            'response' => [
                'clientDataJSON' => self::encode($clientData),
                'authenticatorData' => self::encode($authenticatorData),
                'signature' => self::encode($signature),
                'userHandle' => self::encode($userHandle),
            ],
        ];
    }

    private static function clientData(string $type, string $challenge, string $origin): string
    {
        return (string) json_encode(['type' => $type, 'challenge' => $challenge, 'origin' => $origin, 'crossOrigin' => false], \JSON_UNESCAPED_SLASHES);
    }

    private static function encode(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }
}
