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
use Silverback\ApiComponentsBundle\Exception\ProviderException;
use Silverback\ApiComponentsBundle\Helper\Sso\IdToken\IdTokenValidator;
use Silverback\ApiComponentsBundle\Helper\Sso\IdToken\JwksProvider;
use Silverback\ApiComponentsBundle\Tests\Functional\TestBundle\Stub\SsoProviderStub;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class IdTokenValidatorTest extends TestCase
{
    private const string NOW = '2026-12-09 12:00:00';

    public function test_a_valid_token_answers_its_claims(): void
    {
        $claims = self::validate(SsoProviderStub::idToken(['email' => 'user@example.com'] + self::claims()));

        self::assertSame(['email', 'iss', 'sub', 'aud', 'nonce', 'iat', 'exp'], array_keys($claims));
        self::assertSame(['https://issuer.example', 'subject', ['client'], 'nonce', 'user@example.com'], [$claims['iss'], $claims['sub'], $claims['aud'], $claims['nonce'], $claims['email']]);
    }

    public function test_the_issuer_check_is_given_the_claims(): void
    {
        $seen = null;

        self::validate(SsoProviderStub::idToken(self::claims()), static function (array $claims) use (&$seen): bool {
            $seen = $claims;

            return true;
        });

        self::assertSame('https://issuer.example', $seen['iss'] ?? null);
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string}>
     */
    public static function invalidClaims(): iterable
    {
        $now = (new \DateTimeImmutable(self::NOW))->getTimestamp();
        yield 'another audience' => [['aud' => 'other'], 'The ID token is not valid.'];
        yield 'another nonce' => [['nonce' => 'other'], 'The ID token is not valid.'];
        yield 'no nonce' => [['nonce' => null], 'The ID token is not valid.'];
        yield 'expired beyond the leeway' => [['exp' => $now - 61], 'The ID token is not valid.'];
        yield 'issued beyond the leeway' => [['iat' => $now + 61], 'The ID token is not valid.'];
        yield 'not yet valid beyond the leeway' => [['nbf' => $now + 61], 'The ID token is not valid.'];
        yield 'no expiry' => [['exp' => null], 'The ID token has no expiry.'];
        yield 'no issuer' => [['iss' => null], 'The ID token is not from the expected issuer.'];
        yield 'no subject' => [['sub' => null], 'The ID token is not from the expected issuer.'];
        yield 'an empty subject' => [['sub' => ''], 'The ID token is not from the expected issuer.'];
    }

    /**
     * @param array<string, mixed> $claims
     */
    #[DataProvider('invalidClaims')]
    public function test_a_token_with_invalid_claims_is_refused(array $claims, string $message): void
    {
        $this->expectException(ProviderException::class);
        $this->expectExceptionMessage($message);

        self::validate(SsoProviderStub::idToken(array_filter(array_replace(self::claims(), $claims), static fn (mixed $value): bool => null !== $value)));
    }

    public function test_the_leeway_is_60_seconds(): void
    {
        $now = (new \DateTimeImmutable(self::NOW))->getTimestamp();

        self::assertSame('subject', self::validate(SsoProviderStub::idToken(array_replace(self::claims(), ['exp' => $now - 59, 'iat' => $now + 60, 'nbf' => $now + 60])))['sub']);
    }

    public function test_a_refused_issuer_is_refused(): void
    {
        $this->expectExceptionMessage('The ID token is not from the expected issuer.');

        self::validate(SsoProviderStub::idToken(self::claims()), static fn (): bool => false);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function invalidTokens(): iterable
    {
        $claims = self::claims();
        yield 'not a token' => ['not-a-token', 'The ID token could not be read.'];
        yield 'no algorithm' => [SsoProviderStub::idToken($claims, ['kid' => SsoProviderStub::KID]), 'The ID token is not signed with RS256 and a key id.'];
        yield 'none' => [SsoProviderStub::idToken($claims, ['alg' => 'none', 'kid' => SsoProviderStub::KID]), 'The ID token is not signed with RS256 and a key id.'];
        yield 'another algorithm' => [SsoProviderStub::idToken($claims, ['alg' => 'RS512', 'kid' => SsoProviderStub::KID]), 'The ID token is not signed with RS256 and a key id.'];
        yield 'no key id' => [SsoProviderStub::idToken($claims, ['alg' => 'RS256']), 'The ID token is not signed with RS256 and a key id.'];
        yield 'a key id that is not a string' => [SsoProviderStub::idToken($claims, ['alg' => 'RS256', 'kid' => 1]), 'The ID token is not signed with RS256 and a key id.'];
        yield 'an unknown key' => [SsoProviderStub::idToken($claims, ['alg' => 'RS256', 'kid' => 'unknown']), 'The ID token is signed with an unknown key.'];
        yield 'another signer' => [SsoProviderStub::idToken($claims, ['alg' => 'RS256', 'kid' => SsoProviderStub::KID], SsoProviderStub::otherPrivateKey()), 'The ID token is not valid.'];
    }

    #[DataProvider('invalidTokens')]
    public function test_a_token_not_signed_by_a_published_key_is_refused(string $token, string $message): void
    {
        $this->expectException(ProviderException::class);
        $this->expectExceptionMessage($message);

        self::validate($token);
    }

    /**
     * @return array<string, mixed>
     */
    private static function claims(): array
    {
        $now = (new \DateTimeImmutable(self::NOW))->getTimestamp();

        return ['iss' => 'https://issuer.example', 'sub' => 'subject', 'aud' => 'client', 'nonce' => 'nonce', 'iat' => $now, 'exp' => $now + 300];
    }

    /**
     * @return array<string, mixed>
     */
    private static function validate(string $token, ?\Closure $isIssuer = null): array
    {
        $clock = new MockClock(self::NOW);
        $jwks = new JwksProvider(new MockHttpClient(new MockResponse((string) json_encode(SsoProviderStub::jwks()))), new ArrayAdapter(), $clock);

        return (new IdTokenValidator($jwks, $clock))->validate($token, 'https://issuer.example/keys', 'client', 'nonce', $isIssuer ?? static fn (): bool => true);
    }
}
