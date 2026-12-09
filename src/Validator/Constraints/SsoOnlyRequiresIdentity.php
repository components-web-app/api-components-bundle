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
class SsoOnlyRequiresIdentity extends Constraint
{
    public const string CODE = 'a5d1e7a2-0f43-4e0c-9a3b-6f6c6a7b2d11';

    public string $message = 'Link a sign-in provider to this account before making it sign in only with one.';

    public function getTargets(): string|array
    {
        return self::CLASS_CONSTRAINT;
    }
}
