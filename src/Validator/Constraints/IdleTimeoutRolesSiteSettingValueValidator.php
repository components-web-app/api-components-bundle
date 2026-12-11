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
use Silverback\ApiComponentsBundle\Security\Session\IdleTimeout;
use Silverback\ApiComponentsBundle\Security\Session\IdleTimeoutSiteSetting;
use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\ConstraintValidator;
use Symfony\Component\Validator\Exception\UnexpectedTypeException;

final class IdleTimeoutRolesSiteSettingValueValidator extends ConstraintValidator
{
    public function validate(mixed $parameter, Constraint $constraint): void
    {
        if (!$constraint instanceof IdleTimeoutRolesSiteSettingValue) {
            throw new UnexpectedTypeException($constraint, IdleTimeoutRolesSiteSettingValue::class);
        }
        if (!$parameter instanceof SiteConfigParameter) {
            throw new UnexpectedTypeException($parameter, SiteConfigParameter::class);
        }
        $value = $parameter->getValue();
        if (IdleTimeout::SITE_CONFIG_ROLES_KEY !== $parameter->getKey() || null === $value || null !== IdleTimeoutSiteSetting::parseRoles($value)) {
            return;
        }

        $this->context->buildViolation($constraint->message)
            ->setParameter('{{ roles }}', implode(', ', IdleTimeout::SITE_CONFIG_ROLES))
            ->atPath('value')
            ->addViolation();
    }
}
