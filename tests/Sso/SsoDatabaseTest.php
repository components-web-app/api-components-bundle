<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Tests\Sso;

use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\Tools\SchemaTool;
use PHPUnit\Framework\TestCase;
use Silverback\ApiComponentsBundle\Sso\AuthorizationRequests;
use Silverback\ApiComponentsBundle\Sso\Entity\SsoAuthorizationRequest;
use Silverback\ApiComponentsBundle\Sso\Entity\SsoIdentity;
use Silverback\ApiComponentsBundle\Tests\Doctrine\Extension\ORM\RouteDatabaseTrait;
use Silverback\ApiComponentsBundle\Tests\Functional\TestBundle\Entity\User;
use Silverback\ApiComponentsBundle\Tests\Security\AttemptCounterDatabase;
use Symfony\Component\Clock\MockClock;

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

    public function test_an_expired_state_is_deleted_and_refused(): void
    {
        $started = $this->requests($this->entityManager)->start('google', SsoAuthorizationRequest::LINK, '/', $this->persistUser());
        $this->clock->sleep(AuthorizationRequests::LIFETIME);

        self::assertNull($this->requests($this->otherEntityManager)->consume($started['state']));
        self::assertSame(0, (int) $this->entityManager->getConnection()->fetchOne('SELECT COUNT(*) FROM _acb_sso_authorization_request'));
    }

    public function test_a_state_from_another_secret_is_refused(): void
    {
        $started = $this->requests($this->entityManager)->start('google', SsoAuthorizationRequest::SIGN_IN, '/');

        self::assertNull((new AuthorizationRequests(AttemptCounterDatabase::registry($this->otherEntityManager), $this->clock, 'another-secret'))->consume($started['state']));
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

    private function requests(EntityManager $manager): AuthorizationRequests
    {
        return new AuthorizationRequests(AttemptCounterDatabase::registry($manager), $this->clock, 'kernel-secret');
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
