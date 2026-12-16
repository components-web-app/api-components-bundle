<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Cwa\ApiBundle\Serializer\Normalizer;

use Cwa\ApiBundle\Entity\Core\AbstractComponent;
use Cwa\ApiBundle\Entity\Core\AbstractPage;
use Cwa\ApiBundle\Entity\Core\CollaborationState;
use Cwa\ApiBundle\Entity\Core\ComponentGroup;
use Cwa\ApiBundle\Entity\Core\ComponentPosition;
use Cwa\ApiBundle\Entity\Core\Layout;
use Cwa\ApiBundle\Entity\Core\Route;
use Cwa\ApiBundle\Entity\Core\SiteConfigParameter;
use Cwa\ApiBundle\Entity\User\AbstractUser;
use Symfony\Component\Serializer\Exception\NotNormalizableValueException;
use Symfony\Component\Serializer\Normalizer\AbstractNormalizer;
use Symfony\Component\Serializer\Normalizer\DenormalizerInterface;

/**
 * @author Daniel West <daniel@silverback.is>
 */
final class NestedWriteDenormalizer implements DenormalizerInterface
{
    private const array CREATE_ONLY_CLASSES = [
        AbstractComponent::class,
        AbstractPage::class,
        CollaborationState::class,
        ComponentGroup::class,
        ComponentPosition::class,
        Layout::class,
        Route::class,
        SiteConfigParameter::class,
    ];

    public function supportsDenormalization($data, $type, $format = null, array $context = []): bool
    {
        return isset($context['api_denormalize'])
            && \is_array($data)
            && (self::isUser($type) || (self::isCreateOnly($type) && self::isUpdate($data, $type, $format, $context)));
    }

    public function denormalize($data, $type, $format = null, array $context = []): never
    {
        throw self::refusal($data, $type, $context['deserialization_path'] ?? null);
    }

    public static function refusal(array $data, string $type, ?string $path): NotNormalizableValueException
    {
        $message = self::isUser($type) ? 'A "%s" cannot be created or updated by a nested document. Use IRIs instead.' : 'An existing "%s" cannot be updated by a nested document. Use IRIs instead.';

        return NotNormalizableValueException::createForUnexpectedDataType(\sprintf($message, (new \ReflectionClass($type))->getShortName()), $data, ['string'], $path, true);
    }

    public function getSupportedTypes(?string $format): array
    {
        return array_fill_keys([AbstractUser::class, ...self::CREATE_ONLY_CLASSES], false);
    }

    private static function isUser(string $type): bool
    {
        return is_a($type, AbstractUser::class, true);
    }

    private static function isCreateOnly(string $type): bool
    {
        foreach (self::CREATE_ONLY_CLASSES as $createOnlyClass) {
            if (is_a($type, $createOnlyClass, true)) {
                return true;
            }
        }

        return false;
    }

    private static function isUpdate(array $data, string $type, ?string $format, array $context): bool
    {
        return isset($data['@id'])
            || ('jsonld' !== $format && isset($data['id']))
            || ($context[AbstractNormalizer::OBJECT_TO_POPULATE] ?? null) instanceof $type;
    }
}
