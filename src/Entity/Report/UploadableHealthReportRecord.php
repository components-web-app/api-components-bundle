<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Entity\Report;

use Doctrine\ORM\Mapping as ORM;
use Silverback\ApiComponentsBundle\ApiResource\UploadableHealthReport;
use Silverback\ApiComponentsBundle\Repository\Report\UploadableHealthReportRepository;

#[ORM\Entity(repositoryClass: UploadableHealthReportRepository::class)]
#[ORM\Table(name: 'orphaned_file_report')]
class UploadableHealthReportRecord
{
    public const int ID = 1;
    public const string GENERATED_AT_FORMAT = ContentHealthReportRecord::GENERATED_AT_FORMAT;

    #[ORM\Id]
    #[ORM\Column(type: 'smallint')]
    private int $id = self::ID;

    #[ORM\Column(name: 'generated_at', length: 32)]
    private string $generatedAt = '';

    /** @var list<array{adapter: string, path: string}> */
    #[ORM\Column(name: 'orphaned_files', type: 'json')]
    private array $orphanedFiles = [];

    /** @var list<array{resource: string, adapter: string, path: string}> */
    #[ORM\Column(name: 'missing_files', type: 'json')]
    private array $missingFiles = [];

    /** @var list<array{adapter: string, path: string}> */
    #[ORM\Column(name: 'unknown_files', type: 'json')]
    private array $unknownFiles = [];

    /** @var list<array{resource: string, field: string, adapter: string, path: string, violations: list<string>}> */
    #[ORM\Column(name: 'invalid_files', type: 'json')]
    private array $invalidFiles = [];

    public function getId(): int
    {
        return $this->id;
    }

    public function update(UploadableHealthReport $report): void
    {
        $this->generatedAt = $report->generatedAt->format(self::GENERATED_AT_FORMAT);
        $this->orphanedFiles = $report->orphanedFiles;
        $this->missingFiles = $report->missingFiles;
        $this->unknownFiles = $report->unknownFiles;
        $this->invalidFiles = $report->invalidFiles;
    }

    public function toReport(): UploadableHealthReport
    {
        return new UploadableHealthReport(
            new \DateTimeImmutable($this->generatedAt),
            $this->orphanedFiles,
            $this->missingFiles,
            $this->unknownFiles,
            $this->invalidFiles,
        );
    }
}
