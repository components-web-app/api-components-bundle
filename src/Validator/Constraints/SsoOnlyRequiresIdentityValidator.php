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
use Silverback\ApiComponentsBundle\Entity\Sso\SsoIdentity;
use Silverback\ApiComponentsBundle\Entity\User\AbstractUser;
use Silverback\ApiComponentsBundle\Helper\Sso\SsoAccounts;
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
        if (!$user->isSsoOnly()) {
            return;
        }
        $identities = null !== $user->getId() && null !== $this->accounts ? $this->accounts->identities($user) : [];
        if (true !== $this->stored($user, 'ssoOnly') && [] === $identities) {
            $this->context->buildViolation($constraint->message)
                ->atPath('ssoOnly')
                ->setCode(SsoOnlyRequiresIdentity::CODE)
                ->addViolation();

            return;
        }
        if (null === $this->accounts || [] === $identities || [] !== array_filter($identities, static fn (SsoIdentity $identity): bool => !$identity->autoLinked)) {
            return;
        }
        if (!$this->accounts->reachesAdmin($user->getRoles())) {
            return;
        }
        $storedRoles = $this->stored($user, 'roles');
        $path = match (true) {
            !$this->accounts->reachesAdmin(\is_array($storedRoles) ? $storedRoles : []) => 'roles',
            true !== $this->stored($user, 'ssoOnly') => 'ssoOnly',
            default => null,
        };
        if (null !== $path) {
            $this->context->buildViolation(SsoOnlyRequiresIdentity::ADMIN_MESSAGE)
                ->atPath($path)
                ->setCode(SsoOnlyRequiresIdentity::ADMIN_CODE)
                ->addViolation();
        }
    }

    private function stored(AbstractUser $user, string $field): mixed
    {
        $manager = $this->registry?->getManagerForClass($user::class);
        if (!$manager instanceof EntityManagerInterface) {
            return null;
        }

        return $manager->getUnitOfWork()->getOriginalEntityData($user)[$field] ?? null;
    }
}
