<?php

/*
 * This file is part of the CWA API Bundle
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Cwa\ApiBundle\Tests\ApiPlatform\Parameter;

use ApiPlatform\Doctrine\Orm\Filter\FilterInterface;
use ApiPlatform\Doctrine\Orm\Util\QueryNameGenerator;
use ApiPlatform\Metadata\QueryParameter;
use Cwa\ApiBundle\ApiPlatform\Parameter\AccountStatusFilter;
use Cwa\ApiBundle\ApiPlatform\Parameter\RoleLevelFilter;
use Cwa\ApiBundle\Security\AdminRoles;
use Cwa\ApiBundle\Tests\Functional\TestBundle\Entity\User;
use Cwa\ApiBundle\Tests\Helper\Publishable\PublishableDatabaseTrait;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Security\Core\Role\RoleHierarchy;

final class UserListFiltersTest extends TestCase
{
    use PublishableDatabaseTrait;

    protected function setUp(): void
    {
        $this->setUpPublishableDatabase();
    }

    /**
     * @param list<string> $expected
     */
    #[DataProvider('statuses')]
    public function test_the_account_status_is_disabled_before_unverified_before_active(string $status, array $expected): void
    {
        $this->persistUser('active', [], true, true);
        $this->persistUser('unverified', [], true, false);
        $this->persistUser('disabled', [], false, true);
        $this->persistUser('disabled-unverified', [], false, false);

        self::assertSame($expected, $this->filtered(new AccountStatusFilter(), $status));
    }

    /**
     * @return iterable<string, array{string, list<string>}>
     */
    public static function statuses(): iterable
    {
        yield 'active' => ['active', ['active']];
        yield 'unverified' => ['unverified', ['unverified']];
        yield 'disabled' => ['disabled', ['disabled', 'disabled-unverified']];
    }

    /**
     * @param list<string> $expected
     */
    #[DataProvider('levels')]
    public function test_the_role_level_is_the_one_the_hierarchy_gives(string $level, array $expected): void
    {
        $this->persistUser('editor', ['ROLE_CMS_EDITOR']);
        $this->persistUser('plain', ['ROLE_USER']);
        $this->persistUser('plain-2', ['ROLE_USER']);
        $this->persistUser('super', ['ROLE_SUPER_ADMIN']);

        self::assertSame($expected, $this->filtered($this->roleLevelFilter(), $level));
    }

    /**
     * @return iterable<string, array{string, list<string>}>
     */
    public static function levels(): iterable
    {
        yield 'user' => ['user', ['plain', 'plain-2']];
        yield 'editor' => ['editor', ['editor']];
        yield 'super admin' => ['super', ['super']];
        yield 'a level nobody has' => ['admin', []];
    }

    public function test_the_user_level_lists_everyone_when_nobody_is_an_admin(): void
    {
        $this->persistUser('plain', ['ROLE_USER']);

        self::assertSame(['plain'], $this->filtered($this->roleLevelFilter(), 'user'));
    }

    public function test_only_known_values_are_accepted(): void
    {
        self::assertSame(['type' => 'string', 'enum' => ['active', 'unverified', 'disabled']], (new AccountStatusFilter())->getSchema(new QueryParameter()));
        self::assertSame(
            ['type' => 'string', 'enum' => ['user', 'editor', 'editor-users', 'content', 'users', 'content-users', 'admin', 'admin-users', 'super']],
            $this->roleLevelFilter()->getSchema(new QueryParameter()),
        );
    }

    private function roleLevelFilter(): RoleLevelFilter
    {
        return new RoleLevelFilter(new RoleHierarchy(AdminRoles::HIERARCHY));
    }

    /**
     * @return list<string>
     */
    private function filtered(FilterInterface $filter, string $value): array
    {
        $this->entityManager->flush();
        $parameter = new QueryParameter(key: 'filter');
        $parameter->setValue($value);
        $queryBuilder = $this->entityManager->createQueryBuilder()->select('o')->from(User::class, 'o')->orderBy('o.username');

        $filter->apply($queryBuilder, new QueryNameGenerator(), User::class, null, ['parameter' => $parameter]);

        return array_map(static fn (User $user): string => $user->getUsername(), $queryBuilder->getQuery()->getResult());
    }

    /**
     * @param list<string> $roles
     */
    private function persistUser(string $username, array $roles, bool $enabled = true, bool $verified = true): void
    {
        $user = new User($username, $username . '@example.com', $verified, $roles, 'hash', $enabled);
        $user->setCreatedAt(new \DateTimeImmutable())->setModifiedAt(new \DateTime());
        $this->entityManager->persist($user);
    }
}
