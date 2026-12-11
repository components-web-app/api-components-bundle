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

use Lexik\Bundle\JWTAuthenticationBundle\Services\JWSProvider\LcobucciJWSProvider;
use Lexik\Bundle\JWTAuthenticationBundle\Services\KeyLoader\KeyLoaderInterface;
use Lexik\Bundle\JWTAuthenticationBundle\Services\KeyLoader\RawKeyLoader;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Silverback\ApiComponentsBundle\Exception\UnsupportedAccessTokenConfigurationException;
use Silverback\ApiComponentsBundle\Security\AccessTokenRefreshChecker;

final class AccessTokenRefreshCheckerTest extends TestCase
{
    use ForgedTokenTrait;

    #[DataProvider('algorithms')]
    public function test_a_genuine_expired_token_is_refreshable_with_every_algorithm_lexik_supports(string $algorithm): void
    {
        $keyLoader = self::keyLoader($algorithm);

        self::assertTrue((new AccessTokenRefreshChecker($keyLoader, $algorithm))->isRefreshable(self::token($keyLoader, $algorithm)));
    }

    #[DataProvider('algorithms')]
    public function test_a_token_signed_by_another_key_is_not_refreshable(string $algorithm): void
    {
        $token = self::token(self::keyLoader($algorithm), $algorithm);

        self::assertFalse((new AccessTokenRefreshChecker(self::keyLoader($algorithm), $algorithm))->isRefreshable($token));
    }

