<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\DataProcessor\StateProcessor;

use ApiPlatform\Metadata\HttpOperation;
use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use ApiPlatform\Validator\Exception\ValidationException;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use Silverback\ApiComponentsBundle\Entity\User\AbstractUser;
use Silverback\ApiComponentsBundle\Helper\User\ActiveSuperAdmins;
use Symfony\Component\Validator\ConstraintViolation;
use Symfony\Component\Validator\ConstraintViolationList;

/**
 * @implements ProcessorInterface<mixed, mixed>
 *
 * @author Daniel West <daniel@silverback.is>
 */
final readonly class LastSuperAdminStateProcessor implements ProcessorInterface
{
    public const string MESSAGE = 'This is the last super admin account.';

    /**
     * @param ProcessorInterface<mixed, mixed> $decorated
     */
    public function __construct(
        private ProcessorInterface $decorated,
        private ManagerRegistry $registry,
        private ActiveSuperAdmins $activeSuperAdmins,
    ) {
    }

    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): mixed
    {
        $write = fn (): mixed => $this->decorated->process($data, $operation, $uriVariables, $context);

        if (!$data instanceof AbstractUser || !$operation instanceof HttpOperation) {
            return $write();
        }

        $entityManager = $this->registry->getManagerForClass($data::class);
        $violations = $this->violations($data, $operation);
        if (
            0 === \count($violations)
            || !$entityManager instanceof EntityManagerInterface
            || !$this->activeSuperAdmins->includedWhenLoaded($data, $entityManager)
        ) {
            return $write();
        }

        return $entityManager->getConnection()->transactional(function () use ($data, $entityManager, $violations, $write): mixed {
            if ($this->activeSuperAdmins->lockAndCheckIsLast($data, $entityManager)) {
                throw new ValidationException($violations);
            }

            return $write();
        });
    }

    private function violations(AbstractUser $user, HttpOperation $operation): ConstraintViolationList
    {
        if (HttpOperation::METHOD_DELETE === $operation->getMethod()) {
            return new ConstraintViolationList([self::violation($user, '', $user)]);
        }

        $violations = new ConstraintViolationList();
        if (!$user->isEnabled()) {
            $violations->add(self::violation($user, 'enabled', false));
        }
        if (!$this->activeSuperAdmins->isSuperAdmin($user->getRoles())) {
            $violations->add(self::violation($user, 'roles', $user->getRoles()));
        }

        return $violations;
    }

    private static function violation(AbstractUser $user, string $path, mixed $value): ConstraintViolation
    {
        return new ConstraintViolation(self::MESSAGE, self::MESSAGE, [], $user, $path, $value);
    }
}
