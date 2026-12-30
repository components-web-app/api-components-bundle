<?php

/*
 * This file is part of the CWA API Bundle
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Cwa\ApiBundle\Helper\Idempotency;

use Cwa\ApiBundle\Entity\User\AbstractUser;
use Cwa\ApiBundle\Exception\IdempotencyKeyException;
use Cwa\ApiBundle\Exception\IdempotentReplayException;
use Cwa\ApiBundle\Repository\Security\IdempotencyKeyRepository;
use Cwa\ApiBundle\Security\DerivedKey;
use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Core\User\UserInterface;

final readonly class IdempotencyKeys
{
    public const string HEADER = 'Idempotency-Key';
    public const string REPLAYED_HEADER = 'Idempotent-Replayed';
    public const string VERSION_HEADER = 'X-CWA-Idempotent-Version';
    public const string REQUEST_ATTRIBUTE = '_cwa_idempotency_reservation';
    public const int LEASE_SECONDS = 60;
    public const int KEEP_SECONDS = 86400;
    public const int MAX_RESPONSE_BODY_BYTES = 12582912;
    public const array RECORDED_RESPONSE_HEADERS = ['Content-Type', 'Content-Language', 'Content-Location', 'Location', 'ETag', 'Link'];

    private string $ownerKey;

    public function __construct(
        private IdempotencyKeyRepository $store,
        private ClockInterface $clock,
        #[\SensitiveParameter]
        string $secret,
    ) {
        $this->ownerKey = DerivedKey::from($secret, 'cwa_api.idempotency_key.owner');
    }

    public static function parse(string $header): string
    {
        $key = trim($header);
        if (\strlen($key) > 2 && str_starts_with($key, '"') && str_ends_with($key, '"')) {
            $key = substr($key, 1, -1);
        }
        if (36 !== \strlen($key) || !Uuid::isValid($key)) {
            throw IdempotencyKeyException::invalid();
        }

        return strtolower($key);
    }

    public function reserve(string $key, UserInterface $user, Request $request, ?string $resourceClass): IdempotencyReservation
    {
        if ($this->store->isInTransaction()) {
            throw new \LogicException('An idempotency key must not be reserved inside a transaction, which could roll the reservation back.');
        }
        $owner = $this->owner($user);
        $fingerprint = self::fingerprint($request);
        $path = $request->getBaseUrl() . $request->getPathInfo();

        while (true) {
            $now = $this->now();
            $wanted = new StoredIdempotencyKey($key, $owner, $fingerprint, $request->getMethod(), $path, $resourceClass, StoredIdempotencyKey::IN_PROGRESS, bin2hex(random_bytes(16)), $now->modify(\sprintf('+%d seconds', self::LEASE_SECONDS)), null, null, null, $now);
            if ($this->store->insert($wanted)) {
                return new IdempotencyReservation($key, (string) $wanted->leaseToken);
            }
            $stored = $this->find($key);
            if (null === $stored) {
                continue;
            }
            if (!hash_equals($stored->owner, $owner)) {
                throw IdempotencyKeyException::otherUser($stored);
            }
            if ($stored->isCompleted()) {
                if (!hash_equals($stored->fingerprint, $fingerprint)) {
                    throw IdempotencyKeyException::reused($stored);
                }
                throw $stored->isResponded() || $stored->createdAt <= $now->modify(\sprintf('-%d seconds', self::LEASE_SECONDS)) ? new IdempotentReplayException($stored) : IdempotencyKeyException::responsePending();
            }
            if (null !== $stored->leaseExpiresAt && $stored->leaseExpiresAt <= $now) {
                if ($this->store->takeOver($stored, $wanted, $now)) {
                    return new IdempotencyReservation($key, (string) $wanted->leaseToken);
                }
                continue;
            }
            if (!hash_equals($stored->fingerprint, $fingerprint)) {
                throw IdempotencyKeyException::reused($stored);
            }
            throw IdempotencyKeyException::inProgress((int) $stored->leaseExpiresAt?->getTimestamp() - $now->getTimestamp());
        }
    }

    public function complete(IdempotencyReservation $reservation, int $responseStatus, ?string $resource, ?int $version): bool
    {
        if (!$this->store->complete($reservation->key, $reservation->leaseToken, $this->now(), $responseStatus, $resource, $version)) {
            return false;
        }
        $reservation->markCompleted($version);

        return true;
    }

    public function recordResponse(IdempotencyReservation $reservation, Response $response): bool
    {
        if (!$reservation->completed) {
            return false;
        }
        $headers = [];
        foreach (self::RECORDED_RESPONSE_HEADERS as $name) {
            $values = $response->headers->all($name);
            if ([] !== $values) {
                $headers[$name] = $values;
            }
        }
        $body = $response->getContent();
        if (!\is_string($body) || \strlen($body) > self::MAX_RESPONSE_BODY_BYTES) {
            $body = null;
        }

        return $this->store->recordResponse($reservation->key, $this->now(), $response->getStatusCode(), $headers, $body);
    }

    /**
     * @template T
     *
     * @param \Closure(): T $write
     *
     * @return T
     */
    public function transactional(\Closure $write): mixed
    {
        return $this->store->transactional($write);
    }

    public function release(IdempotencyReservation $reservation): void
    {
        if (!$reservation->completed) {
            $this->store->release($reservation->key, $reservation->leaseToken);
        }
    }

    public function find(string $key): ?StoredIdempotencyKey
    {
        $stored = $this->store->findStored($key);
        if (null === $stored) {
            return null;
        }
        $cutoff = $this->cutoff($this->now());
        if ($stored->createdAt < $cutoff) {
            $this->store->deleteIfCreatedBefore($key, $cutoff);

            return null;
        }

        return $stored;
    }

    public function purge(): int
    {
        return $this->store->deleteCreatedBefore($this->cutoff($this->now()));
    }

    private function owner(UserInterface $user): string
    {
        $id = $user instanceof AbstractUser && null !== $user->getId() ? (string) $user->getId() : $user->getUserIdentifier();

        return hash_hmac('sha256', $user::class . "\0" . strtolower($id), $this->ownerKey);
    }

    private static function fingerprint(Request $request): string
    {
        return hash('sha256', implode("\n", [$request->getMethod(), $request->getBaseUrl() . $request->getPathInfo(), (string) $request->getQueryString(), $request->getContent()]));
    }

    private function cutoff(\DateTimeImmutable $now): \DateTimeImmutable
    {
        return $now->modify(\sprintf('-%d seconds', self::KEEP_SECONDS));
    }

    private function now(): \DateTimeImmutable
    {
        $now = $this->clock->now()->setTimezone(new \DateTimeZone('UTC'));

        return $now->setTime((int) $now->format('H'), (int) $now->format('i'), (int) $now->format('s'));
    }
}
