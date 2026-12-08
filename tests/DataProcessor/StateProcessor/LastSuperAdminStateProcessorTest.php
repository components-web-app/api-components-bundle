<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Tests\DataProcessor\StateProcessor;

use ApiPlatform\Metadata\Delete;
use ApiPlatform\Metadata\GraphQl\Mutation;
use ApiPlatform\Metadata\Operation;
use ApiPlatform\Metadata\Patch;
use ApiPlatform\Metadata\Put;
use ApiPlatform\State\ProcessorInterface;
use ApiPlatform\Validator\Exception\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Silverback\ApiComponentsBundle\DataProcessor\StateProcessor\LastSuperAdminStateProcessor;
use Silverback\ApiComponentsBundle\Helper\User\ActiveSuperAdmins;
use Silverback\ApiComponentsBundle\Repository\User\UserRepository;
use Silverback\ApiComponentsBundle\Security\AdminRoles;
use Silverback\ApiComponentsBundle\Tests\Functional\TestBundle\Entity\User;
use Silverback\ApiComponentsBundle\Tests\Helper\Publishable\PublishableDatabaseTrait;
use Symfony\Component\Security\Core\Role\RoleHierarchy;
use Symfony\Component\Validator\ConstraintViolationInterface;

final class LastSuperAdminStateProcessorTest extends TestCase
{
    use PublishableDatabaseTrait;

    /** @var list<int> */
    private array $transactionLevelsOfWrites = [];

    protected function setUp(): void
    {
        $this->setUpPublishableDatabase();
    }

    /**
     * @return iterable<string, array{Operation, \Closure(User): mixed, list<string>}>
     */
    public static function writesThatRemoveASuperAdmin(): iterable
    {
        yield 'a delete' => [new Delete(), static fn (User $user) => $user, ['']];
        yield 'a patch that disables' => [new Patch(), static fn (User $user) => $user->setEnabled(false), ['enabled']];
        yield 'a put that demotes' => [new Put(), static fn (User $user) => $user->setRoles(['ROLE_ADMIN', 'ROLE_USER_ADMIN']), ['roles']];
        yield 'a patch that disables and demotes' => [new Patch(), static fn (User $user) => $user->setEnabled(false)->setRoles([]), ['enabled', 'roles']];
    }

    /**
     * @param list<string> $paths
     */
    #[DataProvider('writesThatRemoveASuperAdmin')]
    public function test_a_write_that_removes_the_last_super_admin_is_refused(Operation $operation, \Closure $change, array $paths): void
    {
        $user = $this->persistUser('super');
        $change($user);

        $violations = [];
        try {
            $this->process($user, $operation);
        } catch (ValidationException $exception) {
            $violations = iterator_to_array($exception->getConstraintViolationList());
        }

        self::assertSame($paths, array_map(static fn (ConstraintViolationInterface $violation): string => $violation->getPropertyPath(), $violations));
        foreach ($violations as $violation) {
            self::assertSame('This is the last super admin account.', $violation->getMessage());
            self::assertSame($user, $violation->getRoot());
        }
        self::assertSame([], $this->transactionLevelsOfWrites);
        self::assertFalse($this->entityManager->getConnection()->isTransactionActive());
        self::assertTrue($this->entityManager->isOpen());
    }

    /**
     * @param list<string> $paths
     */
    #[DataProvider('writesThatRemoveASuperAdmin')]
    public function test_the_same_write_runs_in_the_transaction_of_the_check_while_another_super_admin_is_left(Operation $operation, \Closure $change, array $paths): void
    {
        $user = $this->persistUser('super');
        $this->persistUser('other');
        $change($user);

        self::assertSame('written', $this->process($user, $operation));
        self::assertSame([1], $this->transactionLevelsOfWrites);
        self::assertFalse($this->entityManager->getConnection()->isTransactionActive());
    }

    /**
     * @return iterable<string, array{list<string>, Operation, \Closure(User): mixed}>
     */
    public static function writesThatRemoveNoSuperAdmin(): iterable
    {
        yield 'another edit of the last super admin' => [['ROLE_SUPER_ADMIN'], new Patch(), static fn (User $user) => $user->setUsername('renamed')];
        yield 'a delete of an admin' => [['ROLE_ADMIN'], new Delete(), static fn (User $user) => $user];
        yield 'an edit of an admin' => [['ROLE_ADMIN'], new Patch(), static fn (User $user) => $user->setEnabled(false)];
        yield 'an operation that is not http' => [['ROLE_SUPER_ADMIN'], new Mutation(), static fn (User $user) => $user->setEnabled(false)];
    }

    /**
     * @param list<string> $roles
     */
    #[DataProvider('writesThatRemoveNoSuperAdmin')]
    public function test_any_other_write_opens_no_transaction(array $roles, Operation $operation, \Closure $change): void
    {
        $user = $this->persistUser('super', $roles);
        $change($user);

        self::assertSame('written', $this->process($user, $operation));
        self::assertSame([0], $this->transactionLevelsOfWrites);
    }

    public function test_data_other_than_a_user_is_passed_to_the_write(): void
    {
        self::assertSame('written', $this->process(new \stdClass(), new Delete()));
        self::assertSame([0], $this->transactionLevelsOfWrites);
    }

    private function process(object $data, Operation $operation): mixed
    {
        $inner = $this->createStub(ProcessorInterface::class);
        $inner->method('process')->willReturnCallback(function (mixed ...$arguments) use ($data, $operation): string {
            self::assertSame([$data, $operation, ['id' => 1], ['key' => 'value']], $arguments);
            $this->transactionLevelsOfWrites[] = $this->entityManager->getConnection()->getTransactionNestingLevel();

            return 'written';
        });
        $activeSuperAdmins = new ActiveSuperAdmins(new UserRepository($this->registry, User::class, 3600, 3600), new RoleHierarchy(AdminRoles::HIERARCHY));

        return (new LastSuperAdminStateProcessor($inner, $this->registry, $activeSuperAdmins))->process($data, $operation, ['id' => 1], ['key' => 'value']);
    }

    /**
     * @param list<string> $roles
     */
    private function persistUser(string $username, array $roles = ['ROLE_SUPER_ADMIN']): User
    {
        $user = new User($username, $username . '@example.com', true, $roles);
        $user->setCreatedAt(new \DateTimeImmutable())->setModifiedAt(new \DateTime());
        $this->entityManager->persist($user);
        $this->entityManager->flush();

        return $user;
    }
}
