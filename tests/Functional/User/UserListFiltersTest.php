<?php

/*
 * This file is part of the CWA API Bundle
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Cwa\ApiBundle\Tests\Functional\User;

use ApiPlatform\Test\Client;
use Cwa\ApiBundle\Tests\Functional\FunctionalTestCase;
use Cwa\ApiBundle\Tests\Functional\Trait\ApiRequestTrait;
use Cwa\ApiBundle\Tests\Functional\Trait\AuthenticationTrait;
use Cwa\ApiBundle\Tests\Functional\Trait\JsonTrait;
use PHPUnit\Framework\Attributes\DataProvider;

final class UserListFiltersTest extends FunctionalTestCase
{
    use ApiRequestTrait;
    use AuthenticationTrait;
    use JsonTrait;

    private const array ROLES = [
        'plain' => ['ROLE_USER'],
        'extension' => ['ROLE_SHOP'],
        'editor' => ['ROLE_CMS_EDITOR'],
        'editor-users' => ['ROLE_CMS_EDITOR', 'ROLE_USER_ADMIN'],
        'content' => ['ROLE_CMS_ADMIN'],
        'content and editor' => ['ROLE_CMS_ADMIN', 'ROLE_CMS_EDITOR'],
        'users' => ['ROLE_USER_ADMIN'],
        'content-users' => ['ROLE_CMS_ADMIN', 'ROLE_USER_ADMIN'],
        'admin' => ['ROLE_ADMIN'],
        'admin-users' => ['ROLE_ADMIN', 'ROLE_USER_ADMIN'],
    ];

    /**
     * @param list<string> $expected
     */
    #[DataProvider('roleLevels')]
    public function test_users_are_filtered_by_the_level_of_the_roles_they_reach(string $level, array $expected): void
    {
        $client = self::superAdminClient();
        foreach (self::ROLES as $username => $roles) {
            self::createUser($roles, $username, str_replace(' ', '.', $username) . '@example.com');
        }

        self::assertSame($expected, self::listed($client, 'roleLevel=' . $level));
        self::assertJsonNodeSame('totalItems', \count($expected));
    }

    /**
     * @return iterable<string, array{string, list<string>}>
     */
    public static function roleLevels(): iterable
    {
        yield 'user' => ['user', ['extension', 'plain']];
        yield 'editor' => ['editor', ['editor']];
        yield 'editor and user admin' => ['editor-users', ['editor-users']];
        yield 'content admin' => ['content', ['content', 'content and editor']];
        yield 'user admin' => ['users', ['users']];
        yield 'content and user admin' => ['content-users', ['content-users']];
        yield 'admin' => ['admin', ['admin']];
        yield 'admin and user admin' => ['admin-users', ['admin-users']];
        yield 'super admin' => ['super', ['new_user']];
    }

    /**
     * @param list<string> $expected
     */
    #[DataProvider('accountStatuses')]
    public function test_users_are_filtered_by_their_account_status(string $status, array $expected): void
    {
        $client = self::superAdminClient();
        self::createAccounts();

        self::assertSame($expected, self::listed($client, 'accountStatus=' . $status));
        self::assertJsonNodeSame('totalItems', \count($expected));
    }

    /**
     * @return iterable<string, array{string, list<string>}>
     */
    public static function accountStatuses(): iterable
    {
        yield 'active' => ['active', ['active', 'new_user']];
        yield 'unverified' => ['unverified', ['unverified']];
        yield 'disabled, whether verified or not' => ['disabled', ['disabled', 'disabled unverified']];
    }

    public function test_the_filters_combine_with_each_other_and_with_pagination(): void
    {
        $client = self::superAdminClient();
        self::createAccounts();

        self::assertSame(['active'], self::listed($client, 'accountStatus=active&roleLevel=user'));
        self::assertSame([], self::listed($client, 'accountStatus=unverified&roleLevel=super'));
        $pages = [];
        foreach ([1, 2] as $page) {
            $pages = [...$pages, ...self::listed($client, 'accountStatus=disabled&roleLevel=user&perPage=1&page=' . $page)];
            self::assertJsonNodeSame('totalItems', 2);
        }
        sort($pages);
        self::assertSame(['disabled', 'disabled unverified'], $pages);
    }

    #[DataProvider('refusedQueries')]
    public function test_anything_but_one_known_value_is_refused(string $query): void
    {
        $client = self::superAdminClient();

        self::requestJsonLd($client, 'GET', '/users?' . $query);

        self::assertResponseStatusCodeSame(422);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function refusedQueries(): iterable
    {
        yield 'an unknown status' => ['accountStatus=deleted'];
        yield 'an empty status' => ['accountStatus='];
        yield 'a list of statuses' => ['accountStatus[]=active'];
        yield 'an unknown level' => ['roleLevel=owner'];
        yield 'a role' => ['roleLevel=ROLE_ADMIN'];
        yield 'an empty level' => ['roleLevel='];
        yield 'a list of levels' => ['roleLevel[]=admin'];
    }

    public function test_the_filters_do_not_open_the_list_to_anyone_else(): void
    {
        $client = static::createClient();
        self::loginWithRoles($client, ['ROLE_CMS_ADMIN']);

        self::requestJsonLd($client, 'GET', '/users?roleLevel=super');

        self::assertResponseStatusCodeSame(403);
    }

    public function test_the_list_names_both_filters(): void
    {
        $client = self::superAdminClient();

        self::requestJsonLd($client, 'GET', '/users');

        self::assertSame(['accountStatus', 'roleLevel'], array_column(self::jsonNode('search.mapping'), 'variable'));
    }

    private static function superAdminClient(): Client
    {
        $client = static::createClient();
        self::loginAsSuperAdmin($client);

        return $client;
    }

    private static function createAccounts(): void
    {
        foreach (['active' => [true, true], 'unverified' => [true, false], 'disabled' => [false, true], 'disabled unverified' => [false, false]] as $username => [$enabled, $verified]) {
            $user = self::createUser(['ROLE_USER'], $username, str_replace(' ', '.', $username) . '@example.com');
            $user->setEnabled($enabled)->setEmailAddressVerified($verified);
            self::getEntityManager()->flush();
        }
        static::rebootKernel();
    }

    /**
     * @return list<string>
     */
    private static function listed(Client $client, string $query): array
    {
        self::requestJsonLd($client, 'GET', '/users?' . $query);
        self::assertResponseStatusCodeSame(200);
        $usernames = array_column(self::jsonNode('member'), 'username');
        sort($usernames);

        return $usernames;
    }
}
