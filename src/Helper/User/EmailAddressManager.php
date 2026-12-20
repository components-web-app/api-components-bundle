<?php

/*
 * This file is part of the CWA API Bundle
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Cwa\ApiBundle\Helper\User;

use Cwa\ApiBundle\Exception\InvalidArgumentException;
use Cwa\ApiBundle\Exception\UnexpectedValueException;
use Cwa\ApiBundle\Repository\User\FindUserByUsernameTrait;
use Cwa\ApiBundle\Repository\User\UserRepositoryInterface;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\PasswordHasher\Hasher\PasswordHasherFactoryInterface;

/**
 * @author Daniel West <daniel@silverback.is>
 *
 * @internal
 */
class EmailAddressManager
{
    use FindUserByUsernameTrait;

    private EntityManagerInterface $entityManager;
    private UserRepositoryInterface $userRepository;
    private PasswordHasherFactoryInterface $passwordHasherFactory;
    private UserDataProcessor $userDataProcessor;
    private UserWriteNotifier $userWriteNotifier;

    public function __construct(
        EntityManagerInterface $entityManager,
        UserRepositoryInterface $userRepository,
        PasswordHasherFactoryInterface $passwordHasherFactory,
        UserDataProcessor $userDataProcessor,
        UserWriteNotifier $userWriteNotifier,
    ) {
        $this->entityManager = $entityManager;
        $this->userRepository = $userRepository;
        $this->passwordHasherFactory = $passwordHasherFactory;
        $this->userDataProcessor = $userDataProcessor;
        $this->userWriteNotifier = $userWriteNotifier;
    }

    public function confirmNewEmailAddress(string $username, string $email, string $token): void
    {
        if ('' === $email) {
            throw new InvalidArgumentException('User not found');
        }
        $user = $this->userRepository->findOneByUsernameAndNewEmailAddress($username, $email);
        if (!$user) {
            throw new InvalidArgumentException('User not found');
        }
        $previousUser = clone $user;
        $confirmationToken = $user->getNewEmailConfirmationToken();
        if (null === $confirmationToken || !$this->passwordHasherFactory->getPasswordHasher($user)->verify($confirmationToken, $token)) {
            throw new InvalidArgumentException('Invalid token');
        }

        if ($this->userRepository->findExistingUserByNewEmail($user) || $this->userRepository->isUsernameOfAnotherUser($email, $user)) {
            $user
                ->setNewEmailAddress(null)
                ->setNewEmailConfirmationToken(null);

            $this->entityManager->flush();
            throw new UnexpectedValueException('Another user now exists with that email. Verification aborted.');
        }

        $user
            ->setEmailAddress($user->getNewEmailAddress())
            ->setNewEmailAddress(null)
            ->setEmailAddressVerified(true)
            ->setNewEmailConfirmationToken(null);

        $this->userDataProcessor->processChanges($user, $previousUser);
        $this->entityManager->flush();
        $this->userWriteNotifier->notify($user, $previousUser);
    }

    public function verifyEmailAddress(string $username, string $token): void
    {
        $user = $this->findUserByUsernameIn($this->userRepository, $username);
        if (!$user) {
            throw new InvalidArgumentException('User not found');
        }

        $verifyToken = $user->getEmailAddressVerifyToken();
        if (null === $verifyToken || !$this->passwordHasherFactory->getPasswordHasher($user)->verify($verifyToken, $token)) {
            throw new InvalidArgumentException('Invalid token');
        }

        $user->setEmailAddressVerified(true);
        $this->entityManager->flush();
    }
}
