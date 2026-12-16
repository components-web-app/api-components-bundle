<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Tests\Helper\HealthCheck\Uploadable;

use League\Flysystem\Config;
use League\Flysystem\Filesystem;
use League\Flysystem\InMemory\InMemoryFilesystemAdapter;
use League\Flysystem\UnableToDeleteFile;
use Psr\Log\AbstractLogger;
use Silverback\ApiComponentsBundle\ApiResource\UploadableHealthReport;
use Silverback\ApiComponentsBundle\AttributeReader\PublishableAttributeReader;
use Silverback\ApiComponentsBundle\AttributeReader\UploadableAttributeReader;
use Silverback\ApiComponentsBundle\Entity\Core\FileInfo;
use Silverback\ApiComponentsBundle\Flysystem\FilesystemFactory;
use Silverback\ApiComponentsBundle\Flysystem\FilesystemProvider;
use Silverback\ApiComponentsBundle\Helper\HealthCheck\Uploadable\UploadableConstraintScanner;
use Silverback\ApiComponentsBundle\Helper\HealthCheck\Uploadable\UploadableFileLister;
use Silverback\ApiComponentsBundle\Helper\HealthCheck\Uploadable\UploadableFileNameMatcher;
use Silverback\ApiComponentsBundle\Helper\HealthCheck\Uploadable\UploadableHealthChecker;
use Silverback\ApiComponentsBundle\Helper\HealthCheck\Uploadable\UploadableOrphanDeleter;
use Silverback\ApiComponentsBundle\Helper\Uploadable\FileInfoCacheManager;
use Silverback\ApiComponentsBundle\Helper\Uploadable\UploadableCacheControl;
use Silverback\ApiComponentsBundle\Helper\Uploadable\UploadableFileManager;
use Silverback\ApiComponentsBundle\Helper\Uploadable\UploadLimits;
use Silverback\ApiComponentsBundle\Imagine\FlysystemDataLoader;
use Silverback\ApiComponentsBundle\Repository\Core\FileInfoRepository;
use Silverback\ApiComponentsBundle\Repository\Report\UploadableHealthReportRepository;
use Silverback\ApiComponentsBundle\Tests\Functional\TestBundle\Entity\DummyUploadable;
use Silverback\ApiComponentsBundle\Tests\Functional\TestBundle\Entity\DummyUploadableWithConstraints;
use Silverback\ApiComponentsBundle\Tests\Helper\HealthCheck\Content\ContentHealthDatabaseTestCase;
use Silverback\ApiComponentsBundle\Validator\Constraints\UploadedImage;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\Validator\Validation;

class UploadableOrphanDeleterTest extends ContentHealthDatabaseTestCase
{
    private Filesystem $local;
    private Filesystem $publicUrlLocal;
    /** @var list<string> */
    private array $failingPaths = [];
    private UploadableHealthReportRepository $store;
    private AbstractLogger $logger;

    protected function setUp(): void
    {
        parent::setUp();
        $test = $this;
        $adapter = static fn () => new class($test) extends InMemoryFilesystemAdapter {
            public function __construct(private readonly UploadableOrphanDeleterTest $test)
            {
                parent::__construct();
            }

            public function delete(string $path): void
            {
                if ($this->test->deleteFails($path)) {
                    throw UnableToDeleteFile::atLocation($path, 'the filestore refused');
                }
                parent::delete($path);
            }
        };
        $this->local = new Filesystem($adapter());
        $this->publicUrlLocal = new Filesystem($adapter());
        $this->store = new UploadableHealthReportRepository($this->registry);
        $this->logger = new class extends AbstractLogger {
            /** @var list<array{string, string, array<string, mixed>}> */
            public array $records = [];

            public function log($level, \Stringable|string $message, array $context = []): void
            {
                $this->records[] = [(string) $level, (string) $message, $context];
            }
        };
    }

    public function deleteFails(string $path): bool
    {
        return \in_array($path, $this->failingPaths, true);
    }

    public function test_deleting_selected_paths_deletes_only_those_on_every_filesystem_the_fresh_scan_reports_them(): void
    {
        $this->old($this->local, 'a-0000000a.png');
        $this->old($this->publicUrlLocal, 'a-0000000a.png');
        $this->old($this->local, 'b-0000000b.png');

        $result = $this->deleter()->delete(['a-0000000a.png']);

        self::assertSame([['adapter' => 'local', 'path' => 'a-0000000a.png'], ['adapter' => 'public_url_local', 'path' => 'a-0000000a.png']], $result->deleted);
        self::assertSame([], $result->rejected);
        self::assertFalse($this->local->fileExists('a-0000000a.png'));
        self::assertFalse($this->publicUrlLocal->fileExists('a-0000000a.png'));
        self::assertTrue($this->local->fileExists('b-0000000b.png'));
    }

