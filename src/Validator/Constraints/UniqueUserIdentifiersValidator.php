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
use Silverback\ApiComponentsBundle\Repository\User\UserRepositoryInterface;
use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\ConstraintValidator;
use Symfony\Component\Validator\Exception\UnexpectedTypeException;

/**
 * @author Daniel West <daniel@silverback.is>
 */
final class UniqueUserIdentifiersValidator extends ConstraintValidator
{
    public function __construct(
        private readonly ManagerRegistry $registry,
        private readonly UserRepositoryInterface $userRepository,
    ) {
    }

    public function validate(mixed $user, Constraint $constraint): void
    {
        if (!$constraint instanceof UniqueUserIdentifiers) {
            throw new UnexpectedTypeException($constraint, UniqueUserIdentifiers::class);
        }

        if (!$user instanceof AbstractUser) {
            throw new UnexpectedTypeException($user, AbstractUser::class);
        }

        $stored = $this->storedData($user);
        $this->validateField('username', $user->getUsername(), $stored, $constraint->usernameMessage, fn (string $value): bool => $this->userRepository->isEmailAddressOfAnotherUser($value, $user));

        $isUsername = fn (string $value): bool => $this->userRepository->isUsernameOfAnotherUser($value, $user);
        $this->validateField('emailAddress', $user->getEmailAddress(), $stored, $constraint->emailAddressMessage, $isUsername);
        $this->validateField('newEmailAddress', $user->getNewEmailAddress(), $stored, $constraint->newEmailAddressMessage, $isUsername);
    }

    /**
     * @param array<string, mixed>   $stored
     * @param \Closure(string): bool $isTaken
     */
    private function validateField(string $field, ?string $value, array $stored, string $message, \Closure $isTaken): void
    {
        if (null === $value || '' === $value || $value === ($stored[$field] ?? null) || $this->isAlreadyRefused($field) || !$isTaken($value)) {
            return;
        }

        $this->context->buildViolation($message)->atPath($field)->addViolation();
    }

    private function isAlreadyRefused(string $field): bool
    {
        $path = $this->context->getPropertyPath($field);
        foreach ($this->context->getViolations() as $violation) {
            if ($violation->getPropertyPath() === $path) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return array<string, mixed>
     */
    private function storedData(AbstractUser $user): array
    {
        $manager = $this->registry->getManagerForClass($user::class);

        return $manager instanceof EntityManagerInterface ? $manager->getUnitOfWork()->getOriginalEntityData($user) : [];
    }
}