    #[DataProvider('algorithms')]
    public function test_a_token_with_a_signature_of_the_wrong_length_is_not_refreshable(string $algorithm): void
    {
        $keyLoader = self::keyLoader($algorithm);
        $token = self::token($keyLoader, $algorithm);

        self::assertFalse((new AccessTokenRefreshChecker($keyLoader, $algorithm))->isRefreshable(substr($token, 0, (int) strrpos($token, '.')) . '.AAAA'));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function algorithms(): iterable
    {
        foreach (['HS256', 'HS384', 'HS512', 'RS256', 'RS384', 'RS512', 'ES256', 'ES384', 'ES512'] as $algorithm) {
            yield $algorithm => [$algorithm];
        }
    }

    #[DataProvider('forgeries')]
    public function test_a_forged_token_is_not_refreshable(string $forgery): void
    {
        $keyLoader = self::keyLoader('RS256');
        $publicKey = $keyLoader->loadKey(KeyLoaderInterface::TYPE_PUBLIC);
        $forged = self::forgeToken($forgery, self::token($keyLoader, 'RS256'), ['iat' => time() - 900, 'exp' => time() - 300, 'username' => 'admin'], $publicKey);

        self::assertFalse((new AccessTokenRefreshChecker($keyLoader, 'RS256'))->isRefreshable($forged));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function forgeries(): iterable
    {
        foreach (['garbage signature', 'empty signature', 'alg none', 'alg none, empty signature', 'another key', 'altered payload', 'public key as HMAC secret'] as $forgery) {
            yield $forgery => [$forgery];
        }
    }

    public function test_a_string_that_is_not_a_token_is_not_refreshable(): void
    {
        $checker = new AccessTokenRefreshChecker(self::keyLoader('HS256'), 'HS256');

        self::assertFalse($checker->isRefreshable(''));
        self::assertFalse($checker->isRefreshable('x.x.x'));
        self::assertFalse($checker->isRefreshable('not a token'));
    }

    public function test_a_token_signed_with_the_pair_of_an_additional_public_key_is_refreshable(): void
    {
        $previous = self::keyLoader('RS256');
        $token = self::token($previous, 'RS256');
        $privateKey = self::newRsaPrivateKey();

        self::assertTrue(self::withKeyFiles(
            [self::publicKeyOf(self::newRsaPrivateKey()), $previous->loadKey(KeyLoaderInterface::TYPE_PUBLIC)],
            static fn (array $files): bool => (new AccessTokenRefreshChecker(new RawKeyLoader($privateKey, null, '', $files), 'RS256'))->isRefreshable($token),
        ));
    }

    public function test_an_additional_public_key_is_never_an_hmac_secret(): void
    {
        $publicKey = self::publicKeyOf(self::newRsaPrivateKey());
        $token = self::token(new RawKeyLoader($publicKey), 'HS256');

        self::assertFalse(self::withKeyFiles(
            [$publicKey],
            static fn (array $files): bool => (new AccessTokenRefreshChecker(new RawKeyLoader(bin2hex(random_bytes(32)), $publicKey, '', $files), 'HS256'))->isRefreshable($token),
        ));
    }

    /**
     * @param array<string, int> $claims
     */
    #[DataProvider('timeClaims')]
    public function test_only_expiry_is_ignored_and_the_clock_skew_applies_to_the_other_time_claims(array $claims, int $clockSkew, bool $refreshable): void
    {
        $keyLoader = self::keyLoader('HS256');
        $token = self::token($keyLoader, 'HS256', $claims);

        self::assertSame($refreshable, (new AccessTokenRefreshChecker($keyLoader, 'HS256', $clockSkew))->isRefreshable($token));
    }

    /**
     * @return iterable<string, array{array<string, int>, int, bool}>
     */
    public static function timeClaims(): iterable
    {
        yield 'issued and usable in the past' => [['iat' => -900, 'nbf' => -900], 0, true];
        yield 'issued in the future' => [['iat' => 300], 0, false];
        yield 'issued in the future, within the clock skew' => [['iat' => 300], 600, true];
        yield 'issued beyond the clock skew' => [['iat' => 900], 600, false];
        yield 'not usable yet' => [['nbf' => 300], 0, false];
        yield 'not usable yet, within the clock skew' => [['nbf' => 300], 600, true];
        yield 'not usable until after the clock skew' => [['nbf' => 900], 600, false];
    }

    public function test_an_unknown_encoder_or_provider_is_unsupported(): void
    {
        $this->expectException(UnsupportedAccessTokenConfigurationException::class);
        $this->expectExceptionMessage('only with the default "lexik_jwt_authentication.encoder.lcobucci" encoder');

        (new AccessTokenRefreshChecker())->isRefreshable('a.b.c');
    }

    public function test_a_missing_algorithm_is_unsupported(): void
    {
        $this->expectException(UnsupportedAccessTokenConfigurationException::class);
        $this->expectExceptionMessage('only with the default "lexik_jwt_authentication.encoder.lcobucci" encoder');

        (new AccessTokenRefreshChecker(self::keyLoader('HS256')))->isRefreshable('a.b.c');
    }

    public function test_an_unknown_algorithm_is_unsupported(): void
    {
        $this->expectException(UnsupportedAccessTokenConfigurationException::class);
        $this->expectExceptionMessage('Access tokens signed with the algorithm "PS256" are not refreshed.');

        (new AccessTokenRefreshChecker(self::keyLoader('RS256'), 'PS256'))->isRefreshable('a.b.c');
    }

    public function test_a_key_that_cannot_be_used_is_unsupported_and_the_message_carries_no_key(): void
    {
        $token = self::token(self::keyLoader('RS256'), 'RS256');

        try {
            (new AccessTokenRefreshChecker(new RawKeyLoader('private', 'not-a-public-key'), 'RS256'))->isRefreshable($token);
        } catch (UnsupportedAccessTokenConfigurationException $exception) {
            self::assertSame('A key configured in "lexik_jwt_authentication" could not be used (Lcobucci\JWT\Signer\InvalidKeyProvided).', $exception->getMessage());
            self::assertNull($exception->getPrevious());

            return;
        }

        self::fail('The key was used.');
    }

    private static function keyLoader(string $algorithm): RawKeyLoader
    {
        return new RawKeyLoader(match ($algorithm) {
            'HS256', 'HS384', 'HS512' => bin2hex(random_bytes(64)),
            'RS256', 'RS384', 'RS512' => self::newRsaPrivateKey(),
            'ES256' => self::newEcPrivateKey('prime256v1'),
            'ES384' => self::newEcPrivateKey('secp384r1'),
            'ES512' => self::newEcPrivateKey('secp521r1'),
        }, null, '');
    }

    /**
     * @param array<string, int> $claims
     */
    private static function token(KeyLoaderInterface $keyLoader, string $algorithm, array $claims = []): string
    {
        $now = time();
        $payload = ['username' => 'user'];
        foreach ($claims + ['iat' => -900, 'exp' => -300] as $name => $offset) {
            $payload[$name] = new \DateTimeImmutable('@' . ($now + $offset));
        }

        return (new LcobucciJWSProvider($keyLoader, $algorithm, null, 0))->create($payload)->getToken();
    }

    private static function newEcPrivateKey(string $curve): string
    {
        $key = openssl_pkey_new(['private_key_type' => \OPENSSL_KEYTYPE_EC, 'curve_name' => $curve]);
        \assert(false !== $key);
        openssl_pkey_export($key, $pem);

        return $pem;
    }
}
