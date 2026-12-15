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
use Silverback\ApiComponentsBundle\Helper\TwoFactor\TwoFactorSetupSkip;
use Silverback\ApiComponentsBundle\Tests\Functional\FunctionalTestCase;
use Silverback\ApiComponentsBundle\Tests\Functional\Trait\ApiRequestTrait;
use Silverback\ApiComponentsBundle\Tests\Functional\Trait\AuthenticationTrait;
use Silverback\ApiComponentsBundle\Tests\Functional\Trait\ResourceTrait;

final class TwoFactorSetupSkipSettingTest extends FunctionalTestCase
{
    use ApiRequestTrait;
    use AuthenticationTrait;
    use ResourceTrait;

    private const string IRI = '/_/site_config_parameters/' . TwoFactorSetupSkip::SITE_CONFIG_KEY;

    /**
     * @return iterable<string, array{string}>
     */
    public static function validValues(): iterable
    {
        yield 'no skip' => ['0'];
        yield 'a week' => ['7'];
        yield 'a year' => ['365'];
        yield 'never' => ['never'];
    }

    #[DataProvider('validValues')]
    public function test_a_user_admin_sets_how_long_setting_up_two_factor_may_be_skipped(string $value): void
    {
        $client = static::createClient();
        self::loginWithRoles($client, ['ROLE_USER_ADMIN', 'ROLE_CMS_ADMIN']);

        self::requestJsonLd($client, 'POST', '/_/site_config_parameters', ['key' => TwoFactorSetupSkip::SITE_CONFIG_KEY, 'value' => $value]);

        self::assertResponseStatusCodeSame(201);
        self::assertSame($value, static::getEntityManager()->find(SiteConfigParameter::class, TwoFactorSetupSkip::SITE_CONFIG_KEY)?->getValue());
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function invalidValues(): iterable
    {
        yield 'more than a year' => ['366'];
        yield 'negative' => ['-1'];
        yield 'a fraction' => ['7.5'];
        yield 'off' => ['off'];
        yield 'never in capitals' => ['NEVER'];
        yield 'empty' => [''];
        yield 'a list' => [['7']];
    }

    #[DataProvider('invalidValues')]
    public function test_an_invalid_skip_length_is_refused_on_value(mixed $value): void
    {
        $client = static::createClient();
        self::loginAsSuperAdmin($client);

        self::requestJsonLd($client, 'POST', '/_/site_config_parameters', ['key' => TwoFactorSetupSkip::SITE_CONFIG_KEY, 'value' => $value]);

        self::assertResponseStatusCodeSame(422);
        self::assertSame(['value'], array_column($client->getResponse()->toArray(false)['violations'], 'propertyPath'));
        self::assertNull(static::getEntityManager()->find(SiteConfigParameter::class, TwoFactorSetupSkip::SITE_CONFIG_KEY));
    }

    public function test_a_content_admin_cannot_create_the_skip_length(): void
    {
        $client = static::createClient();
        self::loginWithRoles($client, ['ROLE_CMS_ADMIN']);

        self::requestJsonLd($client, 'POST', '/_/site_config_parameters', ['key' => TwoFactorSetupSkip::SITE_CONFIG_KEY, 'value' => '365']);

        self::assertResponseStatusCodeSame(403);
        self::assertNull(static::getEntityManager()->find(SiteConfigParameter::class, TwoFactorSetupSkip::SITE_CONFIG_KEY));
    }

    /**
     * @return iterable<string, array{string, ?array<string, string>}>
     */
    public static function adminChanges(): iterable
    {
        yield 'a patch' => ['PATCH', ['value' => 'never']];
        yield 'a put' => ['PUT', ['key' => TwoFactorSetupSkip::SITE_CONFIG_KEY, 'value' => 'never']];
        yield 'a delete' => ['DELETE', null];
    }

    #[DataProvider('adminChanges')]
    public function test_an_admin_who_is_not_a_user_admin_cannot_change_the_skip_length(string $method, ?array $body): void
    {
        $client = static::createClient();
        static::persistAndFlush((new SiteConfigParameter())->setKey(TwoFactorSetupSkip::SITE_CONFIG_KEY)->setValue('0'));
        self::loginWithRoles($client, ['ROLE_ADMIN']);

        self::requestJsonLd($client, $method, self::IRI, $body);

        self::assertResponseStatusCodeSame(403);
        static::getEntityManager()->clear();
        self::assertSame('0', static::getEntityManager()->find(SiteConfigParameter::class, TwoFactorSetupSkip::SITE_CONFIG_KEY)?->getValue());
    }
}
