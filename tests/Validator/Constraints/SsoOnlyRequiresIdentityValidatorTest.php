<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Tests\Validator\Constraints;

use Doctrine\ORM\EntityManager;
use Doctrine\ORM\Tools\SchemaTool;
use Silverback\ApiComponentsBundle\Repository\User\UserRepository;
use Silverback\ApiComponentsBundle\Security\AdminRoles;
use Silverback\ApiComponentsBundle\Sso\Entity\SsoIdentity;
use Silverback\ApiComponentsBundle\Sso\SsoAccounts;
use Silverback\ApiComponentsBundle\Tests\Functional\TestBundle\Entity\User;
use Silverback\ApiComponentsBundle\Tests\Security\AttemptCounterDatabase;
use Silverback\ApiComponentsBundle\Tests\Sso\SsoDatabaseTrait;
use Silverback\ApiComponentsBundle\Validator\Constraints\NewEmailAddress;
use Silverback\ApiComponentsBundle\Validator\Constraints\SsoOnlyRequiresIdentity;
use Silverback\ApiComponentsBundle\Validator\Constraints\SsoOnlyRequiresIdentityValidator;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Security\Core\Role\RoleHierarchy;
use Symfony\Component\Validator\ConstraintValidatorInterface;
use Symfony\Component\Validator\Exception\UnexpectedTypeException;
use Symfony\Component\Validator\Test\ConstraintValidatorTestCase;

final class SsoOnlyRequiresIdentityValidatorTest extends ConstraintValidatorTestCase
{
    use SsoDatabaseTrait;

    private EntityManager $entityManager;

    protected function createValidator(): ConstraintValidatorInterface
    {
        $this->entityManager = self::entityManager(['driver' => 'pdo_sqlite', 'memory' => true]);
        (new SchemaTool($this->entityManager))->createSchema(array_map($this->entityManager->getClassMetadata(...), [User::class, SsoIdentity::class]));
        $registry = AttemptCounterDatabase::registry($this->entityManager);

        return new SsoOnlyRequiresIdentityValidator($registry, new SsoAccounts($registry, new UserRepository($registry, User::class, 3600, 3600), new RoleHierarchy(AdminRoles::HIERARCHY), new MockClock()));
    }

    public function test_a_user_with_a_linked_account_may_become_sso_only(): void
    {
        $user = $this->user();
        $this->entityManager->persist(new SsoIdentity($user, 'google', 'subject', null, new \DateTimeImmutable()));
        $this->entityManager->flush();

        $this->validator->validate($user->setSsoOnly(true), new SsoOnlyRequiresIdentity());

        $this->assertNoViolation();
    }

    public function test_a_user_with_no_linked_account_may_not_become_sso_only(): void
    {
        $this->validator->validate($this->user()->setSsoOnly(true), new SsoOnlyRequiresIdentity());

        $this->buildViolation('Link a sign-in provider to this account before making it sign in only with one.')
            ->atPath('property.path.ssoOnly')
            ->setCode(SsoOnlyRequiresIdentity::CODE)
            ->assertRaised();
    }

    public function test_a_new_user_may_not_be_created_sso_only(): void
    {
        $this->validator->validate((new User('new'))->setSsoOnly(true), new SsoOnlyRequiresIdentity());

        $this->buildViolation('Link a sign-in provider to this account before making it sign in only with one.')
            ->atPath('property.path.ssoOnly')
            ->setCode(SsoOnlyRequiresIdentity::CODE)
            ->assertRaised();
    }

    public function test_a_user_already_sso_only_is_not_checked_again(): void
    {
        $user = $this->user(true);

        $this->validator->validate($user, new SsoOnlyRequiresIdentity());

        $this->assertNoViolation();
    }

    public function test_a_user_who_is_not_sso_only_is_not_checked(): void
    {
        $this->validator->validate($this->user(), new SsoOnlyRequiresIdentity());

        $this->assertNoViolation();
    }

    public function test_without_sso_every_new_sso_only_user_is_refused(): void
    {
        $user = $this->user();
        $this->entityManager->persist(new SsoIdentity($user, 'google', 'subject', null, new \DateTimeImmutable()));
        $this->entityManager->flush();
        $validator = new SsoOnlyRequiresIdentityValidator();
        $validator->initialize($this->context);

        $validator->validate($user->setSsoOnly(true), new SsoOnlyRequiresIdentity());

        self::assertCount(1, $this->context->getViolations());
    }

    public function test_only_a_user_is_validated(): void
    {
        $this->expectException(UnexpectedTypeException::class);

        $this->validator->validate(new \stdClass(), new SsoOnlyRequiresIdentity());
    }

    public function test_only_its_own_constraint_is_validated(): void
    {
        $this->expectException(UnexpectedTypeException::class);

        $this->validator->validate($this->user(), new NewEmailAddress());
    }

    private function user(bool $isSsoOnly = false): User
    {
        $user = new User('user', 'user@example.com', true, ['ROLE_USER'], 'hash');
        $user->setSsoOnly($isSsoOnly)->setCreatedAt(new \DateTimeImmutable())->setModifiedAt(new \DateTime());
        $this->entityManager->persist($user);
        $this->entityManager->flush();

        return $user;
    }
}