    public function test_deleting_all_deletes_everything_the_fresh_scan_reports_and_nothing_else(): void
    {
        $this->old($this->local, 'a-0000000a.png');
        $this->old($this->publicUrlLocal, 'b-0000000b.png');
        $this->local->write('new-00000005.png', 'new');
        $this->referenced('used.png');
        $this->old($this->local, 'used.png');

        $result = $this->deleter()->delete(null);

        self::assertSame([['adapter' => 'local', 'path' => 'a-0000000a.png'], ['adapter' => 'public_url_local', 'path' => 'b-0000000b.png']], $result->deleted);
        self::assertSame([], $result->rejected);
        self::assertTrue($this->local->fileExists('new-00000005.png'));
        self::assertTrue($this->local->fileExists('used.png'));
    }

    public function test_a_path_the_fresh_scan_does_not_report_is_rejected_and_kept(): void
    {
        $this->old($this->local, 'a-0000000a.png');
        $this->referenced('used.png');
        $this->old($this->local, 'used.png');
        $this->local->write('new-00000005.png', 'new');
        $this->referenced('missing.png');

        $result = $this->deleter()->delete(['used.png', 'new-00000005.png', 'missing.png', 'never-existed.png', 'used.png']);

        self::assertSame([], $result->deleted);
        self::assertSame([
            ['path' => 'used.png', 'reason' => UploadableOrphanDeleter::NOT_ORPHANED],
            ['path' => 'new-00000005.png', 'reason' => UploadableOrphanDeleter::NOT_ORPHANED],
            ['path' => 'missing.png', 'reason' => UploadableOrphanDeleter::NOT_FOUND],
            ['path' => 'never-existed.png', 'reason' => UploadableOrphanDeleter::NOT_FOUND],
        ], $result->rejected);
        self::assertTrue($this->local->fileExists('used.png'));
        self::assertTrue($this->local->fileExists('new-00000005.png'));
        self::assertTrue($this->local->fileExists('a-0000000a.png'));
    }

    public function test_an_unknown_file_is_never_deleted_by_all_and_is_rejected_as_unknown_when_named(): void
    {
        $this->old($this->local, 'logo.png');
        $this->old($this->local, 'a-0000000a.png');

        $all = $this->deleter()->delete(null);

        self::assertSame([['adapter' => 'local', 'path' => 'a-0000000a.png']], $all->deleted);
        self::assertSame([], $all->rejected);
        self::assertTrue($this->local->fileExists('logo.png'));

        $named = $this->deleter()->delete(['logo.png']);

        self::assertSame([], $named->deleted);
        self::assertSame([['path' => 'logo.png', 'reason' => UploadableOrphanDeleter::UNKNOWN]], $named->rejected);
        self::assertTrue($this->local->fileExists('logo.png'));
        self::assertSame([['adapter' => 'local', 'path' => 'logo.png']], $this->store->fetch()?->unknownFiles);
    }

    public function test_a_file_with_file_info_is_deleted_whatever_its_name(): void
    {
        $this->old($this->local, 'served.png');
        $this->entityManager->persist(new FileInfo('served.png', 'image/png', 1, 1, 1, null));
        $this->entityManager->flush();

        self::assertSame([['adapter' => 'local', 'path' => 'served.png']], $this->deleter()->delete(['served.png'])->deleted);
        self::assertFalse($this->local->fileExists('served.png'));
    }

    public function test_a_path_that_exists_only_on_the_second_filesystem_is_found(): void
    {
        $this->publicUrlLocal->write('new-00000005.png', 'new');

        self::assertSame([['path' => 'new-00000005.png', 'reason' => UploadableOrphanDeleter::NOT_ORPHANED]], $this->deleter()->delete(['new-00000005.png'])->rejected);
    }

    public function test_a_failed_delete_is_rejected_and_logged_and_the_others_still_proceed(): void
    {
        $this->old($this->local, 'a-0000000a.png');
        $this->old($this->local, 'b-0000000b.png');
        $this->old($this->local, 'c-0000000c.png');
        $this->failingPaths = ['b-0000000b.png'];

        $result = $this->deleter()->delete(null);

        self::assertSame([['adapter' => 'local', 'path' => 'a-0000000a.png'], ['adapter' => 'local', 'path' => 'c-0000000c.png']], $result->deleted);
        self::assertSame([['path' => 'b-0000000b.png', 'reason' => UploadableOrphanDeleter::DELETE_FAILED]], $result->rejected);
        self::assertTrue($this->local->fileExists('b-0000000b.png'));
        self::assertCount(1, $this->logger->records);
        [$level, , $context] = $this->logger->records[0];
        self::assertSame('error', $level);
        self::assertSame('b-0000000b.png', $context['path']);
        self::assertSame('local', $context['adapter']);
        self::assertInstanceOf(UnableToDeleteFile::class, $context['exception']);
    }

