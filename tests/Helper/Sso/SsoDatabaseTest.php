<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Tests\Helper\Sso;

use Doctrine\DBAL\Exception\DriverException;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\Tools\SchemaTool;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Silverback\ApiComponentsBundle\Entity\Sso\SsoAuthorizationRequest;
use Silverback\ApiComponentsBundle\Entity\Sso\SsoIdentity;
use Silverback\ApiComponentsBundle\Helper\Sso\AuthorizationRequests;
use Silverback\ApiComponentsBundle\Helper\Sso\SsoAccounts;
use Silverback\ApiComponentsBundle\Repository\Sso\SsoAuthorizationRequestRepository;
use Silverback\ApiComponentsBundle\Repository\Sso\SsoIdentityRepository;
use Silverback\ApiComponentsBundle\Repository\User\UserRepository;
use Silverback\ApiComponentsBundle\Security\AdminRoles;
use Silverback\ApiComponentsBundle\Tests\Doctrine\Extension\ORM\RouteDatabaseTrait;
use Silverback\ApiComponentsBundle\Tests\Functional\TestBundle\Entity\User;
use Silverback\ApiComponentsBundle\Tests\Security\AttemptCounterDatabase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Security\Core\Role\RoleHierarchy;

final class SsoDatabaseTest extends TestCase
{
    use RouteDatabaseTrait;
    use SsoDatabaseTrait;

    private EntityManager $entityManager;
    private EntityManager $otherEntityManager;
    private MockClock $clock;

    protected function setUp(): void
    {
        $parameters = self::connectionParameters();
        $this->entityManager = self::entityManager($parameters);
        $schemaTool = new SchemaTool($this->entityManager);
        if (!($parameters['memory'] ?? false)) {
            $schemaTool->dropDatabase();
        }
        $schemaTool->createSchema(array_map($this->entityManager->getClassMetadata(...), [User::class, SsoIdentity::class, SsoAuthorizationRequest::class]));
        $this->otherEntityManager = ($parameters['memory'] ?? false) ? $this->entityManager : self::entityManager($parameters);
        $this->clock = new MockClock('2026-12-09 12:00:00');
    }

    public function test_the_tables_carry_the_bundle_prefix(): void
    {
        self::assertSame(['_acb_sso_identity', '_acb_sso_authorization_request'], [
            $this->entityManager->getClassMetadata(SsoIdentity::class)->getTableName(),
            $this->entityManager->getClassMetadata(SsoAuthorizationRequest::class)->getTableName(),
        ]);
    }

    public function test_a_state_is_consumed_by_exactly_one_request(): void
    {
        $started = $this->requests($this->entityManager)->start('google', SsoAuthorizationRequest::SIGN_IN, '/admin?x=1');

        $first = $this->requests($this->entityManager)->consume($started['state']);
        $second = $this->requests($this->otherEntityManager)->consume($started['state']);

        self::assertSame(['google', SsoAuthorizationRequest::SIGN_IN, '/admin?x=1'], [$first?->provider, $first?->purpose, $first?->redirectPath]);
        self::assertNull($second);
        self::assertSame(0, (int) $this->entityManager->getConnection()->fetchOne('SELECT COUNT(*) FROM _acb_sso_authorization_request'));
    }

    public function test_an_expired_state_is_deleted_and_refused_where_it_started(): void
    {
        $started = $this->requests($this->entityManager)->start('google', SsoAuthorizationRequest::LINK, '/account', $this->persistUser());
        $this->clock->sleep(AuthorizationRequests::LIFETIME);

        $pending = $this->requests($this->otherEntityManager)->consume($started['state']);
        self::assertSame([false, '', SsoAuthorizationRequest::LINK, '/account'], [$pending?->isUsable, $pending?->codeVerifier, $pending?->purpose, $pending?->redirectPath]);
        self::assertSame(0, (int) $this->entityManager->getConnection()->fetchOne('SELECT COUNT(*) FROM _acb_sso_authorization_request'));
    }

    public function test_a_state_from_another_secret_is_refused(): void
    {
        $started = $this->requests($this->entityManager)->start('google', SsoAuthorizationRequest::SIGN_IN, '/');

        $pending = (new AuthorizationRequests(new SsoAuthorizationRequestRepository(AttemptCounterDatabase::registry($this->otherEntityManager)), $this->clock, 'another-secret'))->consume($started['state']);

        self::assertSame([false, ''], [$pending?->isUsable, $pending?->codeVerifier]);
    }

    public function test_one_provider_account_links_to_one_user(): void
    {
        $this->entityManager->persist(new SsoIdentity($this->persistUser('a'), 'google', 'subject', null, $this->clock->now()));
        $this->entityManager->flush();
        $this->otherEntityManager->persist(new SsoIdentity($this->otherEntityManager->find(User::class, $this->persistUser('b')->getId()), 'google', 'subject', null, $this->clock->now()));

        $this->expectException(UniqueConstraintViolationException::class);

        $this->otherEntityManager->flush();
    }

    public function test_a_user_has_one_account_per_provider(): void
    {
        $user = $this->persistUser();
        $this->entityManager->persist(new SsoIdentity($user, 'google', 'first', null, $this->clock->now()));
        $this->entityManager->persist(new SsoIdentity($user, 'github', 'first', null, $this->clock->now()));
        $this->entityManager->flush();
        $this->entityManager->persist(new SsoIdentity($user, 'google', 'second', null, $this->clock->now()));

        $this->expectException(UniqueConstraintViolationException::class);

        $this->entityManager->flush();
    }

