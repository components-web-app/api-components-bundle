<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\ChangeHistory;

use ApiPlatform\Metadata\Exception\ExceptionInterface;
use ApiPlatform\Metadata\IriConverterInterface;
use Doctrine\ORM\Mapping\ClassMetadata;
use Doctrine\Persistence\ManagerRegistry;
use Ramsey\Uuid\UuidInterface;
use Symfony\Component\Uid\AbstractUid;

final readonly class Snapshots
{
    public const string OMITTED = '@omitted';
    public const int MAX_FIELD_BYTES = 262144;

    public function __construct(
        private ManagerRegistry $registry,
        private IriConverterInterface $iriConverter,
        private RecordedFields $recordedFields,
    ) {
    }

    /**
     * @param array<string, mixed>|null $values values to use instead of the object's own
     * @param list<string>|null         $only
     *
     * @return array<string, mixed>
     */
    public function of(object $entity, ?array $values = null, ?array $only = null): array
    {
        $class = $entity::class;
        $entityManager = $this->registry->getManagerForClass($class);
        $metadata = null === $entityManager || $entityManager->getMetadataFactory()->isTransient($class) ? null : $entityManager->getClassMetadata($class);
        if (!$metadata instanceof ClassMetadata) {
            return [];
        }
        $class = $metadata->getName();
        $recorded = $this->recordedFields->of($class);
        $snapshot = [];
        foreach ($recorded['fields'] as $field) {
            if (null === $only || \in_array($field, $only, true)) {
                $snapshot[$field] = self::value(\array_key_exists($field, $values ?? []) ? $values[$field] : $metadata->getFieldValue($entity, $field));
            }
        }
        foreach ($recorded['relations'] as $relation) {
            if (null === $only || \in_array($relation, $only, true)) {
                $related = \array_key_exists($relation, $values ?? []) ? $values[$relation] : $metadata->getFieldValue($entity, $relation);
                $snapshot[$relation] = \is_object($related) ? $this->iri($related) : null;
            }
        }

        return $snapshot;
    }

    /**
     * @param class-string $class
     *
     * @return list<string>
     */
    public function properties(string $class): array
    {
        $recorded = $this->recordedFields->of($class);

        return [...$recorded['fields'], ...$recorded['relations']];
    }

    public function iri(object $resource): ?string
    {
        try {
            $iri = $this->iriConverter->getIriFromResource($resource);
        } catch (ExceptionInterface) {
            return null;
        }

        return null === $iri || str_starts_with($iri, '/.well-known/genid/') ? null : $iri;
    }

    public static function isOmitted(mixed $value): bool
    {
        return \is_array($value) && \array_key_exists(self::OMITTED, $value) && 1 === \count($value);
    }

    /**
     * @param array<array-key, mixed>|null $values
     */
    public static function hasOmitted(?array $values): bool
    {
        foreach ($values ?? [] as $value) {
            if (self::isOmitted($value)) {
                return true;
            }
        }

        return false;
    }

    public static function same(mixed $a, mixed $b): bool
    {
        return self::canonical($a) === self::canonical($b);
    }

    public static function value(mixed $value): mixed
    {
        if ($value instanceof \DateTimeInterface) {
            return \DateTimeImmutable::createFromInterface($value)->setTimezone(new \DateTimeZone('UTC'))->format(\DATE_ATOM);
        }
        if ($value instanceof \BackedEnum) {
            return $value->value;
        }
        if ($value instanceof UuidInterface || $value instanceof AbstractUid) {
            return (string) $value;
        }
        if (\is_object($value)) {
            return null;
        }
        $json = \is_string($value) ? $value : json_encode($value, \JSON_PRESERVE_ZERO_FRACTION);
        if (\is_string($json) && \strlen($json) > self::MAX_FIELD_BYTES) {
            return [self::OMITTED => ['bytes' => \strlen($json), 'sha256' => hash('sha256', $json)]];
        }

        return $value;
    }

    private static function canonical(mixed $value): mixed
    {
        if (!\is_array($value)) {
            return $value;
        }
        if (!array_is_list($value)) {
            ksort($value);
        }

        return array_map(self::canonical(...), $value);
    }
}
