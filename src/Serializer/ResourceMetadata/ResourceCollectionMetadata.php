<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Serializer\ResourceMetadata;

use Symfony\Component\Serializer\Attribute\Groups;

/**
 * @internal
 */
final class ResourceCollectionMetadata
{
    /**
     * @param list<string> $queryParameters
     */
    public function __construct(
        #[Groups('cwa_resource:metadata')]
        public array $queryParameters,
    ) {
    }
}
