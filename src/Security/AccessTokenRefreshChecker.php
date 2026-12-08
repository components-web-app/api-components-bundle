<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Security;

use Lcobucci\JWT\Encoding\JoseEncoder;
use Lcobucci\JWT\Exception as JwtException;
use Lcobucci\JWT\Signer;
use Lcobucci\JWT\Signer\Ecdsa\ConversionFailed;
use Lcobucci\JWT\Signer\Key\InMemory;
use Lcobucci\JWT\Token;
use Lcobucci\JWT\Token\Parser;
use Lcobucci\JWT\Validation\Constraint\SignedWith;
use Lcobucci\JWT\Validation\Validator;
use Lexik\Bundle\JWTAuthenticationBundle\Services\KeyLoader\KeyLoaderInterface;
use Silverback\ApiComponentsBundle\Exception\UnsupportedAccessTokenConfigurationException;

/**
 * @author Daniel West <daniel@silverback.is>
 */
final readonly class AccessTokenRefreshChecker
{
    private const array SIGNERS = [
        'HS256' => Signer\Hmac\Sha256::class,
        'HS384' => Signer\Hmac\Sha384::class,
        'HS512' => Signer\Hmac\Sha512::class,
        'RS256' => Signer\Rsa\Sha256::class,
        'RS384' => Signer\Rsa\Sha384::class,
        'RS512' => Signer\Rsa\Sha512::class,
        'ES256' => Signer\Ecdsa\Sha256::class,
        'ES384' => Signer\Ecdsa\Sha384::class,
        'ES512' => Signer\Ecdsa\Sha512::class,
    ];

    public function __construct(
        private ?KeyLoaderInterface $keyLoader = null,
        private ?string $algorithm = null,
        private int $clockSkew = 0,
    ) {
    }

    /**
     * @throws UnsupportedAccessTokenConfigurationException
     */
    public function isRefreshable(#[\SensitiveParameter] string $accessToken): bool
    {
        if (null === $this->keyLoader || null === $this->algorithm) {
            throw new UnsupportedAccessTokenConfigurationException('Access tokens are refreshed only with the default "lexik_jwt_authentication.encoder.lcobucci" encoder and its "lexik_jwt_authentication.jws_provider.lcobucci" provider, neither replaced nor decorated.');
        }

        $signerClass = self::SIGNERS[$this->algorithm] ?? throw new UnsupportedAccessTokenConfigurationException(\sprintf('Access tokens signed with the algorithm "%s" are not refreshed.', $this->algorithm));

        if ('' === $accessToken) {
            return false;
        }

        try {
            $token = (new Parser(new JoseEncoder()))->parse($accessToken);
        } catch (JwtException) {
            return false;
        }

        return $this->isCurrent($token) && $this->isSigned($token, new $signerClass(), $this->keyLoader);
    }

    private function isCurrent(Token $token): bool
    {
        $now = new \DateTimeImmutable(\sprintf('+%d seconds', $this->clockSkew));

        return $token->hasBeenIssuedBefore($now) && $token->isMinimumTimeBefore($now);
    }

    private function isSigned(Token $token, Signer $signer, KeyLoaderInterface $keyLoader): bool
    {
        $validator = new Validator();

        try {
            foreach (self::keys($signer, $keyLoader) as $key) {
                if ($validator->validate($token, new SignedWith($signer, InMemory::plainText($key)))) {
                    return true;
                }
            }
        } catch (ConversionFailed) {
            return false;
        } catch (\Exception $exception) {
            throw new UnsupportedAccessTokenConfigurationException(\sprintf('A key configured in "lexik_jwt_authentication" could not be used (%s).', $exception::class));
        }

        return false;
    }

    /**
     * @return iterable<string>
     */
    private static function keys(Signer $signer, KeyLoaderInterface $keyLoader): iterable
    {
        if ($signer instanceof Signer\Hmac) {
            yield $keyLoader->loadKey(KeyLoaderInterface::TYPE_PRIVATE);

            return;
        }

        yield $keyLoader->loadKey(KeyLoaderInterface::TYPE_PUBLIC);
        foreach ($keyLoader->getAdditionalPublicKeys() as $key) {
            yield $key;
        }
    }
}
