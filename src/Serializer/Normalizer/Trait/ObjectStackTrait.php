<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Serializer\Normalizer\Trait;

/**
 * @author Daniel West <daniel@silverback.is>
 */
trait ObjectStackTrait
{
    private static function isBeingNormalized(object $object, array $context): bool
    {
        return \in_array(spl_object_id($object), $context[self::ALREADY_CALLED] ?? [], true);
    }

    private static function withObjectBeingNormalized(object $object, array $context): array
    {
        $context[self::ALREADY_CALLED][] = spl_object_id($object);

        return $context;
    }
}
