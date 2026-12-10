<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Exception;

use Symfony\Component\Serializer\Exception\NotNormalizableValueException;
use Symfony\Component\Validator\ConstraintViolation;

/**
 * @author Daniel West <daniel@silverback.is>
 */
final class UnresolvableRelationException extends NotNormalizableValueException implements ExceptionInterface
{
    public const string CODE = '5c2e9a7d-3f1b-4e86-a0d4-8b7c6e1f2a93';

    public const string MESSAGE = 'The item "{{ iri }}" does not exist.';

    public function __construct(private readonly string $iri, ?string $path, ?\Throwable $previous = null)
    {
        parent::__construct(strtr(self::MESSAGE, ['{{ iri }}' => $iri]), 0, $previous, 'string', ['string'], $path, true);
    }

    public function toViolation(): ConstraintViolation
    {
        return new ConstraintViolation($this->getMessage(), self::MESSAGE, ['{{ iri }}' => $this->iri], null, $this->getPath() ?? '', $this->iri, null, self::CODE);
    }
}
