<?php

/*
 * This file is part of the CWA API Bundle
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Cwa\ApiBundle\Tests\Helper\User;

use Cwa\ApiBundle\Exception\InvalidArgumentException;
use Cwa\ApiBundle\Helper\User\EmailAddressManager;
use Cwa\ApiBundle\Helper\User\UserDataProcessor;
use Cwa\ApiBundle\Helper\User\UserMailer;
use Cwa\ApiBundle\Helper\User\UserWriteNotifier;
use Cwa\ApiBundle\Tests\Command\InMemoryUserRepository;
use Cwa\ApiBundle\Tests\Functional\TestBundle\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;
use Symfony\Component\PasswordHasher\Hasher\PasswordHasherFactory;
use Symfony\Component\Security\Core\User\PasswordAuthenticatedUserInterface;

#[AllowMockObjectsWithoutExpectations]
class EmailAddressManagerTest extends TestCase
{
    public function test_the_user_with_the_username_is_verified(): void
    {
        $user = $this->createUnverifiedUser('bob', 'bob@example.com');
        $other = $this->createUnverifiedUser('alice', 'alice@example.com');
        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->expects(self::once())->method('flush');

        $this->createManager([$other, $user], $entityManager)->verifyEmailAddress('Bob', 'token');

        self::assertTrue($user->isEmailAddressVerified());
        self::assertFalse($other->isEmailAddressVerified());
    }

    public function test_a_user_whose_email_address_is_the_username_is_not_verified(): void
    {
        $other = $this->createUnverifiedUser('alice', 'bob');

        $this->expectUserNotFound();
        try {
            $this->createManager([$other])->verifyEmailAddress('bob', 'token');
        } finally {
            self::assertFalse($other->isEmailAddressVerified());
        }
    }

    public function test_the_user_with_the_username_is_verified_when_it_is_also_another_users_email_address(): void
    {
        $user = $this->createUnverifiedUser('bob', 'bob@example.com');
        $other = $this->createUnverifiedUser('alice', 'bob');

        $this->createManager([$other, $user])->verifyEmailAddress('bob', 'token');

        self::assertTrue($user->isEmailAddressVerified());
        self::assertFalse($other->isEmailAddressVerified());
    }

    public function test_a_username_matching_more_than_one_user_is_not_found(): void
    {
        $user = $this->createUnverifiedUser('bob', 'bob@example.com');
        $other = $this->createUnverifiedUser('Bob', 'other@example.com');

        $this->expectUserNotFound();
        try {
            $this->createManager([$user, $other])->verifyEmailAddress('bob', 'token');
        } finally {
            self::assertFalse($user->isEmailAddressVerified());
        }
    }

    public function test_a_pending_email_address_with_no_token_is_not_confirmed(): void
    {
        $user = new User('bob', 'bob@example.com');
        $user->setNewEmailAddress('new@example.com');
        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->expects(self::never())->method('flush');

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Invalid token');
        try {
            $this->createManager([$user], $entityManager)->confirmNewEmailAddress('bob', 'new@example.com', 'token');
        } finally {
            self::assertSame('bob@example.com', $user->getEmailAddress());
            self::assertSame('new@example.com', $user->getNewEmailAddress());
        }
    }

    private function expectUserNotFound(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('User not found');
    }

    private function createUnverifiedUser(string $username, string $emailAddress): User
    {
        $user = new User($username, $emailAddress);
        $user->setEmailAddressVerifyToken('token');

        return $user;
    }

    /**
     * @param User[] $users
     */
    private function createManager(array $users, ?EntityManagerInterface $entityManager = null): EmailAddressManager
    {
        return new EmailAddressManager(
            $entityManager ?? $this->createStub(EntityManagerInterface::class),
            new InMemoryUserRepository($users),
            new PasswordHasherFactory([PasswordAuthenticatedUserInterface::class => ['algorithm' => 'plaintext']]),
            $this->createStub(UserDataProcessor::class),
            new UserWriteNotifier($this->createStub(UserMailer::class)),
        );
    }
}
