<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Tests\Functional\Sso;

use PHPUnit\Framework\Attributes\DataProvider;
use Silverback\ApiComponentsBundle\Sso\Entity\SsoIdentity;
use Silverback\ApiComponentsBundle\Tests\Functional\FunctionalTestCase;
use Silverback\ApiComponentsBundle\Tests\Functional\TestBundle\Doctrine\QueryCountingMiddleware;
use Silverback\ApiComponentsBundle\Tests\Functional\Trait\ApiRequestTrait;
use Silverback\ApiComponentsBundle\Tests\Functional\Trait\AuthenticationTrait;
use Silverback\ApiComponentsBundle\Tests\Functional\Trait\ResourceTrait;
use Silverback\ApiComponentsBundle\Tests\Functional\TwoFactor\TwoFactorTrait;
use Silverback\ApiComponentsBundle\Validator\Constraints\SsoOnlyRequiresIdentity;

final class SsoOnlyTest extends FunctionalTestCase
{
    use ApiRequestTrait;
    use AuthenticationTrait;
    use ResourceTrait;
    use SsoTrait;
    use TwoFactorTrait;

    public function test_a_user_admin_makes_a_user_with_a_linked_account_sso_only(): void
    {
        $client = self::ssoClient();
        $user = self::createUser(['ROLE_USER'], 'member', 'member@example.com');
        self::linkIdentity($user, 'google', 'google-subject');
        self::loginWithRoles($client, ['ROLE_USER_ADMIN']);

        self::requestJsonLd($client, 'PATCH', self::iriOf($user), ['ssoOnly' => true]);

        self::assertResponseIsSuccessful();
        self::assertTrue($client->getResponse()->toArray()['ssoOnly']);
        self::assertTrue(self::reloadUser($user)->isSsoOnly());
    }

    public function test_an_sso_only_user_whose_accounts_were_linked_automatically_is_never_made_an_admin(): void
    {
        $client = self::ssoClient();
        $user = self::createUser(['ROLE_USER'], 'member', 'member@example.com');
        self::linkIdentity($user, 'google', 'google-subject');
        self::updateUser($user, ['ssoOnly' => true]);
        static::getEntityManager()->createQuery(\sprintf('UPDATE %s i SET i.autoLinked = true', SsoIdentity::class))->execute();
        self::loginWithRoles($client, ['ROLE_SUPER_ADMIN']);

        self::requestJsonLd($client, 'PATCH', self::iriOf($user), ['roles' => ['ROLE_CMS_ADMIN']]);

        self::assertResponseStatusCodeSame(422);
        $violation = $client->getResponse()->toArray(false)['violations'][0];
        self::assertSame(['roles', SsoOnlyRequiresIdentity::ADMIN_CODE, SsoOnlyRequiresIdentity::ADMIN_MESSAGE], [$violation['propertyPath'], $violation['code'], $violation['message']]);
        self::assertSame(['ROLE_USER'], self::reloadUser($user)->getRoles());
    }

    public function test_a_user_with_no_linked_account_cannot_be_made_sso_only(): void
    {
        $client = self::ssoClient();
        $user = self::createUser(['ROLE_USER'], 'member', 'member@example.com');
        self::loginWithRoles($client, ['ROLE_USER_ADMIN']);

        self::requestJsonLd($client, 'PATCH', self::iriOf($user), ['ssoOnly' => true]);

        self::assertResponseStatusCodeSame(422);
        $violation = $client->getResponse()->toArray(false)['violations'][0];
        self::assertSame('ssoOnly', $violation['propertyPath']);
        self::assertSame(SsoOnlyRequiresIdentity::CODE, $violation['code']);
        self::assertFalse(self::reloadUser($user)->isSsoOnly());
    }

    public function test_a_plain_user_cannot_make_themselves_sso_only(): void
    {
        $client = self::ssoClient();
        $user = self::createUser(['ROLE_USER']);
        self::addBearerToken($client, $user);
        self::linkIdentity($user, 'google', 'google-subject');

        self::requestJsonLd($client, 'PATCH', self::iriOf($user), ['ssoOnly' => true]);

        self::assertFalse(self::reloadUser($user)->isSsoOnly());
    }

    public function test_a_user_reads_their_own_sso_only_flag_on_me_and_nobody_elses(): void
    {
        $client = self::ssoClient();
        $user = self::createUser(['ROLE_USER']);
        self::linkIdentity($user, 'google', 'google-subject');
        self::updateUser($user, ['ssoOnly' => true]);
        $other = self::createUser(['ROLE_USER'], 'other', 'other@example.com');
        self::addBearerToken($client, self::reloadUser($user));

        $client->request('GET', self::API . '/me');
        self::assertTrue($client->getResponse()->toArray()['ssoOnly']);
        $client->request('GET', self::API . self::iriOf($user));
        self::assertTrue($client->getResponse()->toArray()['ssoOnly']);
        self::addBearerToken($client, self::reloadUser($other));
        $client->request('GET', self::API . '/me');
        self::assertFalse($client->getResponse()->toArray()['ssoOnly']);
        self::assertArrayNotHasKey('ssoProviders', $client->getResponse()->toArray());
    }

