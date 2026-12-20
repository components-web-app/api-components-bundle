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

use Cwa\ApiBundle\Entity\Core\ComponentPosition as ComponentPositionEntity;
use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\Constraints\NotNull;
use Symfony\Component\Validator\ConstraintValidator;

final class AddedComponentPositionsValidator extends ConstraintValidator
{
    /**
     * @param iterable<ComponentPositionEntity>|null $value
     */
    public function validate(mixed $value, Constraint $constraint): void
    {
        foreach ($value ?? [] as $index => $position) {
            $group = $position->componentGroup;
            if (!$group && !$position->isBinned()) {
                $this->context->buildViolation((new NotNull())->message)
                    ->atPath(\sprintf('[%s].componentGroup', $index))
                    ->setCode(NotNull::IS_NULL_ERROR)
                    ->addViolation();
            }
            if (!$group || $group->componentPositions->contains($position)) {
                continue;
            }

            $this->context->getValidator()
                ->inContext($this->context)
                ->atPath(\sprintf('[%s]', $index))
                ->validate($position, [new ComponentPosition()]);
        }
    }
}
