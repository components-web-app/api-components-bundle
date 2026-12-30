<?php

/*
 * This file is part of the CWA API Bundle
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Cwa\ApiBundle\Exception;

use ApiPlatform\Metadata\Exception\HttpExceptionInterface;
use Cwa\ApiBundle\Helper\Idempotency\StoredIdempotencyKey;

final class IdempotencyKeyException extends \RuntimeException implements HttpExceptionInterface
{
    public const string INVALID = 'idempotency_key_invalid';
    public const string REUSED = 'idempotency_key_reused';
    public const string OTHER_USER = 'idempotency_key_other_user';
    public const string IN_PROGRESS = 'idempotency_key_in_progress';
    public const string LEASE_LOST = 'idempotency_key_lease_lost';

    /**
     * @param array<string, mixed> $first
     */
    private function __construct(string $message, public readonly string $reason, private readonly int $status, public readonly array $first = [], private readonly ?int $retryAfter = null)
    {
        parent::__construct($message);
    }

    public static function invalid(): self
    {
        return new self('The Idempotency-Key header must be a UUID.', self::INVALID, 400);
    }

    public static function reused(StoredIdempotencyKey $first): self
    {
        return new self('This idempotency key was already used for another request.', self::REUSED, 422, self::outcome($first));
    }

    public static function otherUser(StoredIdempotencyKey $first): self
    {
        return new self('This idempotency key was already used by another user.', self::OTHER_USER, 422, ['status' => $first->status]);
    }

    public static function responsePending(): self
    {
        return new self('The first request with this idempotency key is still in progress.', self::IN_PROGRESS, 409, ['status' => StoredIdempotencyKey::IN_PROGRESS], 1);
    }

    public static function inProgress(int $retryAfter): self
    {
        return new self('The first request with this idempotency key is still in progress.', self::IN_PROGRESS, 409, ['status' => StoredIdempotencyKey::IN_PROGRESS], max(1, $retryAfter));
    }

    public static function leaseLost(): self
    {
        return new self('This request held its idempotency key too long, so it was not written.', self::LEASE_LOST, 409);
    }

    public function getStatusCode(): int
    {
        return $this->status;
    }

    public function getHeaders(): array
    {
        return null === $this->retryAfter ? [] : ['Retry-After' => (string) $this->retryAfter];
    }

    /**
     * @return array<string, mixed>
     */
    private static function outcome(StoredIdempotencyKey $first): array
    {
        if (!$first->isCompleted()) {
            return ['status' => $first->status];
        }

        return ['status' => $first->status, 'responseStatus' => $first->responseStatus, 'resource' => $first->resource, 'version' => $first->version];
    }
}