    public function test_a_user_admin_sees_the_providers_a_user_has_linked(): void
    {
        $client = self::ssoClient();
        $user = self::createUser(['ROLE_USER'], 'member', 'member@example.com');
        self::linkIdentity($user, 'google', 'google-subject');
        self::linkIdentity($user, 'github', '583231');
        $plain = self::createUser(['ROLE_USER'], 'plain', 'plain@example.com');
        self::loginWithRoles($client, ['ROLE_USER_ADMIN']);

        $client->request('GET', self::API . self::iriOf($user));
        self::assertSame(['github', 'google'], $client->getResponse()->toArray()['ssoProviders']);
        $client->request('GET', self::API . self::iriOf($plain));
        self::assertSame([], $client->getResponse()->toArray()['ssoProviders']);
    }

    #[DataProvider('userCounts')]
    public function test_the_user_list_looks_up_linked_providers_in_one_query(int $users): void
    {
        $client = self::ssoClient();
        for ($i = 0; $i < $users; ++$i) {
            self::linkIdentity(self::createUser(['ROLE_USER'], 'user' . $i, 'user' . $i . '@example.com'), 'google', 'subject-' . $i);
        }
        self::loginWithRoles($client, ['ROLE_USER_ADMIN'], 'user_admin', 'user_admin@example.com');
        static::rebootKernel();
        QueryCountingMiddleware::reset();

        $client->request('GET', self::API . '/users');

        self::assertResponseIsSuccessful();
        $providers = array_column($client->getResponse()->toArray()['member'], 'ssoProviders', 'username');
        self::assertSame(array_fill(0, $users, ['google']), array_values(array_diff_key($providers, ['user_admin' => true])));
        $queries = QueryCountingMiddleware::queriesOnTable(static::getEntityManager()->getClassMetadata(SsoIdentity::class)->getTableName());
        self::assertCount(1, $queries, implode("\n", $queries));
    }

    /**
     * @return iterable<string, array{int}>
     */
    public static function userCounts(): iterable
    {
        yield 'two users with a linked account' => [2];
        yield 'six users with a linked account' => [6];
    }

    public function test_turning_sso_only_on_signs_out_every_password_session(): void
    {
        $client = self::ssoClient();
        $user = self::createUser(['ROLE_USER'], 'member', 'member@example.com');
        self::linkIdentity($user, 'google', 'google-subject');
        self::signIn($client, 'member');
        self::assertResponseIsSuccessful();
        self::assertSame(1, self::refreshSessions($user));
        $admin = self::ssoClient();
        self::loginWithRoles($admin, ['ROLE_USER_ADMIN']);

        self::requestJsonLd($admin, 'PATCH', self::iriOf($user), ['ssoOnly' => true]);

        self::assertResponseIsSuccessful();
        self::assertSame(0, self::refreshSessions($user));
    }

    public function test_an_unrelated_change_to_an_sso_only_user_keeps_their_sessions(): void
    {
        $client = self::ssoClient();
        $user = self::createUser(['ROLE_USER'], 'member', 'member@example.com');
        self::linkIdentity($user, 'google', 'google-subject');
        self::updateUser($user, ['ssoOnly' => true]);
        self::signInWith($client, 'google');
        self::assertSame(1, self::refreshSessions($user));
        $admin = self::ssoClient();
        self::loginWithRoles($admin, ['ROLE_USER_ADMIN']);

        self::requestJsonLd($admin, 'PATCH', self::iriOf($user), ['username' => 'renamed']);

        self::assertResponseIsSuccessful();
        self::assertSame(1, self::refreshSessions($user));
    }

    public function test_turning_sso_only_on_makes_the_old_password_unusable_even_after_it_is_turned_off_again(): void
    {
        $client = self::ssoClient();
        $user = self::createUser(['ROLE_USER'], 'member', 'member@example.com');
        self::linkIdentity($user, 'google', 'google-subject');
        $admin = self::ssoClient();
        self::loginWithRoles($admin, ['ROLE_USER_ADMIN']);

        self::requestJsonLd($admin, 'PATCH', self::iriOf($user), ['ssoOnly' => true]);
        self::assertResponseIsSuccessful();
        self::requestJsonLd($admin, 'PATCH', self::iriOf($user), ['ssoOnly' => false]);
        self::assertResponseIsSuccessful();

        self::signIn($client, 'member');
        self::assertSame(401, $client->getResponse()->getStatusCode());
        self::assertFalse(self::reloadUser($user)->isSsoOnly());
    }
}
