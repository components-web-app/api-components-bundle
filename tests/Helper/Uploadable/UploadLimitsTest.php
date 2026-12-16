<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Tests\Helper\Uploadable;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Silverback\ApiComponentsBundle\Exception\ExceptionInterface;
use Silverback\ApiComponentsBundle\Exception\UnknownUploadProfileException;
use Silverback\ApiComponentsBundle\Helper\Uploadable\UploadLimits;

class UploadLimitsTest extends TestCase
{
    public function test_a_profile_is_given_with_every_option_and_an_unset_option_is_none(): void
    {
        $profiles = new UploadLimits(null, null, [
            'document' => ['max_size' => '10M', 'mime_types' => ['application/pdf']],
            'anything' => [],
        ]);

        self::assertSame(['max_size' => '10M', 'mime_types' => ['application/pdf']], $profiles->profile('document'));
        self::assertSame(['max_size' => null, 'mime_types' => []], $profiles->profile('anything'));
    }

    public function test_an_unknown_profile_is_a_logic_error_naming_it_never_the_bundles_invalid_argument(): void
    {
        $profiles = new UploadLimits(null, null, ['document' => []]);

        try {
            $profiles->profile('Document');
            self::fail('An unknown profile was given.');
        } catch (UnknownUploadProfileException $exception) {
            self::assertInstanceOf(\LogicException::class, $exception);
            self::assertInstanceOf(ExceptionInterface::class, $exception);
            self::assertSame('The upload profile "Document" is not configured. Add it under silverback_api_components.uploadable.profiles, or name a configured profile.', $exception->getMessage());
        }
        $this->expectException(UnknownUploadProfileException::class);
        (new UploadLimits(null, null, []))->profile('document');
    }

    /**
     * @return iterable<string, array{mixed, bool}>
     */
    public static function maxSizes(): iterable
    {
        yield 'bytes' => [1, true];
        yield 'bytes as a string' => ['100', true];
        yield 'kilobytes' => ['20k', true];
        yield 'mebibytes' => ['20Mi', true];
        yield 'gigabytes upper case' => ['2G', true];
        yield 'zero' => [0, false];
        yield 'zero as a string' => ['0', false];
        yield 'negative' => [-1, false];
        yield 'a unit alone' => ['M', false];
        yield 'an unknown unit' => ['20T', false];
        yield 'a decimal' => ['1.5M', false];
        yield 'empty' => ['', false];
        yield 'a float' => [1.5, false];
        yield 'a boolean' => [true, false];
        yield 'null' => [null, false];
    }

    #[DataProvider('maxSizes')]
    public function test_a_max_size_is_what_the_file_constraint_accepts_above_zero(mixed $value, bool $valid): void
    {
        self::assertSame($valid, UploadLimits::isMaxSize($value));
    }

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function names(): iterable
    {
        yield 'lower case' => ['document', true];
        yield 'digits and underscores' => ['hero_image_2', true];
        yield 'a single letter' => ['a', true];
        yield 'upper case' => ['Document', false];
        yield 'a leading digit' => ['2d', false];
        yield 'a leading underscore' => ['_doc', false];
        yield 'a dash' => ['hero-image', false];
        yield 'a trailing newline' => ["doc\n", false];
        yield 'empty' => ['', false];
    }

    #[DataProvider('names')]
    public function test_a_profile_name_is_lower_case_letters_digits_and_underscores_starting_with_a_letter(string $name, bool $valid): void
    {
        self::assertSame($valid, 1 === preg_match(UploadLimits::NAME_PATTERN, $name));
    }
}
