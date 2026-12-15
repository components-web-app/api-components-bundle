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

use Lcobucci\JWT\Encoding\JoseEncoder;
use Lcobucci\JWT\Exception as JwtException;
use Lcobucci\JWT\Signer\Key\InMemory;
use Lcobucci\JWT\Signer\Rsa\Sha256;
use Lcobucci\JWT\Token\Parser;
use Lcobucci\JWT\UnencryptedToken;
use Lcobucci\JWT\Validation\Constraint\HasClaimWithValue;
use Lcobucci\JWT\Validation\Constraint\LooseValidAt;
use Lcobucci\JWT\Validation\Constraint\PermittedFor;
use Lcobucci\JWT\Validation\Constraint\SignedWith;
use Lcobucci\JWT\Validation\Validator;
use Psr\Clock\ClockInterface;
use Silverback\ApiComponentsBundle\Exception\ProviderException;

final readonly class IdTokenValidator
{
    public const string LEEWAY = 'PT60S';

    public function __construct(private JwksProvider $jwks, private ClockInterface $clock)
    {
    }

    /**
     * @param \Closure(array<string, mixed>): bool $isIssuer
     *
     * @return array<string, mixed>
     */
    public function validate(#[\SensitiveParameter] string $idToken, string $jwksUri, string $audience, string $nonce, \Closure $isIssuer): array
    {
        try {
            $token = (new Parser(new JoseEncoder()))->parse($idToken);
        } catch (JwtException $exception) {
            throw new ProviderException('The ID token could not be read.', 0, $exception);
        }
        if (!$token instanceof UnencryptedToken) {
            throw new ProviderException('The ID token could not be read.');
        }
        $kid = $token->headers()->get('kid');
        if ('RS256' !== $token->headers()->get('alg') || !\is_string($kid)) {
            throw new ProviderException('The ID token is not signed with RS256 and a key id.');
        }
        $pem = $this->jwks->key($jwksUri, $kid);
        if (null === $pem || '' === $pem) {
            throw new ProviderException('The ID token is signed with an unknown key.');
        }
        if (!$token->claims()->has('exp')) {
            throw new ProviderException('The ID token has no expiry.');
        }
        try {
            (new Validator())->assert(
                $token,
                new SignedWith(new Sha256(), InMemory::plainText($pem)),
                new PermittedFor($audience),
                new LooseValidAt($this->clock, new \DateInterval(self::LEEWAY)),
                new HasClaimWithValue('nonce', $nonce),
            );
        } catch (JwtException $exception) {
            throw new ProviderException('The ID token is not valid.', 0, $exception);
        }
        $claims = $token->claims()->all();
        if (!\is_string($claims['iss'] ?? null) || !\is_string($claims['sub'] ?? null) || '' === $claims['sub'] || !$isIssuer($claims)) {
            throw new ProviderException('The ID token is not from the expected issuer.');
        }

        return $claims;
    }
}
