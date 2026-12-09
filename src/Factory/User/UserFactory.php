<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Factory\User;

use Doctrine\ORM\EntityManagerInterface;
use Silverback\ApiComponentsBundle\Entity\User\AbstractUser;
use Silverback\ApiComponentsBundle\Helper\Timestamped\TimestampedDataPersister;
use Silverback\ApiComponentsBundle\Repository\User\UserRepositoryInterface;
use Silverback\ApiComponentsBundle\Security\AdminRoles;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\Validator\Exception\ValidationFailedException;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * @author Daniel West <daniel@silverback.is>
 */
class UserFactory
{
    private EntityManagerInterface $entityManager;
    private ValidatorInterface $validator;
    private UserRepositoryInterface $userRepository;
    private TimestampedDataPersister $timestampedDataPersister;
    private UserPasswordHasherInterface $passwordHasher;
    private string $userClass;

    public function __construct(EntityManagerInterface $entityManager, ValidatorInterface $validator, UserRepositoryInterface $userRepository, TimestampedDataPersister $timestampedDataPersister, UserPasswordHasherInterface $passwordHasher, string $userClass)
    {
        $this->entityManager = $entityManager;
        $this->validator = $validator;
        $this->userRepository = $userRepository;
        $this->timestampedDataPersister = $timestampedDataPersister;
        $this->passwordHasher = $passwordHasher;
        $this->userClass = $userClass;
    }

    public function create(string $username, string $password, ?string $email = null, bool $inactive = false, bool $superAdmin = false, bool $admin = false, bool $overwrite = false, bool $cmsAdmin = false, bool $userAdmin = false): void
    {
        if (!$email) {
            $email = $username;
        }

        /** @var AbstractUser|null $user */
        $user = $overwrite ? $this->userRepository->loadUserByIdentifier($username) : null;

        if (!$user) {
            $user = new $this->userClass();
        }

        $encodedPassword = $this->passwordHasher->hashPassword($user, $password);

        $roles = $superAdmin ? ['ROLE_SUPER_ADMIN'] : array_keys(array_filter([
            'ROLE_ADMIN' => $admin,
            AdminRoles::CMS_ADMIN => $cmsAdmin && !$admin,
            AdminRoles::USER_ADMIN => $userAdmin,
        ]));

        $user
            ->setUsername($username)
            ->setPassword($encodedPassword)
            ->setPlainPassword($password)
            ->setEmailAddress($email)
            ->setEnabled(!$inactive)
            ->setEmailAddressVerified(true)
            ->setRoles($roles ?: ['ROLE_USER']);

        $this->timestampedDataPersister->persistTimestampedFields($user, true);
        $violations = $this->validator->validate($user);
        $user->eraseCredentials();
        if (\count($violations) > 0) {
            throw new ValidationFailedException($user, $violations);
        }

        $this->entityManager->persist($user);
        $this->entityManager->flush();
    }
}
