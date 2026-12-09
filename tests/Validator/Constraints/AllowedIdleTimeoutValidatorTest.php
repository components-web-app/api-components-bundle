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
use Ramsey\Uuid\Uuid;
use Silverback\ApiComponentsBundle\Security\AdminRoles;
use Silverback\ApiComponentsBundle\Security\Session\IdleTimeout;
use Silverback\ApiComponentsBundle\Tests\Functional\TestBundle\Entity\User;
use Silverback\ApiComponentsBundle\Validator\Constraints\AllowedIdleTimeout;
use Silverback\ApiComponentsBundle\Validator\Constraints\AllowedIdleTimeoutValidator;
use Silverback\ApiComponentsBundle\Validator\Constraints\AssignableRoles;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorage;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\Role\RoleHierarchy;
use Symfony\Component\Validator\ConstraintValidatorInterface;
use Symfony\Component\Validator\Exception\UnexpectedTypeException;
use Symfony\Component\Validator\Test\ConstraintValidatorTestCase;

final class AllowedIdleTimeoutValidatorTest extends ConstraintValidatorTestCase
{
    private TokenStorage $tokenStorage;
    /** @var array<string, mixed> */
    private array $original = [];

    protected function createValidator(): ConstraintValidatorInterface
    {
        $this->tokenStorage = new TokenStorage();
        $unitOfWork = $this->createStub(UnitOfWork::class);
        $unitOfWork->method('getOriginalEntityData')->willReturnCallback(fn (): array => $this->original);
        $manager = $this->createStub(EntityManagerInterface::class);
        $manager->method('getUnitOfWork')->willReturn($unitOfWork);
        $registry = $this->createStub(ManagerRegistry::class);
        $registry->method('getManagerForClass')->willReturn($manager);
        $roleHierarchy = new RoleHierarchy(AdminRoles::HIERARCHY);

        return new AllowedIdleTimeoutValidator($registry, $this->tokenStorage, new IdleTimeout($roleHierarchy));
    }

    public function test_your_own_limit_longer_than_your_default_is_refused_on_idle_timeout_minutes(): void
    {
        $user = $this->signedIn(['ROLE_CMS_ADMIN'], 31);

        $this->validator->validate($user, new AllowedIdleTimeout());

        $this->buildViolation('Choose {{ limit }} minutes or fewer. Only a user admin can give you a longer limit.')
            ->setParameter('{{ limit }}', '30')
            ->atPath('property.path.idleTimeoutMinutes')
            ->assertRaised();
    }

    public function test_your_own_limit_up_to_your_default_is_accepted(): void
    {
        $this->validator->validate($this->signedIn(['ROLE_CMS_ADMIN'], 30), new AllowedIdleTimeout());

        $this->assertNoViolation();
    }

    public function test_a_user_with_no_default_chooses_any_limit(): void
    {
        $this->validator->validate($this->signedIn(['ROLE_USER'], 1440), new AllowedIdleTimeout());

        $this->assertNoViolation();
    }

    public function test_a_user_admin_may_only_shorten_their_own_limit(): void
    {
        $this->validator->validate($this->signedIn(['ROLE_USER_ADMIN'], 1440), new AllowedIdleTimeout());

        $this->buildViolation('Choose {{ limit }} minutes or fewer. Only a user admin can give you a longer limit.')
            ->setParameter('{{ limit }}', '30')
            ->atPath('property.path.idleTimeoutMinutes')
            ->assertRaised();
    }

    public function test_an_unchanged_limit_is_never_refused(): void
    {
        $user = $this->signedIn(['ROLE_CMS_ADMIN'], 480);
        $this->original = ['idleTimeoutMinutes' => 480];

        $this->validator->validate($user, new AllowedIdleTimeout());

        $this->assertNoViolation();
    }

    public function test_a_limit_set_on_another_user_is_left_to_the_user_operation_security(): void
    {
        $this->signedIn(['ROLE_CMS_ADMIN'], null);
        $other = self::withId((new User('other'))->setRoles(['ROLE_CMS_ADMIN'])->setIdleTimeoutMinutes(480));

        $this->validator->validate($other, new AllowedIdleTimeout());

        $this->assertNoViolation();
    }

    public function test_no_limit_and_no_token_check_nothing(): void
    {
        $this->validator->validate(self::withId((new User('subject'))->setRoles(['ROLE_CMS_ADMIN'])->setIdleTimeoutMinutes(480)), new AllowedIdleTimeout());
        $this->validator->validate($this->signedIn(['ROLE_CMS_ADMIN'], null), new AllowedIdleTimeout());

        $this->assertNoViolation();
    }

    public function test_it_is_a_class_constraint(): void
    {
        self::assertSame(AllowedIdleTimeout::CLASS_CONSTRAINT, (new AllowedIdleTimeout())->getTargets());
    }

    public function test_another_constraint_is_refused(): void
    {
        $this->expectException(UnexpectedTypeException::class);

        $this->validator->validate(new User('subject'), new AssignableRoles());
    }

    public function test_a_value_that_is_not_a_user_is_refused(): void
    {
        $this->expectException(UnexpectedTypeException::class);

        $this->validator->validate(new \stdClass(), new AllowedIdleTimeout());
    }

    /**
     * @param list<string> $roles
     */
    private function signedIn(array $roles, ?int $minutes): User
    {
        $user = self::withId((new User('subject'))->setRoles($roles)->setIdleTimeoutMinutes($minutes));
        $this->tokenStorage->setToken(new UsernamePasswordToken($user, 'main', $roles));

        return $user;
    }

    private static function withId(User $user): User
    {
        (new \ReflectionProperty(User::class, 'id'))->setValue($user, Uuid::uuid4());

        return $user;
    }
}
