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

use Silverback\ApiComponentsBundle\ApiResource\OrphanedResourceReport;
use Silverback\ApiComponentsBundle\Entity\Report\OrphanedResourceReportRecord;
use Silverback\ApiComponentsBundle\Repository\Report\OrphanedResourceReportRepository;
use Silverback\ApiComponentsBundle\Tests\Helper\OrphanedResource\OrphanedResourceDatabaseTestCase;

class OrphanedResourceReportRepositoryTest extends OrphanedResourceDatabaseTestCase
{
    public function test_it_is_the_record_s_repository_class(): void
    {
        self::assertSame(OrphanedResourceReportRepository::class, $this->entityManager->getClassMetadata(OrphanedResourceReportRecord::class)->customRepositoryClassName);
    }

    public function test_nothing_is_fetched_before_a_report_is_saved(): void
    {
        self::assertNull($this->repository()->fetch());
    }

    public function test_a_saved_report_is_read_back_from_the_database(): void
    {
        $this->repository()->save(new OrphanedResourceReport(
            new \DateTimeImmutable('2026-09-25T10:11:12.345678+00:00'),
            ['/_/component_groups/1'],
            ['/_/component_positions/1'],
            ['/component/dummy_components/1'],
        ));
        $this->entityManager->clear();

        $report = $this->repository()->fetch();

        self::assertNotNull($report);
        self::assertSame('2026-09-25T10:11:12.345678+00:00', $report->generatedAt->format('Y-m-d\TH:i:s.uP'));
        self::assertSame(['/_/component_groups/1'], $report->componentGroups);
        self::assertSame(['/_/component_positions/1'], $report->componentPositions);
        self::assertSame(['/component/dummy_components/1'], $report->components);
    }

    public function test_the_report_is_one_row_in_the_prefixed_table(): void
    {
        $this->repository()->save(new OrphanedResourceReport(new \DateTimeImmutable('2026-09-25T10:11:12.000001+00:00'), ['/g/1']));
        $this->repository()->save(new OrphanedResourceReport(new \DateTimeImmutable('2026-09-25T10:11:13.000002+00:00'), ['/g/2']));

        $rows = $this->entityManager->getConnection()->fetchAllAssociative('SELECT generated_at, component_groups, component_positions, components FROM _acb_orphaned_resource_report');

        self::assertSame(
            [['generated_at' => '2026-09-25T10:11:13.000002+00:00', 'component_groups' => '["\/g\/2"]', 'component_positions' => '[]', 'components' => '[]']],
            $rows
        );
    }

    public function test_a_later_report_replaces_the_earlier_one(): void
    {
        $repository = $this->repository();
        $repository->save(new OrphanedResourceReport(new \DateTimeImmutable(), ['/_/component_groups/1']));
        $repository->save(new OrphanedResourceReport(new \DateTimeImmutable()));
        $this->entityManager->clear();

        self::assertSame([], $repository->fetch()?->componentGroups);
    }

    public function test_clearing_removes_the_report(): void
    {
        $repository = $this->repository();
        $repository->save(new OrphanedResourceReport(new \DateTimeImmutable()));
        $repository->clear();
        $this->entityManager->clear();

        self::assertNull($repository->fetch());
        self::assertSame(0, (int) $this->entityManager->getConnection()->fetchOne('SELECT COUNT(*) FROM _acb_orphaned_resource_report'));
    }

    public function test_clearing_without_a_report_does_nothing(): void
    {
        $this->repository()->clear();

        self::assertNull($this->repository()->fetch());
    }

    public function test_nothing_is_notified_before_a_notification_is_recorded(): void
    {
        $this->repository()->save(new OrphanedResourceReport(new \DateTimeImmutable(), ['/g/1']));

        self::assertNull($this->repository()->fetchNotified());
    }

    public function test_the_last_notified_report_is_read_back_from_the_same_row(): void
    {
        $repository = $this->repository();
        $repository->save(new OrphanedResourceReport(new \DateTimeImmutable(), ['/g/1']));
        $repository->markNotified(new OrphanedResourceReport(new \DateTimeImmutable('2026-09-25T10:11:12.345678+00:00'), ['/g/1'], ['/p/1'], ['/c/1']));
        $this->entityManager->clear();

        $notified = $repository->fetchNotified();

        self::assertNotNull($notified);
        self::assertSame('2026-09-25T10:11:12.345678+00:00', $notified->generatedAt->format('Y-m-d\TH:i:s.uP'));
        self::assertSame(['/g/1'], $notified->componentGroups);
        self::assertSame(['/p/1'], $notified->componentPositions);
        self::assertSame(['/c/1'], $notified->components);
        self::assertSame(1, (int) $this->entityManager->getConnection()->fetchOne('SELECT COUNT(*) FROM _acb_orphaned_resource_report'));
    }

    public function test_saving_a_report_leaves_the_last_notified_report_alone(): void
    {
        $repository = $this->repository();
        $repository->save(new OrphanedResourceReport(new \DateTimeImmutable(), ['/g/1']));
        $repository->markNotified(new OrphanedResourceReport(new \DateTimeImmutable(), ['/g/1']));
        $repository->save(new OrphanedResourceReport(new \DateTimeImmutable(), ['/g/2']));
        $this->entityManager->clear();

        self::assertSame(['/g/1'], $repository->fetchNotified()?->componentGroups);
        self::assertSame(['/g/2'], $repository->fetch()?->componentGroups);
    }

    public function test_recording_a_notification_leaves_the_stored_report_alone(): void
    {
        $repository = $this->repository();
        $repository->save(new OrphanedResourceReport(new \DateTimeImmutable(), ['/g/2']));
        $repository->markNotified(new OrphanedResourceReport(new \DateTimeImmutable(), ['/g/1']));
        $this->entityManager->clear();

        self::assertSame(['/g/2'], $repository->fetch()?->componentGroups);
    }

    public function test_recording_a_notification_without_a_stored_report_stores_it_as_the_report_too(): void
    {
        $repository = $this->repository();
        $repository->markNotified(new OrphanedResourceReport(new \DateTimeImmutable('2026-09-25T10:11:12.000001+00:00'), ['/g/1']));
        $this->entityManager->clear();

        self::assertSame(['/g/1'], $repository->fetch()?->componentGroups);
        self::assertSame('2026-09-25T10:11:12.000001+00:00', $repository->fetch()?->generatedAt->format('Y-m-d\TH:i:s.uP'));
        self::assertSame(['/g/1'], $repository->fetchNotified()?->componentGroups);
    }

    public function test_the_record_converts_to_and_from_a_report(): void
    {
        $record = new OrphanedResourceReportRecord();
        $record->update(new OrphanedResourceReport(new \DateTimeImmutable('2026-01-02T03:04:05.600000+01:00'), ['/g'], ['/p'], ['/c']));

        $report = $record->toReport();

        self::assertSame('2026-01-02T03:04:05.600000+01:00', $report->generatedAt->format('Y-m-d\TH:i:s.uP'));
        self::assertSame(['/g'], $report->componentGroups);
        self::assertSame(['/p'], $report->componentPositions);
        self::assertSame(['/c'], $report->components);
    }

    private function repository(): OrphanedResourceReportRepository
    {
        return new OrphanedResourceReportRepository($this->registry);
    }
}
