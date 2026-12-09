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

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use Silverback\ApiComponentsBundle\Entity\User\AbstractUser;
use Silverback\ApiComponentsBundle\TwoFactor\StepUp;
use Silverback\ApiComponentsBundle\TwoFactor\TwoFactorResponses;
use Symfony\Component\Security\Core\Validator\Constraints\UserPassword;
use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\ConstraintValidator;
use Symfony\Component\Validator\ConstraintViolation;
use Symfony\Component\Validator\Exception\UnexpectedTypeException;

final class AccountChangeStepUpValidator extends ConstraintValidator
{
    public function __construct(private readonly ManagerRegistry $registry, private readonly StepUp $stepUp)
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
        $actingUser = $this->stepUp->actingUser();
        if (null === $actingUser) {
            return;
        }
        $original = $this->originalData($user);
        $newEmailAddress = $user->getNewEmailAddress();
        $isNewEmailAddress = null !== $newEmailAddress && '' !== $newEmailAddress && $newEmailAddress !== ($original['newEmailAddress'] ?? null);
        $isOwnAccountChange = (string) $actingUser->getId() === (string) $user->getId()
            && $actingUser->isTwoFactorEnabled()
            && ((null !== $user->getPlainPassword() && '' !== $user->getPlainPassword()) || (\array_key_exists('emailAddress', $original) && $original['emailAddress'] !== $user->getEmailAddress()));
        if (!$isNewEmailAddress && !$isOwnAccountChange) {
            return;
        }
        if (!$isNewEmailAddress) {
            $path = substr($this->context->getPropertyPath(), 0, -\strlen((string) $this->context->getPropertyName())) . 'oldPassword';
            foreach ($this->context->getValidator()->validate($user->getOldPassword(), new UserPassword(message: $constraint->passwordMessage)) as $violation) {
                $this->context->getViolations()->add(new ConstraintViolation($violation->getMessage(), $violation->getMessageTemplate(), $violation->getParameters(), $this->context->getRoot(), $path, $user->getOldPassword(), null, $violation->getCode(), $violation->getConstraint()));
            }
        }
        if (0 !== $this->context->getViolations()->count()) {
            return;
        }
        $refusal = $this->stepUp->refusal($actingUser, $value);
        if (null === $refusal) {
            return;
        }
        $message = TwoFactorResponses::codeMessage($refusal['methods'], $refusal['wasSent']);
        $withMethods = clone $constraint;
        $withMethods->payload = [TwoFactorResponses::METHODS_PAYLOAD => $refusal['methods']];
        $this->context->getViolations()->add(new ConstraintViolation($message, $message, ['hint' => implode(',', $refusal['methods'])], $this->context->getRoot(), $this->context->getPropertyPath(), $value, null, TwoFactorResponses::CODE_REQUIRED, $withMethods));
    }

    /**
     * @return array<string, mixed>
     */
    private function originalData(AbstractUser $user): array
    {
        $manager = $this->registry->getManagerForClass($user::class);

        return $manager instanceof EntityManagerInterface ? $manager->getUnitOfWork()->getOriginalEntityData($user) : [];
    }
}
