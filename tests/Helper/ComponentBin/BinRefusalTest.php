<?php

/*
 * This file is part of the CWA API Bundle
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Cwa\ApiBundle\Tests\Helper\ComponentBin;

use Cwa\ApiBundle\Helper\ComponentBin\BinRefusal;
use Cwa\ApiBundle\Validator\Constraints\ComponentPosition;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Validator\ConstraintViolation;
use Symfony\Component\Validator\ConstraintViolationList;

final class BinRefusalTest extends TestCase
{
    /**
     * @return iterable<string, array{list<string>, string, string}>
     */
    public static function provideViolations(): iterable
    {
        $constraint = new ComponentPosition();
        yield 'inside itself' => [[$constraint->cycleMessage], 'inside_itself', $constraint->cycleMessage];
        yield 'a type not allowed' => [[$constraint->message], 'component_not_allowed', $constraint->message];
        yield 'a type that must be named' => [[$constraint->restrictedMessage], 'component_not_allowed', $constraint->restrictedMessage];
        yield 'a ui not allowed' => [[$constraint->uiMessage], 'ui_not_allowed', $constraint->uiMessage];
        yield 'a style not allowed' => [[$constraint->stylesMessage], 'ui_not_allowed', $constraint->stylesMessage];
        yield 'a full group' => [[$constraint->fullMessage], 'group_full', $constraint->fullMessage];
        yield 'what waiting cannot fix before what it can' => [[$constraint->fullMessage, $constraint->uiMessage, $constraint->message], 'component_not_allowed', $constraint->message];
    }

    /**
     * @param list<string> $templates
     */
    #[DataProvider('provideViolations')]
    public function test_a_violation_is_a_409_with_its_reason_and_message(array $templates, string $reason, string $template): void
    {
        $exception = BinRefusal::of(new ConstraintViolationList(array_map(self::violation(...), $templates)));

        self::assertSame([409, $reason, 'shown: ' . $template], [$exception?->getStatusCode(), $exception?->reason, $exception?->getMessage()]);
    }

    public function test_any_other_violation_has_no_reason(): void
    {
        self::assertNull(BinRefusal::of(new ConstraintViolationList([self::violation('Something else.')])));
        self::assertNull(BinRefusal::of(new ConstraintViolationList()));
    }

    private static function violation(string $template): ConstraintViolation
    {
        return new ConstraintViolation('shown: ' . $template, $template, [], null, 'componentGroup', null);
    }
}
