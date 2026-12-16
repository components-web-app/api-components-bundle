<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Tests\Repository\Report;

use Doctrine\Persistence\ManagerRegistry;
use Silverback\ApiComponentsBundle\ApiResource\OrphanedFileReport;
use Silverback\ApiComponentsBundle\Entity\Report\OrphanedFileReportRecord;
use Silverback\ApiComponentsBundle\Repository\Report\OrphanedFileReportRepository;
use Silverback\ApiComponentsBundle\Tests\Helper\OrphanedResource\OrphanedResourceDatabaseTestCase;

class OrphanedFileReportRepositoryTest extends OrphanedResourceDatabaseTestCase
{
    public function test_it_is_the_record_s_repository_class(): void
    {
        self::assertSame(OrphanedFileReportRepository::class, $this->entityManager->getClassMetadata(OrphanedFileReportRecord::class)->customRepositoryClassName);
    }

    public function test_nothing_is_fetched_before_a_report_is_saved(): void
    {
        self::assertNull($this->repository()->fetch());
    }

    public function test_a_saved_report_is_read_back_from_the_database_with_microseconds(): void
    {
        $this->repository()->save(new OrphanedFileReport(
            new \DateTimeImmutable('2026-09-25T10:11:12.345678+00:00'),
            [['adapter' => 'local', 'path' => 'orphan.png']],
            [['resource' => '/dummy_uploadables/1', 'adapter' => 'local', 'path' => 'missing.png']],
            [['adapter' => 'local', 'path' => 'logo.png']],
            [['resource' => '/dummy_uploadables/2', 'field' => 'file', 'adapter' => 'local', 'path' => 'big.png', 'violations' => ['Too many pixels.']]],
        ));
        $this->entityManager->clear();

        $report = $this->repository()->fetch();

        self::assertNotNull($report);
        self::assertSame('2026-09-25T10:11:12.345678+00:00', $report->generatedAt->format(OrphanedFileReportRecord::GENERATED_AT_FORMAT));
        self::assertSame([['adapter' => 'local', 'path' => 'orphan.png']], $report->orphanedFiles);
        self::assertSame([['resource' => '/dummy_uploadables/1', 'adapter' => 'local', 'path' => 'missing.png']], $report->missingFiles);
        self::assertSame([['adapter' => 'local', 'path' => 'logo.png']], $report->unknownFiles);
        self::assertSame([['resource' => '/dummy_uploadables/2', 'field' => 'file', 'adapter' => 'local', 'path' => 'big.png', 'violations' => ['Too many pixels.']]], $report->invalidFiles);
    }

    public function test_the_report_is_one_row_in_its_own_prefixed_table(): void
    {
        $this->repository()->save(new OrphanedFileReport(new \DateTimeImmutable('2026-09-25T10:11:12.000001+00:00'), [['adapter' => 'local', 'path' => 'a.png']]));
        $this->repository()->save(new OrphanedFileReport(new \DateTimeImmutable('2026-09-25T10:11:13.000002+00:00'), [['adapter' => 'local', 'path' => 'b.png']]));

        $rows = $this->entityManager->getConnection()->fetchAllAssociative('SELECT id, generated_at, orphaned_files, missing_files, unknown_files, invalid_files FROM _acb_orphaned_file_report');

        self::assertSame(
            [['id' => 1, 'generated_at' => '2026-09-25T10:11:13.000002+00:00', 'orphaned_files' => '[{"adapter":"local","path":"b.png"}]', 'missing_files' => '[]', 'unknown_files' => '[]', 'invalid_files' => '[]']],
            $rows
        );
        self::assertSame(1, (new OrphanedFileReportRecord())->getId());
    }

    public function test_clearing_removes_the_report(): void
    {
        $repository = $this->repository();
        $repository->save(new OrphanedFileReport(new \DateTimeImmutable()));
        $repository->clear();
        $this->entityManager->clear();

        self::assertNull($repository->fetch());
        self::assertSame(0, (int) $this->entityManager->getConnection()->fetchOne('SELECT COUNT(*) FROM _acb_orphaned_file_report'));
    }

    public function test_clearing_without_a_report_does_nothing(): void
    {
        $this->repository()->clear();

        self::assertNull($this->repository()->fetch());
    }

    public function test_a_missing_manager_is_a_logic_error(): void
    {
        $registry = $this->createStub(ManagerRegistry::class);
        $registry->method('getManagerForClass')->willReturn(null);

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage(OrphanedFileReportRecord::class);
        (new OrphanedFileReportRepository($registry))->fetch();
    }

    private function repository(): OrphanedFileReportRepository
    {
        return new OrphanedFileReportRepository($this->registry);
    }
}
