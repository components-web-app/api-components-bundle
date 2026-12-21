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
use Cwa\ApiBundle\Entity\Core\ComponentGroup;
use Cwa\ApiBundle\Entity\Core\ComponentPosition;
use Cwa\ApiBundle\Utility\TextExcerpt;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping\ClassMetadata;
use Doctrine\Persistence\ManagerRegistry;
use Ramsey\Uuid\UuidInterface;
use Symfony\Component\Uid\AbstractUid;

final readonly class Snapshots
{
    public const string OMITTED = '@omitted';
    public const int MAX_FIELD_BYTES = 262144;

    private const array LABEL_FIELDS = ['title', 'label', 'name', 'heading', 'reference', 'path'];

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
        $metadata = $this->metadata($entity);
        if (null === $metadata) {
            return [];
        }
        $recorded = $this->recordedFields->of($metadata->getName());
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
        foreach ($recorded['files'] as $file => $storage) {
            if (null === $only || \in_array($file, $only, true)) {
                $snapshot[$file] = self::value(\array_key_exists($file, $values ?? []) ? $values[$file] : $metadata->getFieldValue($entity, $storage));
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

        return [...$recorded['fields'], ...$recorded['relations'], ...array_keys($recorded['files'])];
    }

    /**
     * @param class-string $class
     *
     * @return array<string, string> each upload field's storage field, by upload field
     */
    public function files(string $class): array
    {
        return $this->recordedFields->of($class)['files'];
    }

    public function id(object $entity): ?string
    {
        $metadata = $this->metadata($entity);
        $identifier = null === $metadata ? [] : $metadata->getIdentifierValues($entity);
        $id = 1 === \count($identifier) ? reset($identifier) : null;

        return \is_scalar($id) || $id instanceof \Stringable ? strtolower((string) $id) : null;
    }

    /**
     * @return class-string
     */
    public function className(object $entity): string
    {
        return $this->metadata($entity)?->getName() ?? $entity::class;
    }

    /**
     * @param array<string, mixed> $values
     */
    public function label(object $entity, array $values = []): ?string
    {
        $metadata = $entity instanceof ComponentGroup || $entity instanceof ComponentPosition ? null : $this->metadata($entity);
        if (null === $metadata) {
            return null;
        }
        $this->registry->getManagerForClass($entity::class)?->initializeObject($entity);

        $fields = [];
        foreach ($this->labelFields($metadata->getName()) as $field) {
            $fields[$field] = \array_key_exists($field, $values) ? $values[$field] : $metadata->getFieldValue($entity, $field);
        }

        return self::firstLabel($fields);
    }

    /**
     * @param class-string $class
     *
     * @return list<string> the naming fields, then the long text fields
     */
    public function labelFields(string $class): array
    {
        $recorded = $this->recordedFields->of($class);
        $metadata = $this->registry->getManagerForClass($class)?->getClassMetadata($class);
        $texts = array_filter($recorded['fields'], static fn (string $field): bool => Types::TEXT === $metadata?->getTypeOfField($field));

        return array_values(array_filter(
            array_unique([...self::LABEL_FIELDS, ...$texts]),
            static fn (string $field): bool => \in_array($field, $recorded['fields'], true) && !\array_key_exists($field, $recorded['secured']),
        ));
    }

    /**
     * @param array<string, mixed> $values by field, in the order of labelFields()
     */
    public static function firstLabel(array $values): ?string
    {
        foreach ($values as $field => $value) {
            if (!\is_string($value) || '' === trim($value)) {
                continue;
            }
            $label = \in_array($field, self::LABEL_FIELDS, true) ? mb_substr(trim($value), 0, 255) : TextExcerpt::of($value);
            if (null !== $label) {
                return $label;
            }
        }

        return null;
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

    /**
     * @return ClassMetadata<object>|null
     */
    private function metadata(object $entity): ?ClassMetadata
    {
        $entityManager = $this->registry->getManagerForClass($entity::class);
        $metadata = null === $entityManager || $entityManager->getMetadataFactory()->isTransient($entity::class) ? null : $entityManager->getClassMetadata($entity::class);

        return $metadata instanceof ClassMetadata ? $metadata : null;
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
