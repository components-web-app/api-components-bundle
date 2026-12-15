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

#[\Attribute(\Attribute::TARGET_PROPERTY | \Attribute::TARGET_METHOD)]
final class PasswordPolicy extends Constraint
{
    public const int MAX_LENGTH = 4096;
    public const int DEFAULT_MIN_LENGTH = 15;
    public const int LOWEST_MIN_LENGTH = 8;
    public const string TOO_SHORT_MESSAGE = 'Use at least {{ limit }} characters.';
    public const string TOO_LONG_MESSAGE = 'Your password cannot be over {{ limit }} characters';

    public function __construct(?array $groups = null, mixed $payload = null)
    {
        parent::__construct(null, $groups, $payload);
    }
}
