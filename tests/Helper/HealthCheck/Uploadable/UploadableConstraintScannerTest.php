<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Tests\Helper\HealthCheck\Uploadable;

use League\Flysystem\FilesystemOperator;
use PHPUnit\Framework\TestCase;
use Silverback\ApiComponentsBundle\Exception\UnknownUploadProfileException;
use Silverback\ApiComponentsBundle\Helper\HealthCheck\Uploadable\UploadableConstraintScanner;
use Silverback\ApiComponentsBundle\Helper\HealthCheck\Uploadable\UploadableFile;
use Silverback\ApiComponentsBundle\Helper\Uploadable\UploadLimits;
use Silverback\ApiComponentsBundle\Tests\Functional\TestBundle\Entity\DummyUploadable;
use Silverback\ApiComponentsBundle\Tests\Functional\TestBundle\Entity\DummyUploadableWithConstraints;
use Silverback\ApiComponentsBundle\Validator\Constraints\UploadedFile;
use Silverback\ApiComponentsBundle\Validator\Constraints\UploadedImage;
use Symfony\Component\Validator\Constraints\File;
use Symfony\Component\Validator\Constraints\Image;
use Symfony\Component\Validator\Constraints\NotBlank;
use Symfony\Component\Validator\Constraints\NotNull;
use Symfony\Component\Validator\Constraints\Sequentially;
use Symfony\Component\Validator\Constraints\When;
use Symfony\Component\Validator\Constraints\WhenValidator;
use Symfony\Component\Validator\ConstraintValidatorFactoryInterface;
use Symfony\Component\Validator\Mapping\ClassMetadata;
use Symfony\Component\Validator\Mapping\Factory\MetadataFactoryInterface;
use Symfony\Component\Validator\Mapping\MetadataInterface;
use Symfony\Component\Validator\Validation;

class UploadableConstraintScannerTest extends TestCase
{
    public function test_the_constraints_are_the_default_group_constraints_on_the_file_property(): void
    {
        $constraints = $this->checker()->constraints(DummyUploadableWithConstraints::class, 'file');

        self::assertCount(2, $constraints);
        self::assertInstanceOf(File::class, $constraints[0]);
        self::assertSame(['image/png', 'image/svg+xml'], $constraints[0]->mimeTypes);
        self::assertInstanceOf(When::class, $constraints[1]);
    }

    public function test_a_property_with_no_constraints_or_no_metadata_has_none(): void
    {
        self::assertSame([], $this->checker()->constraints(DummyUploadable::class, 'file'));
        self::assertSame([], $this->checker()->constraints(DummyUploadableWithConstraints::class, 'filename'));
        self::assertSame([], $this->checker()->constraints(DummyUploadableWithConstraints::class, 'nothing'));

        $metadataFactory = $this->createStub(MetadataFactoryInterface::class);
        $metadataFactory->method('getMetadataFor')->willReturn($this->createStub(MetadataInterface::class));
        self::assertSame([], (new UploadableConstraintScanner($metadataFactory, new UploadLimits(UploadedImage::DEFAULT_MAX_PIXELS, null, [])))->constraints(DummyUploadable::class, 'file'));
    }

    public function test_constraints_only_in_another_group_are_left_out(): void
    {
        $metadata = new ClassMetadata(DummyUploadable::class);
        $metadata->addPropertyConstraint('file', new File(maxSize: 1, groups: ['DummyUploadable:published']));
        $metadata->addPropertyConstraint('file', new File(maxSize: 2));
        $metadataFactory = $this->createStub(MetadataFactoryInterface::class);
        $metadataFactory->method('getMetadataFor')->willReturn($metadata);

        $constraints = (new UploadableConstraintScanner($metadataFactory, new UploadLimits(UploadedImage::DEFAULT_MAX_PIXELS, null, [])))->constraints(DummyUploadable::class, 'file');

        self::assertCount(1, $constraints);
        self::assertInstanceOf(File::class, $constraints[0]);
        self::assertSame(2, $constraints[0]->maxSize);
    }

    public function test_the_constraints_of_every_given_group_are_included_once_in_group_order(): void
    {
        $inBoth = new File(maxSize: 3, groups: ['Default', 'DummyUploadable:published']);
        $metadata = new ClassMetadata(DummyUploadable::class);
        $metadata->addPropertyConstraint('file', new File(maxSize: 1, groups: ['DummyUploadable:published']));
        $metadata->addPropertyConstraint('file', new File(maxSize: 2));
        $metadata->addPropertyConstraint('file', $inBoth);
        $metadata->addPropertyConstraint('file', new File(maxSize: 4, groups: ['other']));
        $metadataFactory = $this->createStub(MetadataFactoryInterface::class);
        $metadataFactory->method('getMetadataFor')->willReturn($metadata);

        $constraints = (new UploadableConstraintScanner($metadataFactory, new UploadLimits(UploadedImage::DEFAULT_MAX_PIXELS, null, [])))->constraints(DummyUploadable::class, 'file', ['Default', 'DummyUploadable:published']);

        self::assertSame([2, 3, 1], array_map(static fn (File $constraint) => $constraint->maxSize, $constraints));
        self::assertSame($inBoth, $constraints[1]);
    }

