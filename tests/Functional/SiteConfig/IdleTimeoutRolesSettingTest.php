<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Tests\Functional\SiteConfig;

use PHPUnit\Framework\Attributes\DataProvider;
use Silverback\ApiComponentsBundle\Entity\Core\SiteConfigParameter;
use Silverback\ApiComponentsBundle\Security\Session\IdleTimeout;
use Silverback\ApiComponentsBundle\Tests\Functional\FunctionalTestCase;
use Silverback\ApiComponentsBundle\Tests\Functional\TestBundle\Entity\User;
use Silverback\ApiComponentsBundle\Tests\Functional\User\UserTrait;

final class IdleTimeoutRolesSettingTest extends FunctionalTestCase
{
    use UserTrait;

    private const string IRI = '/_/site_config_parameters/' . IdleTimeout::SITE_CONFIG_ROLES_KEY;

    /**
     * @return iterable<string, array{string}>
     */
    public static function validValues(): iterable
    {
        yield 'everyone signed in' => ['ROLE_USER'];
        yield 'super admins only' => ['ROLE_SUPER_ADMIN'];
        yield 'every allowed role' => ['ROLE_USER,ROLE_CMS_EDITOR,ROLE_CMS_ADMIN,ROLE_USER_ADMIN,ROLE_ADMIN,ROLE_SUPER_ADMIN'];
        yield 'spaces around items' => [' ROLE_CMS_ADMIN , ROLE_USER_ADMIN '];
        yield 'a duplicate' => ['ROLE_ADMIN,ROLE_ADMIN'];
    }

    #[DataProvider('validValues')]
    public function test_a_user_admin_sets_who_the_admins_idle_limit_applies_to(string $value): void
    {
        $client = static::createClient();
        self::loginWithRoles($client, ['ROLE_USER_ADMIN', 'ROLE_CMS_ADMIN']);

        self::requestJsonLd($client, 'POST', '/_/site_config_parameters', ['key' => IdleTimeout::SITE_CONFIG_ROLES_KEY, 'value' => $value]);

        self::assertResponseStatusCodeSame(201);
        self::assertSame($value, static::getEntityManager()->find(SiteConfigParameter::class, IdleTimeout::SITE_CONFIG_ROLES_KEY)?->getValue());
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function invalidValues(): iterable
    {
        yield 'an unknown role' => ['ROLE_CMS_ADMIN,ROLE_KIOSK'];
        yield 'a role in lower case' => ['role_user'];
        yield 'empty' => [''];
        yield 'only spaces' => ['   '];
        yield 'an empty item' => ['ROLE_CMS_ADMIN,,ROLE_USER_ADMIN'];
        yield 'a list' => [['ROLE_USER']];
    }

    #[DataProvider('invalidValues')]
    public function test_an_invalid_list_of_roles_is_refused_on_value(mixed $value): void
    {
        $client = static::createClient();
        self::loginWithRoles($client, ['ROLE_USER_ADMIN', 'ROLE_CMS_ADMIN']);

        self::requestJsonLd($client, 'POST', '/_/site_config_parameters', ['key' => IdleTimeout::SITE_CONFIG_ROLES_KEY, 'value' => $value]);

        self::assertResponseStatusCodeSame(422);
        self::assertSame(['value'], array_column($client->getResponse()->toArray(false)['violations'], 'propertyPath'));
        self::assertNull(static::getEntityManager()->find(SiteConfigParameter::class, IdleTimeout::SITE_CONFIG_ROLES_KEY));
    }

    public function test_a_content_admin_cannot_create_the_idle_roles_setting(): void
    {
        $client = static::createClient();
        self::loginWithRoles($client, ['ROLE_CMS_ADMIN']);

        self::requestJsonLd($client, 'POST', '/_/site_config_parameters', ['key' => IdleTimeout::SITE_CONFIG_ROLES_KEY, 'value' => 'ROLE_SUPER_ADMIN']);

        self::assertResponseStatusCodeSame(403);
        self::assertNull(static::getEntityManager()->find(SiteConfigParameter::class, IdleTimeout::SITE_CONFIG_ROLES_KEY));
    }

    /**
     * @return iterable<string, array{string, ?array<string, string>}>
     */
    public static function contentAdminChanges(): iterable
    {
        yield 'a patch' => ['PATCH', ['value' => 'ROLE_SUPER_ADMIN']];
        yield 'a put' => ['PUT', ['key' => IdleTimeout::SITE_CONFIG_ROLES_KEY, 'value' => 'ROLE_SUPER_ADMIN']];
        yield 'a delete' => ['DELETE', null];
    }

    #[DataProvider('contentAdminChanges')]
    public function test_a_content_admin_cannot_change_the_idle_roles_setting(string $method, ?array $body): void
    {
        $client = static::createClient();
        static::persistAndFlush((new SiteConfigParameter())->setKey(IdleTimeout::SITE_CONFIG_ROLES_KEY)->setValue('ROLE_USER'));
        self::loginWithRoles($client, ['ROLE_CMS_ADMIN']);

        self::requestJsonLd($client, $method, self::IRI, $body);

        self::assertResponseStatusCodeSame(403);
        static::getEntityManager()->clear();
        self::assertSame('ROLE_USER', static::getEntityManager()->find(SiteConfigParameter::class, IdleTimeout::SITE_CONFIG_ROLES_KEY)?->getValue());
    }

    public function test_changing_the_idle_roles_setting_clears_no_users_own_limit(): void
    {
        $client = static::createClient();
        $user = self::createUser(['ROLE_CMS_ADMIN'], 'editor_user', 'editor@example.com');
        self::changeUser($user, static fn (User $stored) => $stored->setIdleTimeoutMinutes(10));
        self::loginWithRoles($client, ['ROLE_USER_ADMIN', 'ROLE_CMS_ADMIN'], 'admin_user', 'admin@example.com');

        self::requestJsonLd($client, 'POST', '/_/site_config_parameters', ['key' => IdleTimeout::SITE_CONFIG_ROLES_KEY, 'value' => 'ROLE_SUPER_ADMIN']);

        self::assertResponseStatusCodeSame(201);
        static::getEntityManager()->clear();
        self::assertSame(10, static::findByIri(self::iriOf($user))?->getIdleTimeoutMinutes());
    }
}
