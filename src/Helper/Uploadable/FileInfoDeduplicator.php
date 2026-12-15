<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Helper\Uploadable;

use Silverback\ApiComponentsBundle\Repository\Core\FileInfoRepository;

final class FileInfoDeduplicator
{
    public function __construct(private readonly FileInfoRepository $repository)
    {
    }

    /**
     * @return array{converted: int, removed: int}
     */
    public function deduplicate(): array
    {
        $converted = $this->repository->setEmptyFilterWhereNull();

        $kept = [];
        $duplicates = [];
        foreach ($this->repository->iterateIdsPathsAndFiltersById() as $row) {
            $key = $row['path'] . "\0" . $row['filter'];
            if (isset($kept[$key])) {
                $duplicates[] = (string) $row['id'];
                continue;
            }
            $kept[$key] = true;
        }

        $this->repository->deleteByIds($duplicates);

        return ['converted' => $converted, 'removed' => \count($duplicates)];
    }
}
