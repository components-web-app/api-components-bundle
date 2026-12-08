<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Tests\Helper\User;

use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\Events;
use Doctrine\ORM\ORMSetup;
use Doctrine\ORM\Tools\SchemaTool;
use Doctrine\Persistence\ManagerRegistry;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Silverback\ApiComponentsBundle\AttributeReader\TimestampedAttributeReader;
use Silverback\ApiComponentsBundle\Entity\User\AbstractUser;
use Silverback\ApiComponentsBundle\EventListener\Doctrine\TimestampedListener;
use Silverback\ApiComponentsBundle\Helper\User\ActiveSuperAdmins;
use Silverback\ApiComponentsBundle\Repository\User\UserRepository;
use Silverback\ApiComponentsBundle\Security\AdminRoles;
use Silverback\ApiComponentsBundle\Tests\Doctrine\Extension\ORM\RouteDatabaseTrait;
use Silverback\ApiComponentsBundle\Tests\Functional\TestBundle\Entity\User;
use Silverback\ApiComponentsBundle\Tests\Helper\Publishable\PublishableDatabaseTrait;
use Silverback\ApiComponentsBundle\Tests\Helper\User\Entity\JoinedStaffUser;
use Silverback\ApiComponentsBundle\Tests\Helper\User\Entity\JoinedUser;
use Symfony\Component\Security\Core\Role\RoleHierarchy;

final class ActiveSuperAdminsTest extends TestCase
{
    use PublishableDatabaseTrait;
    use RouteDatabaseTrait;

    private ?string $databaseFile = null;

    protected function tearDown(): void
    {
        if (null !== $this->databaseFile) {
            unlink($this->databaseFile);
        }
    }

    /**
     * @return iterable<string, array{list<string>, bool}>
     */
    public static function roles(): iterable
    {
        yield 'the super admin role' => [['ROLE_USER', 'ROLE_SUPER_ADMIN'], true];
        yield 'a role above the super admin role' => [['ROLE_OWNER'], true];
        yield 'the admin and user admin roles' => [['ROLE_ADMIN', 'ROLE_USER_ADMIN'], false];
        yield 'a role whose name contains the super admin role' => [['ROLE_SUPER_ADMIN_ASSISTANT'], false];
        yield 'no role' => [[], false];
    }

    /**
     * @param list<string> $roles
     */
    #[DataProvider('roles')]
    public function test_a_super_admin_reaches_the_super_admin_role(array $roles, bool $expected): void
    {
        $this->setUpPublishableDatabase();

        self::assertSame($expected, $this->activeSuperAdmins()->isSuperAdmin($roles));
    }

    public function test_a_user_is_judged_as_it_was_loaded_whatever_the_write_changes(): void
    {
        $this->setUpPublishableDatabase();
        $superAdmin = $this->persistUser('super');
        $admin = $this->persistUser('admin', ['ROLE_ADMIN']);
        $superAdmin->setEnabled(false)->setRoles([]);
        $admin->setRoles(['ROLE_SUPER_ADMIN']);

        self::assertTrue($this->activeSuperAdmins()->includedWhenLoaded($superAdmin, $this->entityManager));
        self::assertFalse($this->activeSuperAdmins()->includedWhenLoaded($admin, $this->entityManager));
        self::assertFalse($this->activeSuperAdmins()->includedWhenLoaded(new User('new', 'new@example.com', true, ['ROLE_SUPER_ADMIN']), $this->entityManager));
    }

    /**
     * @return iterable<string, array{list<string>, bool, bool, bool, bool}>
     */
    public static function otherUsers(): iterable
    {
        yield 'another super admin' => [['ROLE_SUPER_ADMIN'], true, true, true, false];
        yield 'another user above the super admin role' => [['ROLE_OWNER'], true, true, true, false];
        yield 'a disabled super admin' => [['ROLE_SUPER_ADMIN'], false, true, false, true];
        yield 'a user admin' => [['ROLE_ADMIN', 'ROLE_USER_ADMIN'], true, true, false, true];
        yield 'an unverified super admin who cannot sign in' => [['ROLE_SUPER_ADMIN'], true, false, true, true];
        yield 'an unverified super admin who can sign in' => [['ROLE_SUPER_ADMIN'], true, false, false, false];
    }

