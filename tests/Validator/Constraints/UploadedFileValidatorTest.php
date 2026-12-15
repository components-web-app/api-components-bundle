<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Tests\Validator\Constraints;

use PHPUnit\Framework\TestCase;
use Silverback\ApiComponentsBundle\Exception\UnknownUploadProfileException;
use Silverback\ApiComponentsBundle\Helper\Uploadable\UploadLimits;
use Silverback\ApiComponentsBundle\Validator\Constraints\UploadedFile;
use Silverback\ApiComponentsBundle\Validator\Constraints\UploadedFileValidator;
use Symfony\Component\HttpFoundation\File\File as FileObject;
use Symfony\Component\Validator\Constraints\File;
use Symfony\Component\Validator\Constraints\NotBlank;
use Symfony\Component\Validator\ConstraintValidatorFactory;
use Symfony\Component\Validator\Exception\UnexpectedTypeException;
use Symfony\Component\Validator\Validation;

class UploadedFileValidatorTest extends TestCase
{
    private const string ASSETS = __DIR__ . '/../../Functional/assets/files/';

    private const string TXT_NOT_PDF = 'The mime type of the file is invalid ("text/plain"). Allowed mime types are "application/pdf".';

    public function test_with_no_profile_it_is_a_plain_file_check(): void
    {
        self::assertSame([], $this->validate('test_file.txt', new UploadedFile()));
        self::assertSame([[File::TOO_LARGE_ERROR, 'The file is too large (14 bytes). Allowed maximum size is 13 bytes.']], $this->validate('test_file.txt', new UploadedFile(maxSize: 13)));
        self::assertSame([[File::INVALID_MIME_TYPE_ERROR, self::TXT_NOT_PDF]], $this->validate('test_file.txt', new UploadedFile(mimeTypes: ['application/pdf'])));
    }

    public function test_a_profiles_size_and_types_apply(): void
    {
        self::assertSame([[File::TOO_LARGE_ERROR, 'The file is too large (14 bytes). Allowed maximum size is 13 bytes.']], $this->validate('test_file.txt', new UploadedFile(profile: 'small')));
        self::assertSame([[File::INVALID_MIME_TYPE_ERROR, self::TXT_NOT_PDF]], $this->validate('test_file.txt', new UploadedFile(profile: 'pdf')));
        self::assertSame([], $this->validate('test_file.pdf', new UploadedFile(profile: 'pdf')));
        self::assertSame([], $this->validate('test_file.txt', new UploadedFile(profile: 'anything')));
    }

    public function test_a_profiles_size_follows_its_own_units(): void
    {
        self::assertSame([[File::TOO_LARGE_ERROR, 'The file is too large (11.68 kB). Allowed maximum size is 10 kB.']], $this->validate('test_file.docx', new UploadedFile(profile: 'ten_kilobytes')));
        self::assertSame([[File::TOO_LARGE_ERROR, 'The file is too large (11.41 KiB). Allowed maximum size is 10 KiB.']], $this->validate('test_file.docx', new UploadedFile(profile: 'ten_kibibytes')));
        self::assertSame([[File::TOO_LARGE_ERROR, 'The file is too large (11.68 kB). Allowed maximum size is 10.24 kB.']], $this->validate('test_file.docx', new UploadedFile(profile: 'ten_kibibytes', binaryFormat: false)));
    }

    public function test_each_option_the_field_sets_wins_over_its_profile(): void
    {
        self::assertSame([], $this->validate('test_file.txt', new UploadedFile(profile: 'small', maxSize: 14)));
        self::assertSame([], $this->validate('test_file.txt', new UploadedFile(profile: 'pdf', mimeTypes: ['text/plain'])));
        self::assertSame([], $this->validate('test_file.txt', new UploadedFile(profile: 'pdf', mimeTypes: 'text/*')));
        self::assertSame([[File::INVALID_MIME_TYPE_ERROR, self::TXT_NOT_PDF]], $this->validate('test_file.txt', new UploadedFile(profile: 'small', maxSize: 14, mimeTypes: ['application/pdf'])));
        self::assertSame([[File::TOO_LARGE_ERROR, 'The file is too large (14 bytes). Allowed maximum size is 13 bytes.']], $this->validate('test_file.txt', new UploadedFile(profile: 'pdf', maxSize: 13, mimeTypes: ['text/plain'])));
    }

    public function test_an_unknown_profile_fails_loudly_whatever_the_value(): void
    {
        try {
            $this->validate('test_file.txt', new UploadedFile(profile: 'missing'));
            self::fail('An unknown profile was skipped.');
        } catch (UnknownUploadProfileException $exception) {
            self::assertStringContainsString('"missing"', $exception->getMessage());
        }
        $this->expectException(UnknownUploadProfileException::class);
        $this->validator()->validate(null, new UploadedFile(profile: 'missing'));
    }

    public function test_the_constraint_is_not_changed_by_validating(): void
    {
        $constraint = new UploadedFile(profile: 'small');
        $this->validate('test_file.txt', $constraint);

        self::assertSame('small', $constraint->profile);
        self::assertNull($constraint->maxSize);
        self::assertNull($constraint->binaryFormat);
        self::assertSame([], $constraint->mimeTypes);
    }

    public function test_with_no_profile_the_constraint_itself_is_checked(): void
    {
        $constraint = new UploadedFile(maxSize: 13);

        self::assertSame($constraint, $constraint->forLimits(new UploadLimits(null, null, [])));
    }

    public function test_no_file_is_valid(): void
    {
        self::assertCount(0, $this->validator()->validate(null, new UploadedFile(profile: 'small')));
    }

    public function test_only_an_uploaded_file_constraint_is_validated(): void
    {
        $this->expectException(UnexpectedTypeException::class);
        (new UploadedFileValidator(new UploadLimits(null, null, [])))->validate(new FileObject(self::ASSETS . 'test_file.txt'), new NotBlank());
    }

    /**
     * @return list<array{string|null, string}>
     */
    private function validate(string $asset, UploadedFile $constraint): array
    {
        $summary = [];
        foreach ($this->validator()->validate(new FileObject(self::ASSETS . $asset), $constraint) as $violation) {
            $summary[] = [$violation->getCode(), (string) $violation->getMessage()];
        }

        return $summary;
    }

    private function validator(): \Symfony\Component\Validator\Validator\ValidatorInterface
    {
        $profiles = new UploadLimits(null, null, [
            'small' => ['max_size' => 13],
            'pdf' => ['mime_types' => ['application/pdf']],
            'ten_kilobytes' => ['max_size' => '10k'],
            'ten_kibibytes' => ['max_size' => '10Ki'],
            'anything' => [],
        ]);

        return Validation::createValidatorBuilder()
            ->setConstraintValidatorFactory(new ConstraintValidatorFactory([UploadedFileValidator::class => new UploadedFileValidator($profiles)]))
            ->getValidator();
    }
}
