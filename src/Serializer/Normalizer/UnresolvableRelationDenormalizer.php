<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Serializer\Normalizer;

use ApiPlatform\Validator\Exception\ValidationException;
use Silverback\ApiComponentsBundle\Exception\UnresolvableRelationException;
use Symfony\Component\Serializer\Exception\UnexpectedValueException;
use Symfony\Component\Serializer\Normalizer\DenormalizerAwareInterface;
use Symfony\Component\Serializer\Normalizer\DenormalizerAwareTrait;
use Symfony\Component\Serializer\Normalizer\DenormalizerInterface;
use Symfony\Component\Validator\ConstraintViolationList;

/**
 * @author Daniel West <daniel@silverback.is>
 */
final class UnresolvableRelationDenormalizer implements DenormalizerInterface, DenormalizerAwareInterface
{
    use DenormalizerAwareTrait;

    private const string RELATION_CALLED = 'UNRESOLVABLE_RELATION_DENORMALIZER_RELATION_CALLED';

    private const string ROOT_CALLED = 'UNRESOLVABLE_RELATION_DENORMALIZER_ROOT_CALLED';

    public function supportsDenormalization($data, $type, $format = null, array $context = []): bool
    {
        if (\is_string($data)) {
            return isset($context['api_denormalize'], $context['relation_native_type']) && !isset($context[self::RELATION_CALLED]);
        }

        return isset($context['resource_class']) && !isset($context['deserialization_path']) && !isset($context[self::ROOT_CALLED]);
    }

    public function denormalize($data, $type, $format = null, array $context = []): mixed
    {
        if (\is_string($data)) {
            $context[self::RELATION_CALLED] = true;
            try {
                return $this->denormalizer->denormalize($data, $type, $format, $context);
            } catch (UnexpectedValueException $exception) {
                throw new UnresolvableRelationException($data, $context['deserialization_path'] ?? null, $exception);
            }
        }

        $context[self::ROOT_CALLED] = true;
        try {
            $denormalized = $this->denormalizer->denormalize($data, $type, $format, $context);
        } catch (UnresolvableRelationException $exception) {
            throw self::validationException([$exception]);
        }

        $unresolvable = array_filter($context['not_normalizable_value_exceptions'] ?? [], static fn ($error): bool => $error instanceof UnresolvableRelationException);
        if ($unresolvable) {
            throw self::validationException($unresolvable);
        }

        return $denormalized;
    }

    public function getSupportedTypes(?string $format): array
    {
        return ['object' => false];
    }

    /**
     * @param iterable<UnresolvableRelationException> $exceptions
     */
    private static function validationException(iterable $exceptions): ValidationException
    {
        $violations = new ConstraintViolationList();
        foreach ($exceptions as $exception) {
            $violations->add($exception->toViolation());
        }

        return new ValidationException($violations);
    }
}