    /**
     * @param list<string> $roles
     */
    #[DataProvider('otherUsers')]
    public function test_a_super_admin_is_the_last_when_no_other_can_sign_in(array $roles, bool $enabled, bool $verified, bool $denyUnverifiedLogin, bool $expected): void
    {
        $this->setUpPublishableDatabase(self::connectionParameters());
        $superAdmin = $this->persistUser('super');
        $this->persistUser('other', $roles, $enabled, $verified);

        self::assertSame($expected, $this->isLastInTransaction($superAdmin, $this->activeSuperAdmins($denyUnverifiedLogin)));
    }

    public function test_a_user_who_is_no_longer_an_active_super_admin_is_not_the_last(): void
    {
        $this->setUpPublishableDatabase(self::connectionParameters());
        $demoted = $this->persistUser('demoted');
        $this->persistUser('super');
        $this->entityManager->createQuery(\sprintf('UPDATE %s u SET u.enabled = false WHERE u.username = :username', User::class))->execute(['username' => 'demoted']);

        self::assertFalse($this->isLastInTransaction($demoted, $this->activeSuperAdmins()));
    }

    public function test_every_class_of_a_joined_user_hierarchy_counts(): void
    {
        $this->setUpPublishableDatabase(self::connectionParameters());
        $configuration = ORMSetup::createAttributeMetadataConfig([__DIR__ . '/Entity'], true);
        $configuration->enableNativeLazyObjects(true);
        $this->entityManager = new EntityManager($this->entityManager->getConnection(), $configuration);
        $this->entityManager->getEventManager()->addEventListener(Events::loadClassMetadata, new TimestampedListener(new TimestampedAttributeReader($this->registry)));
        $schemaTool = new SchemaTool($this->entityManager);
        $metadata = $this->entityManager->getMetadataFactory()->getAllMetadata();
        $schemaTool->dropSchema($metadata);
        $schemaTool->createSchema($metadata);
        $staff = $this->persistUser('staff', class: JoinedStaffUser::class);

        self::assertTrue($this->isLastInTransaction($staff, $this->activeSuperAdmins(class: JoinedStaffUser::class)));
        $this->persistUser('user', class: JoinedUser::class);
        self::assertFalse($this->isLastInTransaction($staff, $this->activeSuperAdmins(class: JoinedStaffUser::class)));
    }

    public function test_a_second_transaction_waits_for_the_first_then_sees_what_it_committed(): void
    {
        $parameters = self::connectionParameters();
        $this->setUpPublishableDatabase($parameters);
        $connection = $this->entityManager->getConnection();
        $platform = $connection->getDatabasePlatform();
        if ($platform instanceof SQLitePlatform) {
            self::markTestSkipped('SQLite has no row locks.');
        }
        $first = $this->persistUser('first');
        $second = $this->persistUser('second');
        $other = $this->otherEntityManager($parameters);
        $other->getConnection()->executeStatement($platform instanceof PostgreSQLPlatform ? "SET lock_timeout = '1s'" : 'SET SESSION innodb_lock_wait_timeout = 1');
        $activeSuperAdmins = $this->activeSuperAdmins();
        $otherActiveSuperAdmins = $this->activeSuperAdmins(entityManager: $other);

        $connection->beginTransaction();
        self::assertFalse($activeSuperAdmins->lockAndCheckIsLast($second));

        $other->getConnection()->beginTransaction();
        $waited = false;
        try {
            $otherActiveSuperAdmins->lockAndCheckIsLast($first);
        } catch (DriverException) {
            $waited = true;
        }
        self::assertTrue($waited);
        $other->getConnection()->rollBack();

        $other->getConnection()->beginTransaction();
        self::assertSame(2, (int) $other->createQuery(\sprintf('SELECT COUNT(u.id) FROM %s u', User::class))->getSingleScalarResult());
        $this->entityManager->remove($second);
        $this->entityManager->flush();
        $connection->commit();

        self::assertTrue($otherActiveSuperAdmins->lockAndCheckIsLast($first));
        $other->getConnection()->rollBack();
    }

