<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Serializer\Normalizer;

use ApiPlatform\Validator\Exception\ValidationException;
use Doctrine\Persistence\ManagerRegistry;
use Silverback\ApiComponentsBundle\AttributeReader\UploadableAttributeReaderInterface;
use Silverback\ApiComponentsBundle\Entity\Core\AbstractComponent;
use Silverback\ApiComponentsBundle\Entity\Core\AbstractPageData;
use Silverback\ApiComponentsBundle\Exception\RichTextRefusedException;
use Silverback\ApiComponentsBundle\Helper\RichText\RichTextCleaner;
use Symfony\Component\Serializer\Normalizer\DenormalizerAwareInterface;
use Symfony\Component\Serializer\Normalizer\DenormalizerAwareTrait;
use Symfony\Component\Serializer\Normalizer\DenormalizerInterface;
use Symfony\Component\Validator\ConstraintViolation;
use Symfony\Component\Validator\ConstraintViolationList;

final class RichTextDenormalizer implements DenormalizerInterface, DenormalizerAwareInterface
{
    use DenormalizerAwareTrait;

    private const string CLEANED_PATH = 'RICH_TEXT_DENORMALIZER_CLEANED_PATH';

    public function __construct(
        private readonly RichTextCleaner $richTextCleaner,
        private readonly ManagerRegistry $registry,
        private readonly UploadableAttributeReaderInterface $uploadableAttributeReader,
    ) {
    }

    public function supportsDenormalization($data, $type, $format = null, array $context = []): bool
    {
        return \is_array($data)
            && (is_a($type, AbstractComponent::class, true) || is_a($type, AbstractPageData::class, true))
            && ($context[self::CLEANED_PATH] ?? null) !== self::path($context);
    }

    public function denormalize($data, $type, $format = null, array $context = []): mixed
    {
        $path = $context[self::CLEANED_PATH] = self::path($context);
        $kept = array_intersect_key($data, array_flip($this->propertiesNotCleaned($type)));
        try {
            $cleaned = $this->richTextCleaner->clean(array_diff_key($data, $kept), $path, true)->values;
        } catch (RichTextRefusedException $exception) {
            throw new ValidationException(new ConstraintViolationList([new ConstraintViolation($exception->reason, $exception->reason, [], $data, $exception->path, null)]));
        }
        $values = [];
        foreach (array_keys($data) as $key) {
            $values[$key] = \array_key_exists($key, $kept) ? $kept[$key] : $cleaned[$key];
        }

        return $this->denormalizer->denormalize($values, $type, $format, $context);
    }

    public function getSupportedTypes(?string $format): array
    {
        return [AbstractComponent::class => false, AbstractPageData::class => false];
    }

    private static function path(array $context): string
    {
        return $context['deserialization_path'] ?? '';
    }

    /**
     * @return list<string>
     */
    private function propertiesNotCleaned(string $type): array
    {
        $associations = $this->registry->getManagerForClass($type)?->getClassMetadata($type)->getAssociationNames() ?? [];
        if (!$this->uploadableAttributeReader->isConfigured($type)) {
            return $associations;
        }

        return [...$associations, ...array_keys(iterator_to_array($this->uploadableAttributeReader->getConfiguredProperties($type)))];
    }
}
