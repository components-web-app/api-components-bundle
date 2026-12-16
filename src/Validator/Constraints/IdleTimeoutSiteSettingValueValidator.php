<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Cwa\ApiBundle\Validator\Constraints;

use Cwa\ApiBundle\Entity\Core\SiteConfigParameter;
use Cwa\ApiBundle\Helper\Session\IdleTimeout;
use Cwa\ApiBundle\Helper\Session\IdleTimeoutSiteSetting;
use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\ConstraintValidator;
use Symfony\Component\Validator\Exception\UnexpectedTypeException;

final class IdleTimeoutSiteSettingValueValidator extends ConstraintValidator
{
    public function validate(mixed $parameter, Constraint $constraint): void
    {
        if (!$constraint instanceof IdleTimeoutSiteSettingValue) {
            throw new UnexpectedTypeException($constraint, IdleTimeoutSiteSettingValue::class);
        }
        if (!$parameter instanceof SiteConfigParameter) {
            throw new UnexpectedTypeException($parameter, SiteConfigParameter::class);
        }
        $value = $parameter->getValue();
        if (IdleTimeout::SITE_CONFIG_KEY !== $parameter->getKey() || null === $value || null !== IdleTimeoutSiteSetting::parse($value)) {
            return;
        }

        $this->context->buildViolation($constraint->message)
            ->setParameter('{{ min }}', (string) IdleTimeout::MIN_MINUTES)
            ->setParameter('{{ max }}', (string) IdleTimeout::MAX_MINUTES)
            ->atPath('value')
            ->addViolation();
    }
}
