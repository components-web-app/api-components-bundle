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
use Silverback\ApiComponentsBundle\Tests\Functional\TestBundle\Stub\HubStub;
use Silverback\ApiComponentsBundle\Tests\Functional\Trait\ApiRequestTrait;
use Silverback\ApiComponentsBundle\Tests\Functional\Trait\AuthenticationTrait;
use Silverback\ApiComponentsBundle\Tests\Functional\Trait\MercureTrait;
use Silverback\ApiComponentsBundle\Tests\Functional\Trait\ResourceTrait;
use Symfony\Component\Mercure\Update;

final class IdleTimeoutSettingTest extends FunctionalTestCase
{
    use ApiRequestTrait;
    use AuthenticationTrait;
    use MercureTrait;
    use ResourceTrait;

    private const string IRI = '/_/site_config_parameters/' . IdleTimeout::SITE_CONFIG_KEY;

    /**
     * @return iterable<string, array{string}>
     */
    public static function validValues(): iterable
    {
        yield 'five minutes' => ['5'];
        yield 'a day' => ['1440'];
        yield 'off' => ['off'];
    }

    #[DataProvider('validValues')]
    public function test_a_user_admin_sets_the_admins_idle_limit(string $value): void
    {
        $client = static::createClient();
        self::loginWithRoles($client, ['ROLE_USER_ADMIN', 'ROLE_CMS_ADMIN']);

        self::requestJsonLd($client, 'POST', '/_/site_config_parameters', ['key' => IdleTimeout::SITE_CONFIG_KEY, 'value' => $value]);

        self::assertResponseStatusCodeSame(201);
        self::assertSame($value, static::getEntityManager()->find(SiteConfigParameter::class, IdleTimeout::SITE_CONFIG_KEY)?->getValue());
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function invalidValues(): iterable
    {
        yield 'four minutes' => ['4'];
        yield 'more than a day' => ['1441'];
        yield 'zero' => ['0'];
        yield 'a fraction' => ['7.5'];
        yield 'words' => ['thirty'];
        yield 'off in capitals' => ['OFF'];
        yield 'empty' => [''];
        yield 'a list' => [['30']];
    }

    #[DataProvider('invalidValues')]
    public function test_an_invalid_idle_limit_is_refused_on_value(mixed $value): void
    {
        $client = static::createClient();
        self::loginWithRoles($client, ['ROLE_USER_ADMIN', 'ROLE_CMS_ADMIN']);

        self::requestJsonLd($client, 'POST', '/_/site_config_parameters', ['key' => IdleTimeout::SITE_CONFIG_KEY, 'value' => $value]);

        self::assertResponseStatusCodeSame(422);
        self::assertSame(['value'], array_column($client->getResponse()->toArray(false)['violations'], 'propertyPath'));
        self::assertNull(static::getEntityManager()->find(SiteConfigParameter::class, IdleTimeout::SITE_CONFIG_KEY));
    }

    public function test_a_content_admin_cannot_create_the_admins_idle_limit(): void
    {
        $client = static::createClient();
        self::loginWithRoles($client, ['ROLE_CMS_ADMIN']);

        self::requestJsonLd($client, 'POST', '/_/site_config_parameters', ['key' => IdleTimeout::SITE_CONFIG_KEY, 'value' => '1440']);

        self::assertResponseStatusCodeSame(403);
        self::assertNull(static::getEntityManager()->find(SiteConfigParameter::class, IdleTimeout::SITE_CONFIG_KEY));
    }

    /**
     * @return iterable<string, array{string, ?array<string, string>}>
     */
    public static function contentAdminChanges(): iterable
    {
        yield 'a patch' => ['PATCH', ['value' => '1440']];
        yield 'a put' => ['PUT', ['key' => IdleTimeout::SITE_CONFIG_KEY, 'value' => '1440']];
        yield 'a delete' => ['DELETE', null];
    }

    #[DataProvider('contentAdminChanges')]
    public function test_a_content_admin_cannot_change_the_admins_idle_limit(string $method, ?array $body): void
    {
        $client = static::createClient();
        static::persistAndFlush((new SiteConfigParameter())->setKey(IdleTimeout::SITE_CONFIG_KEY)->setValue('10'));
        self::loginWithRoles($client, ['ROLE_CMS_ADMIN']);

        self::requestJsonLd($client, $method, self::IRI, $body);

        self::assertResponseStatusCodeSame(403);
        static::getEntityManager()->clear();
        self::assertSame('10', static::getEntityManager()->find(SiteConfigParameter::class, IdleTimeout::SITE_CONFIG_KEY)?->getValue());
    }

    public function test_a_content_admin_cannot_rename_another_parameter_to_the_admins_idle_limit(): void
    {
        $client = static::createClient();
        static::persistAndFlush((new SiteConfigParameter())->setKey('siteName')->setValue('Example'));
        self::loginWithRoles($client, ['ROLE_CMS_ADMIN']);

        self::requestJsonLd($client, 'PATCH', '/_/site_config_parameters/siteName', ['key' => IdleTimeout::SITE_CONFIG_KEY, 'value' => '1440']);

        self::assertNull(static::getEntityManager()->find(SiteConfigParameter::class, IdleTimeout::SITE_CONFIG_KEY));
    }

    public function test_a_content_admin_still_writes_other_site_config(): void
    {
        $client = static::createClient();
        self::loginWithRoles($client, ['ROLE_CMS_ADMIN']);

        self::requestJsonLd($client, 'POST', '/_/site_config_parameters', ['key' => 'siteName', 'value' => 'Example']);

        self::assertResponseStatusCodeSame(201);
    }

    /**
     * @return iterable<string, array{string, ?array<string, null>, int}>
     */
    public static function clearings(): iterable
    {
        yield 'a delete' => ['DELETE', null, 204];
        yield 'a patch to null' => ['PATCH', ['value' => null], 200];
    }

    #[DataProvider('clearings')]
    public function test_a_user_admin_clears_the_admins_idle_limit_back_to_the_configured_default(string $method, ?array $body, int $status): void
    {
        $client = static::createClient();
        static::persistAndFlush((new SiteConfigParameter())->setKey(IdleTimeout::SITE_CONFIG_KEY)->setValue('10'));
        self::loginWithRoles($client, ['ROLE_USER_ADMIN', 'ROLE_CMS_ADMIN']);
        self::assertSame(10, self::requestJsonLd($client, 'GET', '/me')->toArray()['defaultIdleTimeoutMinutes']);

        self::requestJsonLd($client, $method, self::IRI, $body);

        self::assertResponseStatusCodeSame($status);
        self::assertSame(IdleTimeout::DEFAULT_MINUTES, self::requestJsonLd($client, 'GET', '/me')->toArray()['defaultIdleTimeoutMinutes']);
    }

    public function test_the_admins_idle_limit_is_published_only_privately(): void
    {
        $client = static::createClient();
        self::loginWithRoles($client, ['ROLE_USER_ADMIN', 'ROLE_CMS_ADMIN']);
        HubStub::clearPublished();

        self::requestJsonLd($client, 'POST', '/_/site_config_parameters', ['key' => IdleTimeout::SITE_CONFIG_KEY, 'value' => '60']);

        self::assertResponseStatusCodeSame(201);
        $updates = self::mercureUpdatesFor(self::IRI);
        self::assertNotEmpty($updates);
        self::assertSame([true], array_values(array_unique(array_map(static fn (Update $update): bool => $update->isPrivate(), $updates))));
    }

    public function test_anonymous_callers_cannot_read_the_admins_idle_limit(): void
    {
        $client = static::createClient();
        static::persistAndFlush((new SiteConfigParameter())->setKey(IdleTimeout::SITE_CONFIG_KEY)->setValue('60'));

        self::requestJsonLd($client, 'GET', self::IRI);

        self::assertResponseStatusCodeSame(401);
    }
}
