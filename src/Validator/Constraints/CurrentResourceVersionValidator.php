<?php

/*
 * This file is part of the CWA API Bundle
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Cwa\ApiBundle\Validator\Constraints;

use Cwa\ApiBundle\Entity\Core\CollaborationState;
use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\ConstraintValidator;
use Symfony\Component\Validator\Exception\UnexpectedTypeException;

final class CurrentResourceVersionValidator extends ConstraintValidator
{
    public function validate(mixed $value, Constraint $constraint): void
    {
        if (!$constraint instanceof CurrentResourceVersion) {
            throw new UnexpectedTypeException($constraint, CurrentResourceVersion::class);
        }
        $state = $this->context->getObject();
        if (!\is_int($value) || !$state instanceof CollaborationState) {
            return;
        }
        $resource = $state->owner();
        if (null === $resource || $value === $resource->getResourceVersion()) {
            return;
        }

        $this->context->buildViolation($constraint->message)
            ->setParameter('{{ given }}', (string) $value)
            ->setParameter('{{ current }}', (string) $resource->getResourceVersion())
            ->addViolation();
    }
}
