<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Validator\StoredFile;

use Silverback\ApiComponentsBundle\Helper\OrphanedFile\StoredFile;
use Silverback\ApiComponentsBundle\Helper\Uploadable\UploadLimits;
use Silverback\ApiComponentsBundle\Validator\Constraints\UploadedFile;
use Silverback\ApiComponentsBundle\Validator\Constraints\UploadedImage;
use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\Constraints\File;
use Symfony\Component\Validator\Constraints\FileValidator;
use Symfony\Component\Validator\Constraints\Image;
use Symfony\Component\Validator\Constraints\ImageValidator;
use Symfony\Component\Validator\ConstraintValidator;
use Symfony\Component\Validator\Exception\UnexpectedTypeException;
use Symfony\Component\Validator\Exception\UnexpectedValueException;

final class StoredFileConstraintValidator extends ConstraintValidator
{
    public function __construct(private readonly UploadLimits $limits)
    {
    }

    public function validate(mixed $value, Constraint $constraint): void
    {
        if (!$constraint instanceof File) {
            throw new UnexpectedTypeException($constraint, File::class);
        }
        if (null === $value) {
            return;
        }
        if (!$value instanceof StoredFile) {
            throw new UnexpectedValueException($value, StoredFile::class);
        }
        if ($constraint instanceof UploadedFile) {
            $constraint = $constraint->forLimits($this->limits);
        }
        if ($constraint instanceof UploadedImage) {
            if ($value->isSvg() && !$constraint->allowSvg) {
                $this->context->buildViolation($constraint->svgNotAllowedMessage)
                    ->setCode(UploadedImage::SVG_NOT_ALLOWED_ERROR)
                    ->addViolation();

                return;
            }
            $constraint = $constraint->forFile($value->isSvg(), $this->limits);
        }

        $constraint = self::withoutNameChecks($constraint);
        $violations = \count($this->context->getViolations());
        $fileValidator = new FileValidator();
        $fileValidator->initialize($this->context);
        $fileValidator->validate(StoredFileStandIn::sized($value), $constraint);
        if (\count($this->context->getViolations()) !== $violations || !$constraint instanceof Image || !self::measures($constraint)) {
            return;
        }

        $constraint = clone $constraint;
        $constraint->detectCorrupted = false;
        $constraint->maxSize = \PHP_INT_MAX;
        $imageValidator = new ImageValidator();
        $imageValidator->initialize($this->context);
        $imageValidator->validate(StoredFileStandIn::measurable($value), $constraint);
    }

    private static function withoutNameChecks(File $constraint): File
    {
        $constraint = clone $constraint;
        $constraint->extensions = [];
        $constraint->filenameMaxLength = null;
        $constraint->filenameCharset = null;
        $constraint->filenameCountUnit = File::FILENAME_COUNT_BYTES;

        return $constraint;
    }

    private static function measures(Image $constraint): bool
    {
        return null !== $constraint->minWidth || null !== $constraint->maxWidth
            || null !== $constraint->minHeight || null !== $constraint->maxHeight
            || null !== $constraint->minPixels || null !== $constraint->maxPixels
            || null !== $constraint->minRatio || null !== $constraint->maxRatio
            || !$constraint->allowSquare || !$constraint->allowLandscape || !$constraint->allowPortrait;
    }
}
