<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Tests\Validator\HealthCheck;

use League\Flysystem\FilesystemOperator;
use PHPUnit\Framework\TestCase;
use Silverback\ApiComponentsBundle\Helper\HealthCheck\Uploadable\UploadableFile;
use Silverback\ApiComponentsBundle\Helper\Uploadable\UploadLimits;
use Silverback\ApiComponentsBundle\Validator\Constraints\UploadedFile;
use Silverback\ApiComponentsBundle\Validator\Constraints\UploadedImage;
use Silverback\ApiComponentsBundle\Validator\HealthCheck\SkippedConstraintValidator;
use Silverback\ApiComponentsBundle\Validator\HealthCheck\UploadableConstraintValidator;
use Silverback\ApiComponentsBundle\Validator\HealthCheck\UploadableConstraintValidatorFactory;
use Symfony\Component\Validator\Constraints\File;
use Symfony\Component\Validator\Constraints\Image;
use Symfony\Component\Validator\Constraints\NotBlank;
use Symfony\Component\Validator\Constraints\Regex;
use Symfony\Component\Validator\Constraints\Sequentially;
use Symfony\Component\Validator\Constraints\SequentiallyValidator;
use Symfony\Component\Validator\Constraints\When;
use Symfony\Component\Validator\Constraints\WhenValidator;
use Symfony\Component\Validator\ConstraintValidatorFactoryInterface;
use Symfony\Component\Validator\Validation;
use Symfony\Component\Validator\Validator\ValidatorInterface;

class UploadableConstraintValidatorFactoryTest extends TestCase
{
    public function test_file_and_image_constraints_share_the_stored_file_validator(): void
    {
        $factory = new UploadableConstraintValidatorFactory(self::limits());

        $validator = $factory->getInstance(new File());

        self::assertInstanceOf(UploadableConstraintValidator::class, $validator);
        self::assertSame($validator, $factory->getInstance(new Image()));
    }

    public function test_the_stored_file_validator_is_given_the_configured_pixel_limit(): void
    {
        $file = new UploadableFile($this->createStub(FilesystemOperator::class), 'a.png', ['mimeType' => 'image/png', 'fileSize' => 10, 'width' => 500, 'height' => 715]);

        self::assertCount(1, $this->validator(new UploadableConstraintValidatorFactory(new UploadLimits(357499, null, [])))->validate($file, new UploadedImage()));
        self::assertCount(0, $this->validator(new UploadableConstraintValidatorFactory(new UploadLimits(null, null, [])))->validate($file, new UploadedImage(maxPixels: null)));
        self::assertCount(0, $this->validator(new UploadableConstraintValidatorFactory(self::limits()))->validate($file, new UploadedImage()));
        self::assertCount(1, $this->validator(new UploadableConstraintValidatorFactory(self::limits()))->validate($file, new UploadedImage(maxPixels: 357499)));
    }

    public function test_the_stored_file_validator_is_given_the_configured_size_limit_and_profiles(): void
    {
        $file = new UploadableFile($this->createStub(FilesystemOperator::class), 'a.png', ['mimeType' => 'image/png', 'fileSize' => 10, 'width' => 1, 'height' => 1]);
        $factory = new UploadableConstraintValidatorFactory(new UploadLimits(UploadedImage::DEFAULT_MAX_PIXELS, 9, ['tiny' => ['max_size' => 9]]));

        self::assertCount(1, $this->validator($factory)->validate($file, new UploadedImage()));
        self::assertCount(1, $this->validator($factory)->validate($file, new UploadedFile(profile: 'tiny')));
        self::assertSame($factory->getInstance(new File()), $factory->getInstance(new UploadedFile()));
        self::assertCount(0, $this->validator(new UploadableConstraintValidatorFactory(self::limits()))->validate($file, new UploadedImage()));
    }

    public function test_composites_are_validated_by_symfonys_own_validators_by_default(): void
    {
        $factory = new UploadableConstraintValidatorFactory(self::limits());

        self::assertInstanceOf(WhenValidator::class, $factory->getInstance(new When(expression: 'true', constraints: [new File()])));
        self::assertInstanceOf(SequentiallyValidator::class, $factory->getInstance(new Sequentially([new File()])));
    }

    public function test_composites_are_validated_by_the_given_factory(): void
    {
        $when = new When(expression: 'true', constraints: [new File()]);
        $whenValidator = new WhenValidator();
        $composites = $this->createMock(ConstraintValidatorFactoryInterface::class);
        $composites->expects(self::once())->method('getInstance')->with($when)->willReturn($whenValidator);

        self::assertSame($whenValidator, (new UploadableConstraintValidatorFactory(self::limits(), $composites))->getInstance($when));
    }

    public function test_every_other_constraint_is_skipped_by_one_shared_validator(): void
    {
        $factory = new UploadableConstraintValidatorFactory(self::limits());

        $validator = $factory->getInstance(new NotBlank());

        self::assertInstanceOf(SkippedConstraintValidator::class, $validator);
        self::assertSame($validator, $factory->getInstance(new Regex('/a/')));
    }

    private static function limits(): UploadLimits
    {
        return new UploadLimits(UploadedImage::DEFAULT_MAX_PIXELS, null, []);
    }

    private function validator(UploadableConstraintValidatorFactory $factory): ValidatorInterface
    {
        return Validation::createValidatorBuilder()->setConstraintValidatorFactory($factory)->getValidator();
    }
}
