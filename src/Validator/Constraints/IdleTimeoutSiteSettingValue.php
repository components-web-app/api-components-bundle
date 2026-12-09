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

use Symfony\Component\Validator\Constraint;

#[\Attribute(\Attribute::TARGET_CLASS)]
final class IdleTimeoutSiteSettingValue extends Constraint
{
    public string $message = 'Enter a whole number of minutes from {{ min }} to {{ max }}, or "off".';

    public function getTargets(): string
    {
        return self::CLASS_CONSTRAINT;
    }
}
