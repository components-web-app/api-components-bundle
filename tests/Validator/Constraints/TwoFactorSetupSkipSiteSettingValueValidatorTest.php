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
use Silverback\ApiComponentsBundle\Helper\TwoFactor\TwoFactorSetupSkip;
use Silverback\ApiComponentsBundle\Validator\Constraints\TwoFactorSetupSkipSiteSettingValue;
use Silverback\ApiComponentsBundle\Validator\Constraints\TwoFactorSetupSkipSiteSettingValueValidator;
use Symfony\Component\Validator\Constraints\NotBlank;
use Symfony\Component\Validator\ConstraintValidatorInterface;
use Symfony\Component\Validator\Exception\UnexpectedTypeException;
use Symfony\Component\Validator\Test\ConstraintValidatorTestCase;

final class TwoFactorSetupSkipSiteSettingValueValidatorTest extends ConstraintValidatorTestCase
{
    protected function createValidator(): ConstraintValidatorInterface
    {
        return new TwoFactorSetupSkipSiteSettingValueValidator();
    }

    /**
     * @return iterable<string, array{?string, array<mixed>|string|null}>
     */
    public static function validParameters(): iterable
    {
        yield 'no skip' => [TwoFactorSetupSkip::SITE_CONFIG_KEY, '0'];
        yield 'a year' => [TwoFactorSetupSkip::SITE_CONFIG_KEY, '365'];
        yield 'never' => [TwoFactorSetupSkip::SITE_CONFIG_KEY, 'never'];
        yield 'unset' => [TwoFactorSetupSkip::SITE_CONFIG_KEY, null];
        yield 'another key with any value' => ['siteName', 'thirty'];
        yield 'no key' => [null, 'thirty'];
    }

    /**
     * @param array<mixed>|string|null $value
     */
    #[DataProvider('validParameters')]
    public function test_only_the_skip_setting_is_checked_and_a_valid_one_passes(?string $key, array|string|null $value): void
    {
        $parameter = (new SiteConfigParameter())->setValue($value);
        null !== $key && $parameter->setKey($key);

        $this->validator->validate($parameter, new TwoFactorSetupSkipSiteSettingValue());

        $this->assertNoViolation();
    }

    /**
     * @return iterable<string, array{array<mixed>|string}>
     */
    public static function invalidValues(): iterable
    {
        yield 'off' => ['off'];
        yield 'more than a year' => ['366'];
        yield 'words' => ['thirty'];
        yield 'empty' => [''];
        yield 'a list' => [['30']];
    }

    /**
     * @param array<mixed>|string $value
     */
    #[DataProvider('invalidValues')]
    public function test_an_invalid_skip_setting_is_a_violation_on_value(array|string $value): void
    {
        $this->validator->validate((new SiteConfigParameter())->setKey(TwoFactorSetupSkip::SITE_CONFIG_KEY)->setValue($value), new TwoFactorSetupSkipSiteSettingValue());

        $this->buildViolation('Enter a whole number of days from 0 to {{ max }}, or "never".')
            ->setParameter('{{ max }}', '365')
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

        $this->validator->validate('30', new TwoFactorSetupSkipSiteSettingValue());
    }
}
