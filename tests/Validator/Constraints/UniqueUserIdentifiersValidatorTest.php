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

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\UnitOfWork;
use Doctrine\Persistence\ManagerRegistry;
use PHPUnit\Framework\Attributes\DataProvider;
use Silverback\ApiComponentsBundle\Tests\Command\InMemoryUserRepository;
use Silverback\ApiComponentsBundle\Tests\Functional\TestBundle\Entity\User;
use Silverback\ApiComponentsBundle\Validator\Constraints\AssignableRoles;
use Silverback\ApiComponentsBundle\Validator\Constraints\UniqueUserIdentifiers;
use Silverback\ApiComponentsBundle\Validator\Constraints\UniqueUserIdentifiersValidator;
use Symfony\Component\Validator\ConstraintValidatorInterface;
use Symfony\Component\Validator\Exception\UnexpectedTypeException;
use Symfony\Component\Validator\Test\ConstraintValidatorTestCase;

/**
 * @extends ConstraintValidatorTestCase<UniqueUserIdentifiersValidator>
 */
final class UniqueUserIdentifiersValidatorTest extends ConstraintValidatorTestCase
{
    /** @var array<string, mixed> */
    private array $stored = [];

    private User $existing;

    protected function createValidator(): ConstraintValidatorInterface
    {
        $unitOfWork = $this->createStub(UnitOfWork::class);
        $unitOfWork->method('getOriginalEntityData')->willReturnCallback(fn (): array => $this->stored);
        $entityManager = $this->createStub(EntityManagerInterface::class);
        $entityManager->method('getUnitOfWork')->willReturn($unitOfWork);
        $registry = $this->createStub(ManagerRegistry::class);
        $registry->method('getManagerForClass')->willReturn($entityManager);

        return new UniqueUserIdentifiersValidator($registry, new InMemoryUserRepository([$this->existing = new User('name@example.com', 'email@example.com'), new User()]));
    }

    /**
     * @return iterable<string, array{string, User, string}>
     */
    public static function clashes(): iterable
    {
        yield 'the username' => ['username', new User('email@example.com', 'own@example.com'), 'Sorry, that user already exists in the database.'];
        yield 'the email address' => ['emailAddress', new User('own', 'name@example.com'), 'Sorry, that email address already exists in the database.'];
        yield 'the new email address' => ['newEmailAddress', (new User('own', 'own@example.com'))->setNewEmailAddress('name@example.com'), 'Someone else is already registered with that email address.'];
        yield 'another users username in another case' => ['username', new User('Name@Example.com', 'own@example.com'), 'Sorry, that user already exists in the database.'];
        yield 'another users username with surrounding whitespace' => ['username', new User(' name@example.com ', 'own@example.com'), 'Sorry, that user already exists in the database.'];
        yield 'another users email address in another case' => ['emailAddress', new User('own', 'Email@Example.com'), 'Sorry, that email address already exists in the database.'];
        yield 'another users email address as a new email address' => ['newEmailAddress', (new User('own', 'own@example.com'))->setNewEmailAddress('EMAIL@example.com'), 'Someone else is already registered with that email address.'];
    }

    #[DataProvider('clashes')]
    public function test_a_changed_value_that_identifies_another_user_is_refused_on_its_field(string $field, User $user, string $message): void
    {
        $this->stored = [$field => 'before'];

        $this->validator->validate($user, new UniqueUserIdentifiers());

        $this->buildViolation($message)->atPath('property.path.' . $field)->assertRaised();
    }

    #[DataProvider('clashes')]
    public function test_a_stored_value_is_not_checked(string $field, User $user, string $message): void
    {
        $this->stored = ['username' => $user->getUsername(), 'emailAddress' => $user->getEmailAddress(), 'newEmailAddress' => $user->getNewEmailAddress()];

        $this->validator->validate($user, new UniqueUserIdentifiers());

        $this->assertNoViolation();
    }

    #[DataProvider('clashes')]
    public function test_a_field_that_already_has_a_violation_gets_no_second_one(string $field, User $user, string $message): void
    {
        $this->context->buildViolation('taken')->atPath($field)->addViolation();

        $this->validator->validate($user, new UniqueUserIdentifiers());

        $this->buildViolation('taken')->atPath('property.path.' . $field)->assertRaised();
    }

    #[DataProvider('clashes')]
    public function test_a_violation_on_another_field_does_not_hide_the_clash(string $field, User $user, string $message): void
    {
        $this->context->buildViolation('other')->atPath('roles')->addViolation();

        $this->validator->validate($user, new UniqueUserIdentifiers());

        $this->buildViolation('other')->atPath('property.path.roles')
            ->buildNextViolation($message)->atPath('property.path.' . $field)
            ->assertRaised();
    }

    public function test_a_users_own_values_never_conflict_with_themselves(): void
    {
        $this->stored = ['username' => 'before', 'emailAddress' => 'before', 'newEmailAddress' => 'before'];
        $this->existing->setUsername('Name@Example.com')->setEmailAddress('Email@Example.com')->setNewEmailAddress('NAME@example.com');

        $this->validator->validate($this->existing, new UniqueUserIdentifiers());

        $this->assertNoViolation();
    }

    public function test_a_blank_value_is_left_to_the_other_constraints(): void
    {
        $this->validator->validate((new User())->setNewEmailAddress(''), new UniqueUserIdentifiers());

        $this->assertNoViolation();
    }

    public function test_another_constraint_is_refused(): void
    {
        $this->expectException(UnexpectedTypeException::class);
        $this->validator->validate(new User(), new AssignableRoles());
    }

    public function test_anything_but_a_user_is_refused(): void
    {
        $this->expectException(UnexpectedTypeException::class);
        $this->validator->validate(new \stdClass(), new UniqueUserIdentifiers());
    }
}
