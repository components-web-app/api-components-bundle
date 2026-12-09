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
use Silverback\ApiComponentsBundle\Sso\SsoAccounts;
use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\ConstraintValidator;
use Symfony\Component\Validator\Exception\UnexpectedTypeException;

final class SsoOnlyRequiresIdentityValidator extends ConstraintValidator
{
    public function __construct(
        private readonly ?ManagerRegistry $registry = null,
        private readonly ?SsoAccounts $accounts = null,
    ) {
    }

    public function validate(mixed $user, Constraint $constraint): void
    {
        if (!$constraint instanceof SsoOnlyRequiresIdentity) {
            throw new UnexpectedTypeException($constraint, SsoOnlyRequiresIdentity::class);
        }
        if (!$user instanceof AbstractUser) {
            throw new UnexpectedTypeException($user, AbstractUser::class);
        }
        if (!$user->isSsoOnly() || true === $this->storedSsoOnly($user)) {
            return;
        }
        if (null !== $user->getId() && null !== $this->accounts && [] !== $this->accounts->identities($user)) {
            return;
        }

        $this->context->buildViolation($constraint->message)
            ->atPath('ssoOnly')
            ->setCode(SsoOnlyRequiresIdentity::CODE)
            ->addViolation();
    }

    private function storedSsoOnly(AbstractUser $user): mixed
    {
        $manager = $this->registry?->getManagerForClass($user::class);
        if (!$manager instanceof EntityManagerInterface) {
            return null;
        }

        return $manager->getUnitOfWork()->getOriginalEntityData($user)['ssoOnly'] ?? null;
    }
}
