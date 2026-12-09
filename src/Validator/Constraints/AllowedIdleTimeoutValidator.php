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
use Silverback\ApiComponentsBundle\Security\Session\IdleTimeout;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\ConstraintValidator;
use Symfony\Component\Validator\Exception\UnexpectedTypeException;

final class AllowedIdleTimeoutValidator extends ConstraintValidator
{
    public function __construct(
        private readonly ManagerRegistry $registry,
        private readonly TokenStorageInterface $tokenStorage,
        private readonly IdleTimeout $idleTimeout,
    ) {
    }

    public function validate(mixed $user, Constraint $constraint): void
    {
        if (!$constraint instanceof AllowedIdleTimeout) {
            throw new UnexpectedTypeException($constraint, AllowedIdleTimeout::class);
        }
        if (!$user instanceof AbstractUser) {
            throw new UnexpectedTypeException($user, AbstractUser::class);
        }
        $minutes = $user->getIdleTimeoutMinutes();
        $actor = $this->tokenStorage->getToken()?->getUser();
        if (null === $minutes || !$actor instanceof AbstractUser || null === $user->getId() || !$user->getId()->equals($actor->getId()) || $minutes === $this->storedMinutes($user)) {
            return;
        }
        $limit = $this->idleTimeout->defaultFor($user);
        if (null === $limit || $minutes <= $limit) {
            return;
        }

        $this->context->buildViolation($constraint->message)
            ->setParameter('{{ limit }}', (string) $limit)
            ->atPath('idleTimeoutMinutes')
            ->addViolation();
    }

    private function storedMinutes(AbstractUser $user): ?int
    {
        $manager = $this->registry->getManagerForClass($user::class);
        if (!$manager instanceof EntityManagerInterface) {
            return null;
        }
        $original = $manager->getUnitOfWork()->getOriginalEntityData($user);

        return \is_int($original['idleTimeoutMinutes'] ?? null) ? $original['idleTimeoutMinutes'] : null;
    }
}
