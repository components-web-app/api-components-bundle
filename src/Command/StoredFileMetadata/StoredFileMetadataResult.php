<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Command\StoredFileMetadata;

final readonly class StoredFileMetadataResult
{
    /**
     * @param class-string $class
     */
    public function __construct(
        public string $class,
        public string $field,
        public string $path,
        public ?string $filter,
        public StoredFileMetadataStatus $status,
    ) {
    }
}
