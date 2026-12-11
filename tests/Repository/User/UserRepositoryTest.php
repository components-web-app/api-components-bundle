<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Tests\Repository\User;

use Doctrine\ORM\NonUniqueResultException;
use PHPUnit\Framework\Attributes\DataProvider;
use Silverback\ApiComponentsBundle\Repository\User\UserRepository;
use Silverback\ApiComponentsBundle\Tests\Functional\TestBundle\Entity\User;
use Silverback\ApiComponentsBundle\Tests\Helper\OrphanedResource\OrphanedResourceDatabaseTestCase;
use Symfony\Component\Security\Core\Exception\UnsupportedUserException;
use Symfony\Component\Security\Core\User\InMemoryUser;

final class UserRepositoryTest extends OrphanedResourceDatabaseTestCase
{
    /**
     * @return iterable<string, array{\Closure(UserRepository): ?User}>
     */
    public static function lookupsWithSurroundingSpace(): iterable
    {
        yield 'a username identifier' => [static fn (UserRepository $repository) => $repository->loadUserByIdentifier(" My_Username \t")];
        yield 'an email address identifier' => [static fn (UserRepository $repository) => $repository->loadUserByIdentifier(' User@Example.com ')];
        yield 'a username through the deprecated loader' => [static fn (UserRepository $repository) => $repository->loadUserByUsername('MY_username ')];
        yield 'an email address' => [static fn (UserRepository $repository) => $repository->findOneByEmail(' User@Example.COM ')];
        yield 'a username with a password reset token' => [static fn (UserRepository $repository) => $repository->findOneWithPasswordResetToken(' My_Username ')];
        yield 'a username and new email address' => [static fn (UserRepository $repository) => $repository->findOneByUsernameAndNewEmailAddress(' My_Username ', ' New@Example.com ')];
    }

    #[DataProvider('lookupsWithSurroundingSpace')]
    public function test_a_lookup_ignores_surrounding_whitespace_and_case(\Closure $lookup): void
    {
        $user = $this->persistUser();

        self::assertSame($user, $lookup($this->repository()));
    }

    public function test_an_identifier_that_matches_no_one_finds_no_user(): void
    {
        $this->persistUser();

        self::assertNull($this->repository()->loadUserByIdentifier('my user'));
    }

    public function test_a_username_match_wins_over_an_email_address_match(): void
    {
        $this->persistUser('other_username', 'taken@example.com');
        $user = $this->persistUser('Taken@example.com', 'user@example.com');

        self::assertSame($user, $this->repository()->loadUserByIdentifier(' taken@EXAMPLE.com '));
    }

    public function test_a_username_matching_several_users_is_still_not_unique(): void
    {
        $this->persistUser();
        $this->persistUser('My_Username', 'other@example.com');

        $this->expectException(NonUniqueResultException::class);
        $this->repository()->loadUserByIdentifier('my_username');
    }

    public function test_a_value_belongs_to_another_user_whatever_its_case_and_surrounding_space(): void
    {
        $user = $this->persistUser('same@example.com', 'same@example.com');
        $other = $this->persistUser('other_username', 'other@example.com');
        $repository = $this->repository();

        self::assertTrue($repository->isUsernameOfAnotherUser(' Same@example.com ', $other));
        self::assertFalse($repository->isUsernameOfAnotherUser('same@example.com', $user));
        self::assertFalse($repository->isUsernameOfAnotherUser('other@example.com', $user));
        self::assertTrue($repository->isEmailAddressOfAnotherUser(' Other@example.com ', $user));
        self::assertFalse($repository->isEmailAddressOfAnotherUser('other@example.com', $other));
        self::assertFalse($repository->isEmailAddressOfAnotherUser('other_username', $user));
        self::assertTrue($repository->isUsernameOfAnotherUser('same@example.com', new User()));
    }

    public function test_an_upgraded_hash_is_stored_for_that_user_only_and_is_not_a_change_of_the_managed_user(): void
    {
        $user = $this->persistUser();
        $other = $this->persistUser('other', 'other@example.com');

        $this->repository()->upgradePassword($user, 'rehashed');

        $this->entityManager->getUnitOfWork()->computeChangeSets();
        self::assertSame([], $this->entityManager->getUnitOfWork()->getScheduledEntityUpdates());
        self::assertSame(['rehashed', 'stored'], [$this->storedPassword($user), $this->storedPassword($other)]);
    }

    public function test_an_upgraded_hash_never_replaces_a_password_changed_since_the_user_was_loaded(): void
    {
        $user = $this->persistUser();
        $this->entityManager->createQuery(\sprintf("UPDATE %s u SET u.password = 'changed'", User::class))->execute();

        $this->repository()->upgradePassword($user, 'rehashed');

        self::assertSame('changed', $this->storedPassword($user));
    }

    public function test_a_user_of_another_class_is_not_supported(): void
    {
        $this->expectExceptionObject(new UnsupportedUserException(\sprintf('Instances of "%s" are not supported.', InMemoryUser::class)));

        $this->repository()->upgradePassword(new InMemoryUser('my_username', 'stored'), 'rehashed');
    }

    private function storedPassword(User $user): string
    {
        return $this->entityManager->createQuery(\sprintf('SELECT u.password FROM %s u WHERE u.username = :username', User::class))
            ->setParameter('username', $user->getUsername())
            ->getSingleScalarResult();
    }

    private function persistUser(string $username = 'my_username', string $emailAddress = 'user@example.com'): User
    {
        $user = new User($username, $emailAddress, password: 'stored');
        $user
            ->setNewPasswordConfirmationToken('token')
            ->setPasswordRequestedAt(new \DateTime())
            ->setNewEmailAddress('new@example.com')
            ->setNewEmailConfirmationToken('token')
            ->setNewEmailAddressChangeRequestedAt(new \DateTime());
        $this->timestampedDataPersister->persistTimestampedFields($user, true);
        $this->entityManager->persist($user);
        $this->entityManager->flush();

        return $user;
    }

    private function repository(): UserRepository
    {
        return new UserRepository($this->registry, User::class, 3600, 3600);
    }
}