    public function test_a_constraint_is_validated_in_the_given_groups_and_once_however_many_of_them_it_belongs_to(): void
    {
        $checker = $this->checker();
        $file = $this->file('image/png', 500, 715);
        $inBoth = new Image(maxWidth: 10, groups: ['Default', 'X:published']);
        $publishedOnly = new When(expression: 'value.getSize() > 1', constraints: [new Image(maxHeight: 10)], groups: ['X:published']);

        self::assertSame(
            ['The image width is too big (500px). Allowed maximum width is 10px.', 'The image height is too big (715px). Allowed maximum height is 10px.'],
            $checker->violations($file, [$inBoth, $publishedOnly], ['Default', 'X:published'])
        );
        self::assertSame(['The image width is too big (500px). Allowed maximum width is 10px.'], $checker->violations($file, [$publishedOnly, $inBoth]));
        self::assertSame(['The image height is too big (715px). Allowed maximum height is 10px.'], $checker->violations($file, [$publishedOnly], ['Default', 'X:published']));
    }

    public function test_the_violation_messages_are_returned_in_order_and_a_when_expression_sees_the_stored_files_mime_type(): void
    {
        $checker = $this->checker();
        $constraints = $checker->constraints(DummyUploadableWithConstraints::class, 'file');

        self::assertSame(
            ['The image has too many pixels (357500 pixels). Maximum amount expected is 300000 pixels.'],
            $checker->violations($this->file('image/png', 500, 715), $constraints)
        );
        self::assertSame([], $checker->violations($this->file(UploadableFile::SVG_MIME_TYPE, 5000, 7150), $constraints));
        self::assertSame([], $checker->violations($this->file('image/png', 100, 100), $constraints));
        self::assertSame([], $checker->violations($this->file('image/png', 500, 715), []));
    }

    public function test_constraints_other_than_file_and_image_are_skipped_whether_or_not_inside_a_composite(): void
    {
        $constraints = [new NotNull(), new NotBlank(), new Sequentially([new NotBlank(), new Image(maxWidth: 10)])];

        self::assertSame(
            ['The image width is too big (500px). Allowed maximum width is 10px.'],
            $this->checker()->violations($this->file('image/png', 500, 715), $constraints)
        );
    }

    public function test_composite_constraints_are_validated_by_the_given_factory(): void
    {
        $factory = $this->createMock(ConstraintValidatorFactoryInterface::class);
        $factory->expects(self::once())->method('getInstance')->with(self::isInstanceOf(When::class))->willReturn(new WhenValidator());
        $checker = new UploadableConstraintScanner($this->createStub(MetadataFactoryInterface::class), new UploadLimits(UploadedImage::DEFAULT_MAX_PIXELS, null, []), $factory);

        self::assertSame(
            ['The image width is too big (500px). Allowed maximum width is 10px.'],
            $checker->violations($this->file('image/png', 500, 715), [new When(expression: 'value.getSize() > 1', constraints: [new Image(maxWidth: 10)])])
        );
    }

    public function test_an_uploaded_image_without_max_pixels_is_checked_against_the_given_limit(): void
    {
        $checker = new UploadableConstraintScanner($this->createStub(MetadataFactoryInterface::class), new UploadLimits(300000, null, []));

        self::assertSame(
            ['The image is too large (357500 pixels). Resize it to at most 300000 pixels (about 670 x 447) and upload it again.'],
            $checker->violations($this->file('image/png', 500, 715), [new UploadedImage()])
        );
        self::assertSame([], $checker->violations($this->file(UploadableFile::SVG_MIME_TYPE, 5000, 7150), [new UploadedImage()]));
        self::assertSame([], $this->checker()->violations($this->file('image/png', 500, 715), [new UploadedImage()]));
    }

    public function test_an_uploaded_image_without_max_size_and_an_uploaded_file_with_a_profile_are_checked_against_the_given_limits(): void
    {
        $checker = new UploadableConstraintScanner($this->createStub(MetadataFactoryInterface::class), new UploadLimits(null, 9, ['tiny' => ['max_size' => 8, 'mime_types' => ['image/png']]]));

        self::assertSame(['The file is too large (10 bytes). Allowed maximum size is 9 bytes.'], $checker->violations($this->file('image/png', 500, 715), [new UploadedImage()]));
        self::assertSame(['The file is too large (10 bytes). Allowed maximum size is 8 bytes.'], $checker->violations($this->file('image/png', 500, 715), [new UploadedFile(profile: 'tiny')]));
        self::assertSame(['The mime type of the file is invalid ("image/jpeg"). Allowed mime types are "image/png".'], $checker->violations($this->file('image/jpeg', 500, 715), [new UploadedFile(profile: 'tiny', maxSize: 10)]));
        self::assertSame([], $this->checker()->violations($this->file('image/png', 500, 715), [new UploadedFile()]));

        $this->expectException(UnknownUploadProfileException::class);
        $this->checker()->violations($this->file('image/png', 500, 715), [new UploadedFile(profile: 'tiny')]);
    }

    private function checker(): UploadableConstraintScanner
    {
        return new UploadableConstraintScanner(Validation::createValidatorBuilder()->enableAttributeMapping()->getValidator(), new UploadLimits(UploadedImage::DEFAULT_MAX_PIXELS, null, []));
    }

    private function file(string $mimeType, int $width, int $height): UploadableFile
    {
        return new UploadableFile($this->createStub(FilesystemOperator::class), 'a.png', ['mimeType' => $mimeType, 'fileSize' => 10, 'width' => $width, 'height' => $height]);
    }
}
