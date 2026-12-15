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

use Psr\Clock\ClockInterface;
use Silverback\ApiComponentsBundle\Entity\TwoFactor\TwoFactorPasskey;
use Silverback\ApiComponentsBundle\Entity\User\AbstractUser;
use Silverback\ApiComponentsBundle\Helper\RefererUrlResolver;
use Symfony\Component\Serializer\SerializerInterface;
use Symfony\Component\Uid\Uuid;
use Webauthn\AttestationStatement\AttestationStatementSupportManager;
use Webauthn\AttestationStatement\NoneAttestationStatementSupport;
use Webauthn\AuthenticatorAssertionResponse;
use Webauthn\AuthenticatorAssertionResponseValidator;
use Webauthn\AuthenticatorAttestationResponse;
use Webauthn\AuthenticatorAttestationResponseValidator;
use Webauthn\AuthenticatorSelectionCriteria;
use Webauthn\CeremonyStep\CeremonyStepManagerFactory;
use Webauthn\CredentialRecord;
use Webauthn\Denormalizer\WebauthnSerializerFactory;
use Webauthn\PublicKeyCredential;
use Webauthn\PublicKeyCredentialCreationOptions;
use Webauthn\PublicKeyCredentialDescriptor;
use Webauthn\PublicKeyCredentialParameters;
use Webauthn\PublicKeyCredentialRequestOptions;
use Webauthn\PublicKeyCredentialRpEntity;
use Webauthn\PublicKeyCredentialUserEntity;
use Webauthn\TrustPath\EmptyTrustPath;

final class Passkeys
{
    public const string ASSERTION = 'passkey_assertion';
    public const string REGISTRATION = 'passkey_registration';
    public const int LIFETIME = 300;
    private const array ALGORITHMS = [-7, -257];

    private ?SerializerInterface $serializer = null;

    /**
     * @param list<string> $allowedOrigins
     */
    public function __construct(
        private readonly ?string $rpId,
        private readonly string $rpName,
        private readonly array $allowedOrigins,
        private readonly SignedTokens $tokens,
        private readonly TwoFactorStore $store,
        private readonly ClockInterface $clock,
        private readonly ?string $defaultOrigin = null,
    ) {
    }

    public function isEnabled(): bool
    {
        return null !== $this->relyingPartyId() && [] !== $this->origins();
    }

    /**
     * @return array<string, mixed>
     */
    public function requestOptions(AbstractUser $user, string $binding): array
    {
        $options = PublicKeyCredentialRequestOptions::create(
            $this->tokens->issue(self::ASSERTION, (string) $user->getId(), self::LIFETIME, ['b' => self::bindingHash($binding)]),
            rpId: $this->relyingPartyId(),
            allowCredentials: array_map(self::descriptor(...), $this->store->passkeys($user)),
            userVerification: AuthenticatorSelectionCriteria::USER_VERIFICATION_REQUIREMENT_PREFERRED,
            timeout: self::LIFETIME * 1000,
        );

        return $this->toArray($options);
    }

    /**
     * @return array<string, mixed>
     */
    public function creationOptions(AbstractUser $user, string $binding): array
    {
        $options = PublicKeyCredentialCreationOptions::create(
            PublicKeyCredentialRpEntity::create($this->rpName, $this->relyingPartyId()),
            PublicKeyCredentialUserEntity::create($user->getUsername(), (string) $user->getId(), $user->getUsername()),
            $this->tokens->issue(self::REGISTRATION, (string) $user->getId(), self::LIFETIME, ['b' => self::bindingHash($binding)]),
            array_map(static fn (int $algorithm): PublicKeyCredentialParameters => PublicKeyCredentialParameters::create('public-key', $algorithm), self::ALGORITHMS),
            AuthenticatorSelectionCriteria::create(residentKey: AuthenticatorSelectionCriteria::RESIDENT_KEY_REQUIREMENT_PREFERRED),
            PublicKeyCredentialCreationOptions::ATTESTATION_CONVEYANCE_PREFERENCE_NONE,
            array_map(self::descriptor(...), $this->store->passkeys($user)),
            self::LIFETIME * 1000,
        );

        return $this->toArray($options);
    }

    public function verifyAssertion(AbstractUser $user, mixed $credential, string $binding): bool
    {
        if (!$this->isEnabled()) {
            return false;
        }
        $publicKeyCredential = $this->load($credential);
        if (!$publicKeyCredential?->response instanceof AuthenticatorAssertionResponse) {
            return false;
        }
        $response = $publicKeyCredential->response;
        $challenge = $this->challenge(self::ASSERTION, $user, $response->clientDataJSON->challenge, $binding);
        if (null === $challenge) {
            return false;
        }
        $passkey = $this->find($user, $publicKeyCredential->rawId);
        if (null === $passkey) {
            return false;
        }
        $options = PublicKeyCredentialRequestOptions::create($response->clientDataJSON->challenge, rpId: $this->relyingPartyId(), allowCredentials: [self::descriptor($passkey)], userVerification: AuthenticatorSelectionCriteria::USER_VERIFICATION_REQUIREMENT_PREFERRED);
        try {
            $record = AuthenticatorAssertionResponseValidator::create($this->ceremonies()->requestCeremony())->check(self::record($passkey), $response, $options, (string) $this->relyingPartyId(), (string) $user->getId());
        } catch (\Throwable) {
            return false;
        }

        return $this->store->claimPasskeyUse($passkey, $challenge['iat'], $record->counter, $record->backupStatus, $record->uvInitialized);
    }

