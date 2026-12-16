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

use Cwa\ApiBundle\Form\AbstractType;
use Cwa\ApiBundle\Form\FormTypeInterface;
use Symfony\Component\Validator\Constraint;

/**
 * @author Daniel West <daniel@silverback.is>
 *
 * @Annotation
 */
class FormTypeClass extends Constraint
{
    public string $message;

    public function __construct(
        ?string $message = null,
        ?array $groups = null,
        mixed $payload = null,
    ) {
        $conditionsStr = vsprintf(
            'It should extend %s, implement %s or tagged %s',
            [
                AbstractType::class,
                FormTypeInterface::class,
                'cwa_api.form_type',
            ]
        );
        $this->message = $message ?? 'The string "{{ string }}" does not refer to a class configured correctly as a form type. ' . $conditionsStr;

        parent::__construct([], $groups, $payload);
    }
}
