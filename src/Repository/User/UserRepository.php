<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Repository\User;

use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\Query;
use Doctrine\ORM\QueryBuilder;
use Doctrine\Persistence\ManagerRegistry;
use Silverback\ApiComponentsBundle\Entity\User\AbstractUser;
use Silverback\ApiComponentsBundle\Exception\InvalidArgumentException;
use Symfony\Component\Security\Core\Exception\UnsupportedUserException;
use Symfony\Component\Security\Core\User\PasswordAuthenticatedUserInterface;
use Symfony\Component\Security\Core\User\PasswordUpgraderInterface;

/**
 * @author Daniel West <daniel@silverback.is>
 *
 * @method AbstractUser|null find($id, $lockMode = null, $lockVersion = null)
 * @method AbstractUser|null findOneBy(array $criteria, array $orderBy = null)
 * @method AbstractUser[]    findAll()
 * @method AbstractUser[]    findBy(array $criteria, array $orderBy = null, $limit = null, $offset = null)
 */
class UserRepository extends ServiceEntityRepository implements UserRepositoryInterface, PasswordUpgraderInterface
{
    private int $passwordRequestTimeout;
    private int $newEmailConfirmTimeout;

    public function __construct(ManagerRegistry $registry, string $entityClass, int $passwordRequestTimeout, int $newEmailConfirmTimeout)
    {
        if (!is_subclass_of($entityClass, AbstractUser::class)) {
            throw new InvalidArgumentException(\sprintf('The entity class `%s` used for the repository `%s` must be a subclass of `%s`', $entityClass, __CLASS__, AbstractUser::class));
        }
        parent::__construct($registry, $entityClass);
        $this->passwordRequestTimeout = $passwordRequestTimeout;
        $this->newEmailConfirmTimeout = $newEmailConfirmTimeout;
    }

    public function findOneByEmail(string $value): ?AbstractUser
    {
        return $this->createQueryBuilder('u')
            ->andWhere('LOWER(u.emailAddress) = LOWER(:val)')
            ->setParameter('val', trim($value))
            ->getQuery()
            ->getOneOrNullResult();
    }

    public function findOneWithPasswordResetToken(string $username): ?AbstractUser
    {
        $minimumRequestDateTime = new \DateTime();
        $minimumRequestDateTime->modify(\sprintf('-%d seconds', $this->passwordRequestTimeout));

        return $this->createQueryBuilder('u')
            ->andWhere('LOWER(u.username) = LOWER(:username)')
            ->andWhere('u.newPasswordConfirmationToken IS NOT NULL')
            ->andWhere('u.passwordRequestedAt > :minimumDateTime')
            ->setParameter('username', trim($username))
            ->setParameter('minimumDateTime', $minimumRequestDateTime)
            ->getQuery()
            ->getOneOrNullResult();
    }

    public function findOneByUsernameAndNewEmailAddress(string $username, string $email): ?AbstractUser
    {
        $minimumRequestDateTime = new \DateTime();
        $minimumRequestDateTime->modify(\sprintf('-%d seconds', $this->newEmailConfirmTimeout));

        return $this->createQueryBuilder('u')
            ->andWhere('LOWER(u.username) = LOWER(:username)')
            ->andWhere('LOWER(u.newEmailAddress) = LOWER(:email)')
            ->andWhere('u.newEmailConfirmationToken IS NOT NULL')
            ->andWhere('u.newEmailAddressChangeRequestedAt > :minimumDateTime')
            ->setParameter('username', trim($username))
            ->setParameter('email', trim($email))
            ->setParameter('minimumDateTime', $minimumRequestDateTime)
            ->getQuery()
            ->getOneOrNullResult();
    }

    public function loadUserByUsername(string $identifier): ?AbstractUser
    {
        return $this->loadUserByIdentifier($identifier);
    }

    public function loadUserByIdentifier(string $identifier): ?AbstractUser
    {
        $user = $this->createQueryBuilder('u')
            ->andWhere('LOWER(u.username) = LOWER(:username)')
            ->setParameter('username', trim($identifier))
            ->getQuery()
            ->getOneOrNullResult();

        return $user ?? $this->findOneByEmail($identifier);
    }

    public function upgradePassword(PasswordAuthenticatedUserInterface $user, string $newHashedPassword): void
    {
        $class = $this->getClassName();
        if (!$user instanceof AbstractUser || !$user instanceof $class) {
            throw new UnsupportedUserException(\sprintf('Instances of "%s" are not supported.', get_debug_type($user)));
        }

        $this->getEntityManager()->createQueryBuilder()
            ->update($class, 'u')
            ->set('u.password', ':newPassword')->setParameter('newPassword', $newHashedPassword)
            ->where('u.id = :id')->setParameter('id', $user->getId(), $this->getClassMetadata()->getTypeOfField('id'))
            ->andWhere('u.password = :password')->setParameter('password', $user->getPassword())
            ->getQuery()
            ->execute();
    }

    public function findExistingUserByNewEmail(AbstractUser $user): ?AbstractUser
    {
        $queryBuilder = $this->createQueryBuilder('u');
        $expr = $queryBuilder->expr();
        $newEmail = $user->getNewEmailAddress();
        $queryBuilder
            ->andWhere($expr->eq('LOWER(u.emailAddress)', 'LOWER(:email_address)'))
            ->andWhere($expr->neq('u', ':user'))
            ->setParameter('email_address', $newEmail ?: null)
            ->setParameter('user', $user, $this->getClassMetadata()->getTypeOfField('id'));

        return $queryBuilder->getQuery()->getOneOrNullResult();
    }

    public function findEnabledAccountStates(): iterable
    {
        return $this->createAccountStateQueryBuilder()
            ->where('u.enabled = :enabled')
            ->setParameter('enabled', true)
            ->getQuery()
            ->toIterable([], Query::HYDRATE_ARRAY);
    }

    public function lockAccountStates(array $ids): array
    {
        return $this->createAccountStateQueryBuilder()
            ->where('u.id IN (:ids)')
            ->setParameter('ids', $ids, ArrayParameterType::STRING)
            ->orderBy('u.id')
            ->getQuery()
            ->setHint(Query::HINT_FORCE_PARTIAL_LOAD, true)
            ->setLockMode(LockMode::PESSIMISTIC_WRITE)
            ->getArrayResult();
    }

    private function createAccountStateQueryBuilder(): QueryBuilder
    {
        return $this->getEntityManager()->createQueryBuilder()
            ->select('u.id', 'u.roles', 'u.enabled', 'u.emailAddressVerified', 'u.emailAddress')
            ->from($this->getClassMetadata()->rootEntityName, 'u');
    }

    public function isUsernameOfAnotherUser(string $value, AbstractUser $user): bool
    {
        return $this->isValueOfAnotherUser('username', $value, $user);
    }

    public function isEmailAddressOfAnotherUser(string $value, AbstractUser $user): bool
    {
        return $this->isValueOfAnotherUser('emailAddress', $value, $user);
    }

    private function isValueOfAnotherUser(string $field, string $value, AbstractUser $user): bool
    {
        $queryBuilder = $this->createQueryBuilder('u')
            ->select('COUNT(u.id)')
            ->andWhere(\sprintf('LOWER(u.%s) = LOWER(:value)', $field))
            ->setParameter('value', trim($value));
        if (null !== $user->getId()) {
            $queryBuilder
                ->andWhere('u.id <> :id')
                ->setParameter('id', $user->getId(), $this->getClassMetadata()->getTypeOfField('id'));
        }

        return $queryBuilder->getQuery()->getSingleScalarResult() > 0;
    }
}
