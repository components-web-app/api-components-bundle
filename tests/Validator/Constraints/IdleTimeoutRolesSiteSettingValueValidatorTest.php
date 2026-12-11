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

use PHPUnit\Framework\Attributes\DataProvider;
use Silverback\ApiComponentsBundle\Entity\Core\SiteConfigParameter;
use Silverback\ApiComponentsBundle\Security\Session\IdleTimeout;
use Silverback\ApiComponentsBundle\Validator\Constraints\IdleTimeoutRolesSiteSettingValue;
use Silverback\ApiComponentsBundle\Validator\Constraints\IdleTimeoutRolesSiteSettingValueValidator;
use Symfony\Component\Validator\Constraints\NotBlank;
use Symfony\Component\Validator\ConstraintValidatorInterface;
use Symfony\Component\Validator\Exception\UnexpectedTypeException;
use Symfony\Component\Validator\Test\ConstraintValidatorTestCase;

final class IdleTimeoutRolesSiteSettingValueValidatorTest extends ConstraintValidatorTestCase
{
    protected function createValidator(): ConstraintValidatorInterface
    {
        return new IdleTimeoutRolesSiteSettingValueValidator();
    }

    /**
     * @return iterable<string, array{?string, array<mixed>|string|null}>
     */
    public static function validParameters(): iterable
    {
        yield 'everyone signed in' => [IdleTimeout::SITE_CONFIG_ROLES_KEY, 'ROLE_USER'];
        yield 'every allowed role' => [IdleTimeout::SITE_CONFIG_ROLES_KEY, 'ROLE_USER,ROLE_CMS_EDITOR,ROLE_CMS_ADMIN,ROLE_USER_ADMIN,ROLE_ADMIN,ROLE_SUPER_ADMIN'];
        yield 'spaces around items' => [IdleTimeout::SITE_CONFIG_ROLES_KEY, ' ROLE_CMS_ADMIN , ROLE_USER_ADMIN '];
        yield 'a duplicate' => [IdleTimeout::SITE_CONFIG_ROLES_KEY, 'ROLE_SUPER_ADMIN,ROLE_SUPER_ADMIN'];
        yield 'unset' => [IdleTimeout::SITE_CONFIG_ROLES_KEY, null];
        yield 'another key with any value' => ['siteName', 'ROLE_OTHER'];
        yield 'no key' => [null, 'ROLE_OTHER'];
    }

    /**
     * @param array<mixed>|string|null $value
     */
    #[DataProvider('validParameters')]
    public function test_only_the_idle_roles_setting_is_checked_and_a_valid_one_passes(?string $key, array|string|null $value): void
    {
        $parameter = (new SiteConfigParameter())->setValue($value);
        null !== $key && $parameter->setKey($key);

        $this->validator->validate($parameter, new IdleTimeoutRolesSiteSettingValue());

        $this->assertNoViolation();
    }

    /**
     * @return iterable<string, array{array<mixed>|string}>
     */
    public static function invalidValues(): iterable
    {
        yield 'an unknown role' => ['ROLE_CMS_ADMIN,ROLE_OTHER'];
        yield 'a role in lower case' => ['role_user'];
        yield 'empty' => [''];
        yield 'only spaces' => ['  '];
        yield 'an empty item' => ['ROLE_CMS_ADMIN,,ROLE_USER_ADMIN'];
        yield 'a trailing comma' => ['ROLE_CMS_ADMIN,'];
        yield 'a list' => [['ROLE_USER']];
    }

    /**
     * @param array<mixed>|string $value
     */
    #[DataProvider('invalidValues')]
    public function test_an_invalid_idle_roles_setting_is_a_violation_on_value(array|string $value): void
    {
        $this->validator->validate((new SiteConfigParameter())->setKey(IdleTimeout::SITE_CONFIG_ROLES_KEY)->setValue($value), new IdleTimeoutRolesSiteSettingValue());

        $this->buildViolation('Enter a comma-separated list of roles from: {{ roles }}.')
            ->setParameter('{{ roles }}', 'ROLE_USER, ROLE_CMS_EDITOR, ROLE_CMS_ADMIN, ROLE_USER_ADMIN, ROLE_ADMIN, ROLE_SUPER_ADMIN')
            ->atPath('property.path.value')
            ->assertRaised();
    }

    public function test_another_constraint_is_refused(): void
    {
        $this->expectException(UnexpectedTypeException::class);

        $this->validator->validate(new SiteConfigParameter(), new NotBlank());
    }

    public function test_another_value_is_refused(): void
    {
        $this->expectException(UnexpectedTypeException::class);

        $this->validator->validate('ROLE_USER', new IdleTimeoutRolesSiteSettingValue());
    }
}