    public function test_sqlite_refuses_the_second_write_of_two_transactions_which_both_passed_the_check(): void
    {
        $this->databaseFile = (string) tempnam(sys_get_temp_dir(), 'cwa-super-admins');
        $parameters = ['driver' => 'pdo_sqlite', 'path' => $this->databaseFile, 'driverOptions' => [\PDO::ATTR_TIMEOUT => 0]];
        $this->setUpPublishableDatabase($parameters);
        $first = $this->persistUser('first');
        $second = $this->persistUser('second');
        $other = $this->otherEntityManager($parameters);
        $activeSuperAdmins = $this->activeSuperAdmins();
        $otherActiveSuperAdmins = $this->activeSuperAdmins(entityManager: $other);
        $delete = \sprintf('DELETE FROM %s u WHERE u.username = :username', User::class);

        $this->entityManager->getConnection()->beginTransaction();
        $other->getConnection()->beginTransaction();
        self::assertFalse($activeSuperAdmins->lockAndCheckIsLast($second));
        self::assertFalse($otherActiveSuperAdmins->lockAndCheckIsLast($first));
        $this->entityManager->createQuery($delete)->execute(['username' => 'second']);

        $message = null;
        try {
            $other->createQuery($delete)->execute(['username' => 'first']);
        } catch (DriverException $exception) {
            $message = $exception->getMessage();
        }
        self::assertStringContainsString('database is locked', (string) $message);
        $other->getConnection()->rollBack();
        $this->entityManager->getConnection()->commit();

        self::assertSame(['first'], $other->createQuery(\sprintf('SELECT u.username FROM %s u', User::class))->getSingleColumnResult());
    }

    /**
     * @param class-string<AbstractUser> $class
     */
    private function activeSuperAdmins(bool $denyUnverifiedLogin = true, ?EntityManager $entityManager = null, string $class = User::class): ActiveSuperAdmins
    {
        $registry = $this->createStub(ManagerRegistry::class);
        $registry->method('getManagerForClass')->willReturn($entityManager ?? $this->entityManager);

        return new ActiveSuperAdmins(new UserRepository($registry, $class, 3600, 3600), new RoleHierarchy([...AdminRoles::HIERARCHY, 'ROLE_OWNER' => ['ROLE_SUPER_ADMIN']]), $denyUnverifiedLogin);
    }

    private function isLastInTransaction(AbstractUser $user, ActiveSuperAdmins $activeSuperAdmins): bool
    {
        return $this->entityManager->getConnection()->transactional(static fn (): bool => $activeSuperAdmins->lockAndCheckIsLast($user));
    }

    /**
     * @param array<string, mixed> $parameters
     */
    private function otherEntityManager(array $parameters): EntityManager
    {
        $configuration = $this->entityManager->getConfiguration();

        return new EntityManager(DriverManager::getConnection($parameters, $configuration), $configuration, $this->entityManager->getEventManager());
    }

    /**
     * @param list<string>               $roles
     * @param class-string<AbstractUser> $class
     */
    private function persistUser(string $username, array $roles = ['ROLE_SUPER_ADMIN'], bool $enabled = true, bool $verified = true, string $class = User::class): AbstractUser
    {
        $user = new $class($username, $username . '@example.com', $verified, $roles, 'hash', $enabled);
        $user->setCreatedAt(new \DateTimeImmutable())->setModifiedAt(new \DateTime());
        $this->entityManager->persist($user);
        $this->entityManager->flush();

        return $user;
    }
}
