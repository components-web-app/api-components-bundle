<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Command;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\NonUniqueResultException;
use Ramsey\Uuid\Uuid;
use Silverback\ApiComponentsBundle\Entity\User\AbstractUser;
use Silverback\ApiComponentsBundle\Helper\AuditLog\AuditLog;
use Silverback\ApiComponentsBundle\Helper\Privacy\ErasedUser;
use Silverback\ApiComponentsBundle\Helper\Privacy\UserDeleter;
use Silverback\ApiComponentsBundle\Helper\Privacy\UserErasure;
use Silverback\ApiComponentsBundle\Repository\User\UserRepositoryInterface;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

final class UserForgetCommand extends Command
{
    public const string NAME = 'silverback:api-components:user:forget';

    /**
     * @param class-string<AbstractUser> $userClass
     */
    public function __construct(
        private readonly UserRepositoryInterface $users,
        private readonly EntityManagerInterface $entityManager,
        private readonly string $userClass,
        private readonly UserDeleter $deleter,
        private readonly UserErasure $erasure,
        private readonly AuditLog $auditLog,
    ) {
        parent::__construct(self::NAME);
        $this->setDescription('Deletes a user if they still exist, pseudonymises their audit entries and removes their name from the audit log and the change history, keeping the edits.');
        $this->addArgument('user', InputArgument::REQUIRED, 'The id, username or email address of the user, who may already be deleted');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $identifier = trim((string) $input->getArgument('user'));
        $user = $this->find($identifier);
        if (null !== $user) {
            $erased = ErasedUser::of($user, $this->auditLog->iri($user));
            if (!$this->deleter->delete($user)) {
                $output->writeln('<error>This is the last super admin account.</error>');

                return self::FAILURE;
            }
        } elseif (Uuid::isValid($identifier)) {
            $erased = $this->erasure->deletedUser($identifier);
        } else {
            $erased = $this->erasure->deletedUserNamed($identifier);
        }
        $this->erasure->forget($erased);
        $this->auditLog->record(AuditLog::USER_FORGOTTEN);
        $output->writeln(null === $user ? 'The user no longer exists; their name was removed from the audit log and the change history.' : 'The user was deleted and forgotten.');

        return self::SUCCESS;
    }

    private function find(string $identifier): ?AbstractUser
    {
        if (Uuid::isValid($identifier)) {
            return $this->entityManager->find($this->userClass, $identifier);
        }
        try {
            $user = $this->users->loadUserByIdentifier($identifier);
        } catch (NonUniqueResultException) {
            return null;
        }
        $names = null === $user ? [] : array_map(mb_strtolower(...), ErasedUser::names([$user->getUsername(), $user->getEmailAddress()]));

        return \in_array(mb_strtolower($identifier), $names, true) ? $user : null;
    }
}
