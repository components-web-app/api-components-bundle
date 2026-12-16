<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Cwa\ApiBundle\Metadata\Factory;

use Cwa\ApiBundle\Exception\PageDataNotFoundException;
use Cwa\ApiBundle\Metadata\PageDataMetadata;

/**
 * @author Daniel West <daniel@silverback.is>
 */
interface PageDataMetadataFactoryInterface
{
    /**
     * Creates a page data metadata.
     *
     * @throws PageDataNotFoundException
     */
    public function create(string $resourceClass): PageDataMetadata;
}
