<?php

/*
 * This file is part of the CWA API Bundle
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Cwa\ApiBundle\Helper\ComponentBin;

use Cwa\ApiBundle\Exception\ComponentBinException;
use Cwa\ApiBundle\Validator\Constraints\ComponentPosition as ComponentPositionConstraint;
use Symfony\Component\Validator\ConstraintViolationListInterface;

final class BinRefusal
{
    public const string ALREADY_BINNED = 'already_binned';
    public const string NOT_BINNED = 'not_binned';
    public const string DYNAMIC_POSITION = 'dynamic_position';
    public const string EMPTY_POSITION = 'empty_position';
    public const string COMPONENT_GONE = 'component_gone';
    public const string GROUP_GONE = 'group_gone';
    public const string INSIDE_ITSELF = 'inside_itself';
    public const string COMPONENT_NOT_ALLOWED = 'component_not_allowed';
    public const string UI_NOT_ALLOWED = 'ui_not_allowed';
    public const string GROUP_FULL = 'group_full';

    public static function of(ConstraintViolationListInterface $violations): ?ComponentBinException
    {
        $messages = [];
        foreach ($violations as $violation) {
            $messages[$violation->getMessageTemplate()] ??= (string) $violation->getMessage();
        }
        $constraint = new ComponentPositionConstraint();
        $reasons = [
            $constraint->cycleMessage => self::INSIDE_ITSELF,
            $constraint->message => self::COMPONENT_NOT_ALLOWED,
            $constraint->restrictedMessage => self::COMPONENT_NOT_ALLOWED,
            $constraint->uiMessage => self::UI_NOT_ALLOWED,
            $constraint->stylesMessage => self::UI_NOT_ALLOWED,
            $constraint->fullMessage => self::GROUP_FULL,
        ];
        foreach ($reasons as $template => $reason) {
            if (isset($messages[$template])) {
                return new ComponentBinException(409, $reason, $messages[$template]);
            }
        }

        return null;
    }
}
