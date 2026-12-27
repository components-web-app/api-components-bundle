<?php

/*
 * This file is part of the CWA API Bundle
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Cwa\ApiBundle\Tests\Helper\ChangeHistory;

use Lcobucci\JWT\Encoding\ChainedFormatter;
use Lcobucci\JWT\Encoding\JoseEncoder;
use Lcobucci\JWT\Signer;
use Lcobucci\JWT\Signer\Ecdsa\Sha256;
use Lcobucci\JWT\Signer\Key\InMemory;
use Lcobucci\JWT\Token\Builder;

final class ContributorsClaimSigner
{
    public const string ASSETS = __DIR__ . '/../../Functional/assets/contributors/';

    public static function publicKey(): string
    {
        return (string) file_get_contents(self::ASSETS . 'public.pem');
    }

    /**
     * @param array<string, mixed> $claims every claim but iat and exp, which are given as seconds
     */
    public static function sign(array $claims, int $issuedAt, int $expiresAt, string $privateKey = 'private.pem', ?Signer $signer = null): string
    {
        $builder = (new Builder(new JoseEncoder(), ChainedFormatter::withUnixTimestampDates()))
            ->issuedAt(new \DateTimeImmutable('@' . $issuedAt))
            ->expiresAt(new \DateTimeImmutable('@' . $expiresAt));
        if (\array_key_exists('sub', $claims)) {
            $builder = $builder->relatedTo((string) $claims['sub']);
            unset($claims['sub']);
        }
        foreach ($claims as $name => $value) {
            $builder = $builder->withClaim($name, $value);
        }
        $key = str_ends_with($privateKey, '.pem') ? InMemory::file(self::ASSETS . $privateKey) : InMemory::plainText($privateKey);

        return $builder->getToken($signer ?? new Sha256(), $key)->toString();
    }

    /**
     * @param array<string, mixed> $header
     * @param array<string, mixed> $claims
     */
    public static function unsigned(array $header, array $claims): string
    {
        $encode = static fn (array $part): string => rtrim(strtr(base64_encode((string) json_encode($part)), '+/', '-_'), '=');

        return $encode($header) . '.' . $encode($claims) . '.c2lnbmF0dXJl';
    }
}
