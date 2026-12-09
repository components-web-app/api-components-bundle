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
final class AllowedIdleTimeout extends Constraint
{
    public string $message = 'Choose {{ limit }} minutes or fewer. Only a user admin can give you a longer limit.';

    public function getTargets(): string
    {
        return self::CLASS_CONSTRAINT;
    }
}
