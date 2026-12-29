<?php

/*
 * This file is part of the CWA API Bundle
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Cwa\ApiBundle\DataProcessor\StateProcessor;

use ApiPlatform\Metadata\Exception\ExceptionInterface;
use ApiPlatform\Metadata\HttpOperation;
use ApiPlatform\Metadata\IriConverterInterface;
use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use Cwa\ApiBundle\Entity\Utility\VersionedInterface;
use Cwa\ApiBundle\Exception\IdempotencyKeyException;
use Cwa\ApiBundle\Helper\Idempotency\IdempotencyKeys;
use Cwa\ApiBundle\Helper\Idempotency\IdempotencyReservation;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * @implements ProcessorInterface<mixed, mixed>
 */
final readonly class IdempotencyKeyStateProcessor implements ProcessorInterface
{
    /**
     * @param ProcessorInterface<mixed, mixed> $decorated
     */
    public function __construct(
        private ProcessorInterface $decorated,
        private IdempotencyKeys $keys,
        private IriConverterInterface $iriConverter,
    ) {
    }

    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): mixed
    {
        $request = $context['request'] ?? null;
        $reservation = $request instanceof Request ? $request->attributes->get(IdempotencyKeys::REQUEST_ATTRIBUTE) : null;
        if (!$reservation instanceof IdempotencyReservation || $reservation->completed || !$operation instanceof HttpOperation) {
            return $this->decorated->process($data, $operation, $uriVariables, $context);
        }

        $deleted = HttpOperation::METHOD_DELETE === $operation->getMethod();
        $deletedIri = $deleted ? $this->iri($data) : null;

        return $this->keys->transactional(function () use ($data, $operation, $uriVariables, $context, $reservation, $deleted, $deletedIri): mixed {
            $result = $this->decorated->process($data, $operation, $uriVariables, $context);
            $written = $deleted ? null : $result;
            if (!$this->keys->complete($reservation, self::status($operation), $deleted ? $deletedIri : $this->iri($written), $written instanceof VersionedInterface ? $written->getResourceVersion() : null)) {
                throw IdempotencyKeyException::leaseLost();
            }

            return $result;
        });
    }

    private function iri(mixed $resource): ?string
    {
        if (!\is_object($resource)) {
            return null;
        }
        try {
            return $this->iriConverter->getIriFromResource($resource);
        } catch (ExceptionInterface) {
            return null;
        }
    }

    private static function status(HttpOperation $operation): int
    {
        return $operation->getStatus() ?? match ($operation->getMethod()) {
            HttpOperation::METHOD_POST => Response::HTTP_CREATED,
            HttpOperation::METHOD_DELETE => Response::HTTP_NO_CONTENT,
            default => Response::HTTP_OK,
        };
    }
}
