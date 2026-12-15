<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Validator\Constraints;

use Silverback\ApiComponentsBundle\Entity\Core\SiteConfigParameter;
use Silverback\ApiComponentsBundle\Helper\TwoFactor\TwoFactorSetupSkip;
use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\ConstraintValidator;
use Symfony\Component\Validator\Exception\UnexpectedTypeException;

final class TwoFactorSetupSkipSiteSettingValueValidator extends ConstraintValidator
{
    public function validate(mixed $parameter, Constraint $constraint): void
    {
        if (!$constraint instanceof TwoFactorSetupSkipSiteSettingValue) {
            throw new UnexpectedTypeException($constraint, TwoFactorSetupSkipSiteSettingValue::class);
        }
        if (!$parameter instanceof SiteConfigParameter) {
            throw new UnexpectedTypeException($parameter, SiteConfigParameter::class);
        }
        $value = $parameter->getValue();
        if (TwoFactorSetupSkip::SITE_CONFIG_KEY !== $parameter->getKey() || null === $value || null !== TwoFactorSetupSkip::parse($value)) {
            return;
        }

        $this->context->buildViolation($constraint->message)
            ->setParameter('{{ max }}', (string) TwoFactorSetupSkip::MAX_SITE_CONFIG_DAYS)
            ->atPath('value')
            ->addViolation();
    }
}
