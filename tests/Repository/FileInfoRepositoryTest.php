<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Tests\Repository;

use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\Tools\SchemaTool;
use Silverback\ApiComponentsBundle\Entity\Core\FileInfo;
use Silverback\ApiComponentsBundle\Repository\Core\FileInfoRepository;
use Silverback\ApiComponentsBundle\Tests\Helper\OrphanedResource\OrphanedResourceDatabaseTestCase;

class FileInfoRepositoryTest extends OrphanedResourceDatabaseTestCase
{
    public function test_nothing_has_file_info_in_an_empty_table(): void
    {
        self::assertSame([], (new FileInfoRepository($this->registry))->findPaths());
    }

    public function test_every_path_with_file_info_is_listed_once_whatever_its_filters(): void
    {
        $this->entityManager->persist(new FileInfo('served.png', 'image/png', 1, 1, 1, null));
        $this->entityManager->persist(new FileInfo('served.png', 'image/png', 1, 1, 1, 'thumbnail'));
        $this->entityManager->persist(new FileInfo('served.png', 'image/png', 1, 1, 1, 'square_thumbnail'));
        $this->entityManager->persist(new FileInfo('components/other.pdf', 'application/pdf', 1, null, null, null));
        $this->entityManager->persist(new FileInfo('variant-only.png', 'image/png', 1, 1, 1, 'thumbnail'));
        $this->entityManager->flush();
        $this->entityManager->clear();
        $this->queryLogger->queries = [];

        $paths = (new FileInfoRepository($this->registry))->findPaths();
        sort($paths);

        self::assertSame(['components/other.pdf', 'served.png', 'variant-only.png'], $paths);
        self::assertCount(1, $this->queryLogger->queries);
        self::assertSame(0, $this->entityManager->getUnitOfWork()->size());
    }

    public function test_the_originals_metadata_is_keyed_by_path_and_leaves_out_imagine_variants(): void
    {
        $this->entityManager->persist(new FileInfo('served.png', 'image/png', 2048, 640, 480, null));
        $this->entityManager->persist(new FileInfo('served.png', 'image/png', 512, 100, 75, 'thumbnail'));
        $this->entityManager->persist(new FileInfo('components/other.pdf', 'application/pdf', 99, null, null, null));
        $this->entityManager->persist(new FileInfo('variant-only.png', 'image/png', 1, 1, 1, 'thumbnail'));
        $this->entityManager->flush();
        $this->entityManager->clear();
        $this->queryLogger->queries = [];

        $originals = (new FileInfoRepository($this->registry))->findOriginalsByPath();
        ksort($originals);

        self::assertSame([
            'components/other.pdf' => ['mimeType' => 'application/pdf', 'fileSize' => 99, 'width' => null, 'height' => null],
            'served.png' => ['mimeType' => 'image/png', 'fileSize' => 2048, 'width' => 640, 'height' => 480],
        ], $originals);
        self::assertCount(1, $this->queryLogger->queries);
        self::assertSame(0, $this->entityManager->getUnitOfWork()->size());
    }

    public function test_a_paths_original_and_variants_are_found_in_one_query_keyed_by_filter(): void
    {
        $this->entityManager->persist(new FileInfo('served.png', 'image/png', 2048, 640, 480, null));
        $this->entityManager->persist(new FileInfo('served.png', 'image/png', 512, 100, 75, 'thumbnail'));
        $this->entityManager->persist(new FileInfo('served.png', 'image/webp', 256, 80, 80, 'square_thumbnail'));
        $this->entityManager->persist(new FileInfo('other.png', 'image/png', 1, 1, 1, null));
        $this->entityManager->persist(new FileInfo('other.png', 'image/png', 1, 1, 1, 'thumbnail'));
        $this->entityManager->flush();
        $this->entityManager->clear();
        $this->queryLogger->queries = [];

        $fileInfos = (new FileInfoRepository($this->registry))->findByPathKeyedByFilter('served.png');
        ksort($fileInfos);

        self::assertSame(['', 'square_thumbnail', 'thumbnail'], array_keys($fileInfos));
        self::assertSame([2048, 256, 512], array_map(static fn (FileInfo $fileInfo): int => $fileInfo->fileSize, array_values($fileInfos)));
        self::assertSame(['served.png'], array_values(array_unique(array_map(static fn (FileInfo $fileInfo): string => $fileInfo->path, $fileInfos))));
        self::assertNull($fileInfos['']->filter);
        self::assertCount(1, $this->queryLogger->queries);
    }

