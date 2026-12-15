<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Validator\Constraints;

use Silverback\ApiComponentsBundle\Entity\User\AbstractUser;
use Silverback\ApiComponentsBundle\Helper\TwoFactor\AccountChangeFactor;
use Symfony\Component\Security\Core\Validator\Constraints\UserPassword;
use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\ConstraintValidator;
use Symfony\Component\Validator\ConstraintViolation;
use Symfony\Component\Validator\Exception\UnexpectedTypeException;

final class AccountChangeStepUpValidator extends ConstraintValidator
{
    public function __construct(private readonly AccountChangeFactor $factor)
    {
    }

    public function validate(mixed $value, Constraint $constraint): void
    {
        if (!$constraint instanceof AccountChangeStepUp) {
            throw new UnexpectedTypeException($constraint, AccountChangeStepUp::class);
        }
        $user = $this->context->getObject();
        if (!$user instanceof AbstractUser) {
            return;
        }
        $requirement = $this->factor->requirement($user);
        if (null === $requirement) {
            return;
        }
        if ($requirement['needsPassword']) {
            $path = substr($this->context->getPropertyPath(), 0, -\strlen((string) $this->context->getPropertyName())) . 'oldPassword';
            $violations = $this->context->getValidator()->validate($user->getOldPassword(), new UserPassword(message: $constraint->passwordMessage));
            foreach ($violations as $violation) {
                $this->context->getViolations()->add(new ConstraintViolation($violation->getMessage(), $violation->getMessageTemplate(), $violation->getParameters(), $this->context->getRoot(), $path, $user->getOldPassword(), null, $violation->getCode(), $violation->getConstraint()));
            }
            if (0 !== \count($violations)) {
                return;
            }
        }
        $missing = $this->factor->missing($requirement['actingUser'], $value, $this->context->getRoot(), $this->context->getPropertyPath());
        if (null !== $missing) {
            $this->context->getViolations()->add($missing);
        }
    }
}
