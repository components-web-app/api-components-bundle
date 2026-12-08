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

/**
 * @author Daniel West <daniel@silverback.is>
 */
#[\Attribute(\Attribute::TARGET_CLASS)]
class UniqueUserIdentifiers extends Constraint
{
    public string $usernameMessage = 'Sorry, that user already exists in the database.';
    public string $emailAddressMessage = 'Sorry, that email address already exists in the database.';
    public string $newEmailAddressMessage = 'Someone else is already registered with that email address.';

    public function getTargets(): string|array
    {
        return self::CLASS_CONSTRAINT;
    }
}
