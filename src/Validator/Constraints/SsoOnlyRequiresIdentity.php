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
    public const string ADMIN_CODE = 'c3f86b1d-52a7-4e19-8d0b-7e4a9c2f5b63';
    public const string ADMIN_MESSAGE = 'This user signs in only with a provider linked automatically, so as an admin they could not sign in. Have them link a provider while signed in, or turn off sign-in only with a provider and reset their password first.';

    public string $message = 'Link a sign-in provider to this account before making it sign in only with one.';

    public function getTargets(): string|array
    {
        return self::CLASS_CONSTRAINT;
    }
}
