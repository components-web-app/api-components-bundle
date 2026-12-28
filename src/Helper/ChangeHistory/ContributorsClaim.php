<?php

/*
 * This file is part of the CWA API Bundle
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Cwa\ApiBundle\Helper\ChangeHistory;

use ApiPlatform\Metadata\Exception\ExceptionInterface;
use ApiPlatform\Metadata\IriConverterInterface;
use Cwa\ApiBundle\Entity\User\AbstractUser;
use Cwa\ApiBundle\Exception\ContributorsClaimRefusedException;
use Cwa\ApiBundle\Exception\IdempotencyKeyException;
use Cwa\ApiBundle\Helper\Idempotency\IdempotencyKeys;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use Lcobucci\JWT\Encoding\JoseEncoder;
use Lcobucci\JWT\Exception as JwtException;
use Lcobucci\JWT\Signer\Ecdsa\Sha256;
use Lcobucci\JWT\Signer\InvalidKeyProvided;
use Lcobucci\JWT\Signer\Key\InMemory;
use Lcobucci\JWT\Token\Parser;
use Lcobucci\JWT\UnencryptedToken;
use Lcobucci\JWT\Validation\Constraint\LooseValidAt;
use Lcobucci\JWT\Validation\Constraint\SignedWith;
use Lcobucci\JWT\Validation\Validator;
use Psr\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;

final readonly class ContributorsClaim
{
    public const string HEADER = 'X-CWA-Contributors';
    public const string REQUEST_ATTRIBUTE = '_cwa_change_history_contributors';
    public const string ALGORITHM = 'ES256';
    public const int MAX_CONTRIBUTORS = 50;
    public const int MAX_LIFETIME_SECONDS = 300;
    public const string LEEWAY = 'PT60S';

    /**
     * @param class-string $userClass
     * @param list<string> $additionalPublicKeys
     */
    public function __construct(
        private ?string $publicKey,
        private ClockInterface $clock,
        private IriConverterInterface $iriConverter,
        private ManagerRegistry $registry,
        private TokenStorageInterface $tokenStorage,
        private string $userClass,
        private array $additionalPublicKeys = [],
    ) {
    }

    /**
     * @return list<array{id: string, username: ?string}>|null null when the request carries no claim or no key is configured; contributors no longer stored are left out
     */
    public function verify(Request $request): ?array
    {
        if (!$request->headers->has(self::HEADER) || null === $this->publicKey || '' === trim($this->publicKey)) {
            return null;
        }
        $claims = $this->claims((string) $request->headers->get(self::HEADER), [$this->publicKey, ...$this->additionalPublicKeys]);
        if (($claims['htm'] ?? null) !== $request->getMethod()) {
            throw ContributorsClaimRefusedException::because('it is for another method');
        }
        if (($claims['htu'] ?? null) !== $request->getBaseUrl() . $request->getPathInfo()) {
            throw ContributorsClaimRefusedException::because('it is for another path');
        }
        $bodyHash = $claims['body_sha256'] ?? null;
        if (!\is_string($bodyHash) || !hash_equals(hash('sha256', $request->getContent()), $bodyHash)) {
            throw ContributorsClaimRefusedException::because('it is for another body');
        }
        $ifMatch = $request->headers->get('If-Match');
        if (null === $ifMatch || ($claims['if_match'] ?? null) !== $ifMatch) {
            throw ContributorsClaimRefusedException::because('it needs the If-Match header it was signed for');
        }
        if (\array_key_exists('idk', $claims) && !self::isForIdempotencyKey($claims['idk'], $request->headers->get(IdempotencyKeys::HEADER))) {
            throw ContributorsClaimRefusedException::because('it is for another idempotency key');
        }
        $signedInUser = $this->signedInUserIri();
        if (null === $signedInUser || ($claims['sub'] ?? null) !== $signedInUser) {
            throw ContributorsClaimRefusedException::because('it is for another user');
        }

        return $this->contributors($claims['contributors'] ?? null);
    }

    /**
     * @param list<string> $publicKeys
     *
     * @return array<string, mixed>
     */
    private function claims(string $header, array $publicKeys): array
    {
        try {
            $token = (new Parser(new JoseEncoder()))->parse($header);
        } catch (JwtException) {
            throw ContributorsClaimRefusedException::because('it cannot be read');
        }
        if (!$token instanceof UnencryptedToken || self::ALGORITHM !== $token->headers()->get('alg')) {
            throw ContributorsClaimRefusedException::because('it is not signed with ' . self::ALGORITHM);
        }
        $issuedAt = $token->claims()->get('iat');
        $expiresAt = $token->claims()->get('exp');
        if (!$issuedAt instanceof \DateTimeImmutable || !$expiresAt instanceof \DateTimeImmutable || $expiresAt <= $issuedAt || $expiresAt->getTimestamp() - $issuedAt->getTimestamp() > self::MAX_LIFETIME_SECONDS) {
            throw ContributorsClaimRefusedException::because(\sprintf('it needs iat and an exp at most %d seconds after it', self::MAX_LIFETIME_SECONDS));
        }
        $validator = new Validator();
        $signed = false;
        foreach ($publicKeys as $publicKey) {
            try {
                $signed = $validator->validate($token, new SignedWith(new Sha256(), InMemory::plainText($publicKey)));
            } catch (InvalidKeyProvided $exception) {
                throw new \LogicException('A change_history.contributors key is not a P-256 public key in PEM.', 0, $exception);
            }
            if ($signed) {
                break;
            }
        }
        if (!$signed || !$validator->validate($token, new LooseValidAt($this->clock, new \DateInterval(self::LEEWAY)))) {
            throw ContributorsClaimRefusedException::because('its signature or time is not valid');
        }

        return $token->claims()->all();
    }

    private static function isForIdempotencyKey(mixed $claimed, ?string $header): bool
    {
        if (!\is_string($claimed) || null === $header) {
            return false;
        }
        try {
            return strtolower($claimed) === IdempotencyKeys::parse($header);
        } catch (IdempotencyKeyException) {
            return false;
        }
    }

    private function signedInUserIri(): ?string
    {
        $user = $this->tokenStorage->getToken()?->getUser();
        if (!$user instanceof AbstractUser || null === $user->getId()) {
            return null;
        }
        try {
            return $this->iriConverter->getIriFromResource($user);
        } catch (ExceptionInterface) {
            return null;
        }
    }

    /**
     * @return list<array{id: string, username: ?string}>
     */
    private function contributors(mixed $iris): array
    {
        if (!\is_array($iris) || !array_is_list($iris) || [] === $iris || \count($iris) > self::MAX_CONTRIBUTORS || \count($iris) !== \count(array_unique($iris, \SORT_REGULAR))) {
            throw ContributorsClaimRefusedException::because(\sprintf('contributors must be a list of 1 to %d distinct user IRIs', self::MAX_CONTRIBUTORS));
        }
        $ids = [];
        foreach ($iris as $iri) {
            $ids[] = $this->userId($iri);
        }
        $entityManager = $this->registry->getManagerForClass($this->userClass);
        if (!$entityManager instanceof EntityManagerInterface) {
            throw new \LogicException(\sprintf('%s has no entity manager.', $this->userClass));
        }
        $usernames = [];
        foreach ($entityManager->createQuery(\sprintf('SELECT u.id, u.username FROM %s u WHERE u.id IN (:ids)', $this->userClass))->setParameter('ids', $ids)->getArrayResult() as $row) {
            $usernames[strtolower((string) $row['id'])] = $row['username'];
        }
        $contributors = [];
        foreach ($ids as $id) {
            if (\array_key_exists($id, $usernames)) {
                $contributors[] = ['id' => $id, 'username' => $usernames[$id]];
            }
        }

        return $contributors;
    }

    private function userId(mixed $iri): string
    {
        if (!\is_string($iri)) {
            throw ContributorsClaimRefusedException::because('a contributor is not a user');
        }
        try {
            $user = $this->iriConverter->getResourceFromIri($iri, ['fetch_data' => false]);
        } catch (ExceptionInterface) {
            throw ContributorsClaimRefusedException::because('a contributor is not a user');
        }
        if (!$user instanceof $this->userClass || !$user instanceof AbstractUser || null === $user->getId()) {
            throw ContributorsClaimRefusedException::because('a contributor is not a user');
        }

        return strtolower((string) $user->getId());
    }
}