    public function test_deleting_a_user_deletes_their_links(): void
    {
        $user = $this->persistUser();
        $this->entityManager->persist(new SsoIdentity($user, 'google', 'subject', null, $this->clock->now()));
        $this->entityManager->flush();

        if ($this->entityManager->getConnection()->getDatabasePlatform() instanceof SQLitePlatform) {
            $this->entityManager->getConnection()->executeStatement('PRAGMA foreign_keys = ON');
        }
        $this->entityManager->getConnection()->executeStatement('DELETE FROM ' . $this->entityManager->getConnection()->quoteSingleIdentifier($this->entityManager->getClassMetadata(User::class)->getTableName()));

        self::assertSame(0, (int) $this->entityManager->getConnection()->fetchOne('SELECT COUNT(*) FROM _acb_sso_identity'));
    }

    public function test_a_second_unlink_waits_for_the_first_then_sees_that_it_took_the_other_way_to_sign_in(): void
    {
        $connection = $this->entityManager->getConnection();
        $platform = $connection->getDatabasePlatform();
        if ($platform instanceof SQLitePlatform) {
            self::markTestSkipped('SQLite has no row locks.');
        }
        $user = $this->persistUser()->setSsoOnly(true);
        $this->entityManager->persist(new SsoIdentity($user, 'google', 'google-subject', null, $this->clock->now()));
        $this->entityManager->persist(new SsoIdentity($user, 'github', 'github-subject', null, $this->clock->now()));
        $this->entityManager->flush();
        $other = $this->otherEntityManager;
        $other->getConnection()->executeStatement($platform instanceof PostgreSQLPlatform ? "SET lock_timeout = '1s'" : 'SET SESSION innodb_lock_wait_timeout = 1');
        $otherUser = $other->find(User::class, $user->getId());
        \assert($otherUser instanceof User);

        $connection->beginTransaction();
        self::assertTrue($this->accounts($this->entityManager)->lockAndHasOtherWayToSignIn($user, 'google'));

        $other->getConnection()->beginTransaction();
        $waited = false;
        try {
            $this->accounts($other)->lockAndHasOtherWayToSignIn($otherUser, 'github');
        } catch (DriverException) {
            $waited = true;
        }
        self::assertTrue($waited);
        $other->getConnection()->rollBack();

        $this->entityManager->createQuery(\sprintf("DELETE FROM %s i WHERE i.provider = 'google'", SsoIdentity::class))->execute();
        $connection->commit();

        $other->getConnection()->beginTransaction();
        self::assertFalse($this->accounts($other)->lockAndHasOtherWayToSignIn($otherUser, 'github'));
        $other->getConnection()->rollBack();
    }

    /**
     * @return iterable<string, array{bool, string, list<string>, bool}>
     */
    public static function waysToSignIn(): iterable
    {
        yield 'a password' => [false, 'hash', [], true];
        yield 'an empty password' => [false, '', [], false];
        yield 'sso only' => [true, 'hash', [], false];
        yield 'sso only with another account' => [true, 'hash', ['github'], true];
        yield 'an empty password with another account' => [false, '', ['github'], true];
    }

    /**
     * @param list<string> $others
     */
    #[DataProvider('waysToSignIn')]
    public function test_another_way_to_sign_in_is_read_from_the_locked_rows(bool $isSsoOnly, string $password, array $others, bool $hasOtherWay): void
    {
        $user = $this->persistUser()->setSsoOnly($isSsoOnly);
        $this->entityManager->persist(new SsoIdentity($user, 'google', 'google-subject', null, $this->clock->now()));
        foreach ($others as $provider) {
            $this->entityManager->persist(new SsoIdentity($user, $provider, $provider . '-subject', null, $this->clock->now()));
        }
        $this->entityManager->flush();
        $this->entityManager->getConnection()->update($this->entityManager->getClassMetadata(User::class)->getTableName(), ['password' => $password], ['id' => (string) $user->getId()]);
        $stale = $this->otherEntityManager === $this->entityManager ? $user : $this->otherEntityManager->find(User::class, $user->getId());
        \assert($stale instanceof User);
        $stale->setSsoOnly(false)->setPassword('hash');

        self::assertSame($hasOtherWay, $this->otherEntityManager->getConnection()->transactional(fn (): bool => $this->accounts($this->otherEntityManager)->lockAndHasOtherWayToSignIn($stale, 'google')));
    }

    private function accounts(EntityManager $manager): SsoAccounts
    {
        $registry = AttemptCounterDatabase::registry($manager);

        return new SsoAccounts($registry, new SsoIdentityRepository($registry), new UserRepository($registry, User::class, 3600, 3600), new RoleHierarchy(AdminRoles::HIERARCHY), $this->clock);
    }

    private function requests(EntityManager $manager): AuthorizationRequests
    {
        return new AuthorizationRequests(new SsoAuthorizationRequestRepository(AttemptCounterDatabase::registry($manager)), $this->clock, 'kernel-secret');
    }

    private function persistUser(string $username = 'user'): User
    {
        $user = new User($username, $username . '@example.com', true, ['ROLE_USER'], 'hash');
        $user->setCreatedAt(new \DateTimeImmutable())->setModifiedAt(new \DateTime());
        $this->entityManager->persist($user);
        $this->entityManager->flush();

        return $user;
    }
}