    public function register(AbstractUser $user, mixed $credential, string $binding, string $name): ?TwoFactorPasskey
    {
        if (!$this->isEnabled()) {
            return null;
        }
        $publicKeyCredential = $this->load($credential);
        if (!$publicKeyCredential?->response instanceof AuthenticatorAttestationResponse) {
            return null;
        }
        $response = $publicKeyCredential->response;
        if (null === $this->challenge(self::REGISTRATION, $user, $response->clientDataJSON->challenge, $binding)) {
            return null;
        }
        $options = PublicKeyCredentialCreationOptions::create(
            PublicKeyCredentialRpEntity::create($this->rpName, $this->relyingPartyId()),
            PublicKeyCredentialUserEntity::create($user->getUsername(), (string) $user->getId(), $user->getUsername()),
            $response->clientDataJSON->challenge,
            array_map(static fn (int $algorithm): PublicKeyCredentialParameters => PublicKeyCredentialParameters::create('public-key', $algorithm), self::ALGORITHMS),
            AuthenticatorSelectionCriteria::create(residentKey: AuthenticatorSelectionCriteria::RESIDENT_KEY_REQUIREMENT_PREFERRED),
            PublicKeyCredentialCreationOptions::ATTESTATION_CONVEYANCE_PREFERENCE_NONE,
        );
        try {
            $record = AuthenticatorAttestationResponseValidator::create($this->ceremonies()->creationCeremony())->check($response, $options, (string) $this->relyingPartyId());
        } catch (\Throwable) {
            return null;
        }
        if (null !== $this->find($user, $record->publicKeyCredentialId)) {
            return null;
        }
        $passkey = new TwoFactorPasskey(
            $user,
            $name,
            self::encode($record->publicKeyCredentialId),
            self::encode($record->credentialPublicKey),
            $record->userHandle,
            $record->aaguid->toRfc4122(),
            array_values(array_filter($record->transports, is_string(...))),
            $record->counter,
            $record->backupEligible,
            $record->backupStatus,
            $record->uvInitialized,
            $this->clock->now(),
        );
        $this->store->addPasskey($passkey);

        return $passkey;
    }

    public static function bindingHash(string $binding): string
    {
        return hash('sha256', $binding);
    }

    /**
     * @return array{sub: string, iat: int, exp: int, n: string, c: array<string, scalar>}|null
     */
    private function challenge(string $purpose, AbstractUser $user, string $challenge, string $binding): ?array
    {
        $token = $this->tokens->read($purpose, $challenge);
        if (null === $token || $token['sub'] !== (string) $user->getId() || !hash_equals(self::bindingHash($binding), (string) ($token['c']['b'] ?? ''))) {
            return null;
        }

        return $token;
    }

    private function find(AbstractUser $user, string $rawId): ?TwoFactorPasskey
    {
        $id = self::encode($rawId);
        foreach ($this->store->passkeys($user) as $passkey) {
            if (hash_equals($passkey->credentialId, $id)) {
                return $passkey;
            }
        }

        return null;
    }

    private function load(mixed $credential): ?PublicKeyCredential
    {
        if (!\is_array($credential)) {
            return null;
        }
        try {
            return $this->serializer()->deserialize((string) json_encode($credential), PublicKeyCredential::class, 'json');
        } catch (\Throwable) {
            return null;
        }
    }

    private function relyingPartyId(): ?string
    {
        if (null !== $this->rpId && '' !== $this->rpId) {
            return $this->rpId;
        }
        $origin = $this->normalisedDefaultOrigin();

        return null === $origin ? null : parse_url($origin, \PHP_URL_HOST);
    }

    /**
     * @return list<string>
     */
    private function origins(): array
    {
        if ([] !== $this->allowedOrigins) {
            return $this->allowedOrigins;
        }
        $origin = $this->normalisedDefaultOrigin();

        return null === $origin ? [] : [$origin];
    }

    private function normalisedDefaultOrigin(): ?string
    {
        return null === $this->defaultOrigin ? null : RefererUrlResolver::normaliseOrigin($this->defaultOrigin);
    }

    private function ceremonies(): CeremonyStepManagerFactory
    {
        $factory = new CeremonyStepManagerFactory();
        $factory->setAllowedOrigins($this->origins());

        return $factory;
    }

    /**
     * @return array<string, mixed>
     */
    private function toArray(object $options): array
    {
        $data = json_decode($this->serializer()->serialize($options, 'json', ['skip_null_values' => true, 'json_encode_options' => \JSON_THROW_ON_ERROR]), true);

        return \is_array($data) ? $data : [];
    }

    private function serializer(): SerializerInterface
    {
        return $this->serializer ??= (new WebauthnSerializerFactory(AttestationStatementSupportManager::create([new NoneAttestationStatementSupport()])))->create();
    }

    private static function descriptor(TwoFactorPasskey $passkey): PublicKeyCredentialDescriptor
    {
        return PublicKeyCredentialDescriptor::create(PublicKeyCredentialDescriptor::CREDENTIAL_TYPE_PUBLIC_KEY, self::decode($passkey->credentialId), $passkey->transports);
    }

    private static function record(TwoFactorPasskey $passkey): CredentialRecord
    {
        return CredentialRecord::create(
            self::decode($passkey->credentialId),
            PublicKeyCredentialDescriptor::CREDENTIAL_TYPE_PUBLIC_KEY,
            $passkey->transports,
            PublicKeyCredentialCreationOptions::ATTESTATION_CONVEYANCE_PREFERENCE_NONE,
            EmptyTrustPath::create(),
            Uuid::fromString($passkey->aaguid),
            self::decode($passkey->publicKey),
            $passkey->userHandle,
            (int) $passkey->signCount,
            null,
            $passkey->backupEligible,
            $passkey->backupStatus,
            $passkey->uvInitialized,
        );
    }

    private static function encode(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }

    private static function decode(string $text): string
    {
        return (string) base64_decode(strtr($text, '-_', '+/'), true);
    }
}