    public function test_a_path_with_no_file_info_has_none_keyed_by_filter(): void
    {
        $this->entityManager->persist(new FileInfo('other.png', 'image/png', 1, 1, 1, null));
        $this->entityManager->flush();

        self::assertSame([], (new FileInfoRepository($this->registry))->findByPathKeyedByFilter('served.png'));
    }

    public function test_the_schema_has_a_unique_index_on_path_and_filter_with_a_non_null_filter_column(): void
    {
        $metadata = $this->entityManager->getClassMetadata(FileInfo::class);
        $table = (new SchemaTool($this->entityManager))->getSchemaFromMetadata([$metadata])->getTable($metadata->getTableName());

        $unique = array_values(array_filter($table->getIndexes(), static fn ($index): bool => $index->isUnique() && !$index->isPrimary()));
        self::assertCount(1, $unique);
        self::assertSame('unique_cache_item', $unique[0]->getName());
        self::assertSame(['path', 'filter'], $unique[0]->getColumns());
        self::assertTrue($table->getColumn('filter')->getNotnull());
        self::assertSame('', $table->getColumn('filter')->getDefault());
    }

    public function test_two_originals_for_one_path_are_rejected_by_the_database(): void
    {
        $this->entityManager->persist(new FileInfo('served.png', 'image/png', 1, 1, 1, null));
        $this->entityManager->persist(new FileInfo('served.png', 'image/png', 1, 1, 1, null));

        $this->expectException(UniqueConstraintViolationException::class);
        $this->entityManager->flush();
    }

    public function test_an_original_is_stored_with_an_empty_filter_and_reads_back_as_null(): void
    {
        $this->entityManager->persist(new FileInfo('served.png', 'image/png', 1, 1, 1, null));
        $this->entityManager->persist(new FileInfo('served.png', 'image/png', 1, 1, 1, 'thumbnail'));
        $this->entityManager->flush();
        $this->entityManager->clear();

        $repository = new FileInfoRepository($this->registry);
        $original = $repository->findOneByPathAndFilter('served.png', null);
        $variant = $repository->findOneByPathAndFilter('served.png', 'thumbnail');

        self::assertNotNull($original);
        self::assertNull($original->filter);
        self::assertSame('thumbnail', $variant?->filter);
        self::assertSame(
            ['', 'thumbnail'],
            $this->entityManager->getConnection()->fetchFirstColumn(\sprintf('SELECT filter FROM %s ORDER BY filter', $this->entityManager->getClassMetadata(FileInfo::class)->getTableName()))
        );
    }

    public function test_deleting_the_original_by_a_null_filter_keeps_its_variants(): void
    {
        $this->entityManager->persist(new FileInfo('served.png', 'image/png', 1, 1, 1, null));
        $this->entityManager->persist(new FileInfo('served.png', 'image/png', 1, 1, 1, 'thumbnail'));
        $this->entityManager->flush();
        $this->entityManager->clear();

        $repository = new FileInfoRepository($this->registry);
        $repository->deleteByPathsAndFilters(['served.png'], [null]);

        self::assertNull($repository->findOneByPathAndFilter('served.png', null));
        self::assertNotNull($repository->findOneByPathAndFilter('served.png', 'thumbnail'));
    }

    public function test_deleting_filters_with_no_paths_removes_those_filters_rows_for_every_path(): void
    {
        $repository = $this->repositoryWithRows();

        $repository->deleteByPathsAndFilters([], ['thumbnail']);

        self::assertSame(['a.png|', 'a.png|square', 'b.png|', 'b.png|square'], $this->rows());
    }

    public function test_deleting_with_no_paths_and_no_filters_removes_every_variant_row_and_keeps_the_originals(): void
    {
        $repository = $this->repositoryWithRows();

        $repository->deleteByPathsAndFilters([], null);

        self::assertSame(['a.png|', 'b.png|'], $this->rows());
    }

    public function test_deleting_a_path_with_no_filters_removes_its_variant_rows_and_keeps_its_original(): void
    {
        $repository = $this->repositoryWithRows();

        $repository->deleteByPathsAndFilters(['a.png'], null);

        self::assertSame(['a.png|', 'b.png|', 'b.png|square', 'b.png|thumbnail'], $this->rows());
    }