    public function test_a_failed_delete_without_a_logger_is_still_rejected(): void
    {
        $this->old($this->local, 'b-0000000b.png');
        $this->failingPaths = ['b-0000000b.png'];

        self::assertSame([['path' => 'b-0000000b.png', 'reason' => UploadableOrphanDeleter::DELETE_FAILED]], $this->deleter(false)->delete(null)->rejected);
    }

    public function test_a_deleted_file_takes_its_file_info_rows_with_it(): void
    {
        $this->old($this->local, 'a-0000000a.png');
        $this->entityManager->persist(new FileInfo('a-0000000a.png', 'image/png', 1, 1, 1, null));
        $this->entityManager->persist(new FileInfo('b-0000000b.png', 'image/png', 1, 1, 1, null));
        $this->entityManager->flush();

        $this->deleter()->delete(['a-0000000a.png']);

        self::assertSame(['b-0000000b.png'], $this->entityManager->getConnection()->fetchFirstColumn('SELECT path FROM ' . $this->entityManager->getClassMetadata(FileInfo::class)->getTableName()));
    }

    public function test_the_stored_report_is_the_fresh_scan_without_what_was_deleted(): void
    {
        $this->old($this->local, 'a-0000000a.png');
        $this->old($this->local, 'b-0000000b.png');
        $this->old($this->local, 'c-0000000c.png');
        $this->referenced('missing.png');
        $this->failingPaths = ['c-0000000c.png'];
        $this->store->save(new UploadableHealthReport(new \DateTimeImmutable('2020-01-01'), [['adapter' => 'local', 'path' => 'stale.png']]));
        $before = new \DateTimeImmutable();

        $this->deleter()->delete(['a-0000000a.png', 'c-0000000c.png']);
        $this->entityManager->clear();

        $report = $this->store->fetch();
        self::assertNotNull($report);
        self::assertGreaterThanOrEqual($before->getTimestamp(), $report->generatedAt->getTimestamp());
        self::assertSame([['adapter' => 'local', 'path' => 'b-0000000b.png'], ['adapter' => 'local', 'path' => 'c-0000000c.png']], $report->orphanedFiles);
        self::assertSame('missing.png', $report->missingFiles[0]['path']);
    }

    public function test_the_stored_report_keeps_the_fresh_scans_invalid_files_because_a_delete_never_touches_a_referenced_file(): void
    {
        $this->old($this->local, 'a-0000000a.png');
        $this->old($this->local, 'notes.txt');
        $invalid = new DummyUploadableWithConstraints();
        $invalid->setFilename('notes.txt');
        $this->persist($invalid);
        $this->entityManager->flush();

        $this->deleter()->delete(null);
        $this->entityManager->clear();

        $invalidFiles = $this->store->fetch()?->invalidFiles ?? [];
        self::assertCount(1, $invalidFiles);
        self::assertSame('notes.txt', $invalidFiles[0]['path']);
        self::assertTrue($this->local->fileExists('notes.txt'));
    }

    public function test_nothing_selected_still_stores_the_fresh_scan(): void
    {
        $this->old($this->local, 'a-0000000a.png');

        $result = $this->deleter()->delete([]);

        self::assertSame([], $result->deleted);
        self::assertSame([['adapter' => 'local', 'path' => 'a-0000000a.png']], $this->store->fetch()?->orphanedFiles);
    }

    private function old(Filesystem $filesystem, string $path): void
    {
        $filesystem->write($path, $path, [Config::OPTION_VISIBILITY => 'public', 'timestamp' => time() - 7200]);
    }

    private function referenced(string $path): void
    {
        $uploadable = new DummyUploadable();
        $uploadable->setFilename($path);
        $this->persist($uploadable);
        $this->entityManager->flush();
    }

    private function deleter(bool $withLogger = true): UploadableOrphanDeleter
    {
        $filesystemProvider = new FilesystemProvider(new ServiceLocator([
            'local' => fn () => $this->local,
            'public_url_local' => fn () => $this->publicUrlLocal,
        ]));
        $reader = new UploadableAttributeReader($this->registry, true);
        $fileManager = new UploadableFileManager(
            $this->registry,
            $reader,
            $filesystemProvider,
            $this->createStub(FlysystemDataLoader::class),
            new FileInfoCacheManager(new FileInfoRepository($this->registry)),
            new UploadableCacheControl(new FilesystemFactory(new ServiceLocator([])), null, null),
            null,
            null
        );
        $detector = new UploadableHealthChecker($this->registry, $reader, new PublishableAttributeReader($this->registry), $filesystemProvider, $this->iriConverter, new UploadableFileLister(), new UploadableFileNameMatcher(), new FileInfoRepository($this->registry), [], [], 3600, new UploadableConstraintScanner(Validation::createValidatorBuilder()->enableAttributeMapping()->getValidator(), new UploadLimits(UploadedImage::DEFAULT_MAX_PIXELS, null, [])));

        return new UploadableOrphanDeleter($detector, $fileManager, $filesystemProvider, $this->store, $withLogger ? $this->logger : null);
    }
}