    public function test_deleting_a_path_and_a_filter_removes_only_that_row(): void
    {
        $repository = $this->repositoryWithRows();

        $repository->deleteByPathsAndFilters(['a.png'], ['thumbnail']);

        self::assertSame(['a.png|', 'a.png|square', 'b.png|', 'b.png|square', 'b.png|thumbnail'], $this->rows());
    }

    public function test_deleting_an_empty_list_of_filters_removes_nothing(): void
    {
        $repository = $this->repositoryWithRows();

        $repository->deleteByPathsAndFilters([], []);
        $repository->deleteByPathsAndFilters(['a.png'], []);

        self::assertCount(6, $this->rows());
    }

    private function repositoryWithRows(): FileInfoRepository
    {
        foreach (['a.png', 'b.png'] as $path) {
            foreach ([null, 'thumbnail', 'square'] as $filter) {
                $this->entityManager->persist(new FileInfo($path, 'image/png', 1, 1, 1, $filter));
            }
        }
        $this->entityManager->flush();
        $this->entityManager->clear();

        return new FileInfoRepository($this->registry);
    }

    /**
     * @return list<string>
     */
    private function rows(): array
    {
        return $this->entityManager->getConnection()->fetchFirstColumn(\sprintf("SELECT path || '|' || filter FROM %s ORDER BY path, filter", $this->entityManager->getClassMetadata(FileInfo::class)->getTableName()));
    }

    public function test_inserting_a_row_stores_it_with_a_new_id_and_no_managed_entity(): void
    {
        (new FileInfoRepository($this->registry))->insertUnlessStored(new FileInfo('new.png', 'image/webp', 2048, 640, 480, 'thumbnail'));

        $row = $this->entityManager->getConnection()->fetchAssociative(\sprintf('SELECT * FROM %s', $this->entityManager->getClassMetadata(FileInfo::class)->getTableName()));

        self::assertIsArray($row);
        self::assertSame(['new.png', 'image/webp', 2048, 640, 480, 'thumbnail'], [$row['path'], $row['mime_type'], (int) $row['file_size'], (int) $row['width'], (int) $row['height'], $row['filter']]);
        self::assertMatchesRegularExpression('/^[0-9a-f]{8}-[0-9a-f]{4}-4/', (string) $row['id']);
        self::assertSame(0, $this->entityManager->getUnitOfWork()->size());
    }

    public function test_inserting_a_row_already_stored_keeps_the_stored_one(): void
    {
        $this->entityManager->persist(new FileInfo('a.png', 'image/png', 1, 1, 1, null));
        $this->entityManager->flush();
        $this->entityManager->clear();

        (new FileInfoRepository($this->registry))->insertUnlessStored(new FileInfo('a.png', 'image/gif', 99, 9, 9, null));

        self::assertSame(['image/png'], $this->entityManager->getConnection()->fetchFirstColumn(\sprintf("SELECT mime_type FROM %s WHERE path = 'a.png'", $this->entityManager->getClassMetadata(FileInfo::class)->getTableName())));
    }

    public function test_deleting_by_ids_removes_only_those_rows_in_batches(): void
    {
        $ids = [];
        for ($index = 0; $index < 501; ++$index) {
            $fileInfo = new FileInfo('p' . $index . '.png', 'image/png', 1, 1, 1, null);
            $this->entityManager->persist($fileInfo);
            $ids[] = $fileInfo;
        }
        $this->entityManager->persist(new FileInfo('kept.png', 'image/png', 1, 1, 1, null));
        $this->entityManager->flush();
        $ids = array_map(static fn (FileInfo $fileInfo): string => (string) $fileInfo->getId(), $ids);
        $this->entityManager->clear();
        $this->queryLogger->queries = [];

        (new FileInfoRepository($this->registry))->deleteByIds($ids);

        self::assertCount(2, $this->queryLogger->queries);
        self::assertSame(['kept.png'], (new FileInfoRepository($this->registry))->findPaths());
    }

    public function test_deleting_no_ids_runs_no_query(): void
    {
        $this->queryLogger->queries = [];

        (new FileInfoRepository($this->registry))->deleteByIds([]);

        self::assertSame([], $this->queryLogger->queries);
    }
}
