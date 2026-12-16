<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Tests\Command\StoredFileMetadata;

use League\Flysystem\Filesystem;
use League\Flysystem\GoogleCloudStorage\GoogleCloudStorageAdapter;
use League\Flysystem\UnableToReadFile;
use Liip\ImagineBundle\Imagine\Cache\SignerInterface;
use Liip\ImagineBundle\Imagine\Filter\FilterConfiguration;
use Psr\Log\AbstractLogger;
use Silverback\ApiComponentsBundle\AttributeReader\UploadableAttributeReader;
use Silverback\ApiComponentsBundle\Command\StoredFileMetadata\StoredFileMetadataResult;
use Silverback\ApiComponentsBundle\Command\StoredFileMetadata\StoredFileMetadataRewriter;
use Silverback\ApiComponentsBundle\Command\StoredFileMetadata\StoredFileMetadataStatus;
use Silverback\ApiComponentsBundle\Flysystem\FilesystemFactory;
use Silverback\ApiComponentsBundle\Flysystem\FilesystemProvider;
use Silverback\ApiComponentsBundle\Helper\Uploadable\UploadableCacheControl;
use Silverback\ApiComponentsBundle\Imagine\CacheManager;
use Silverback\ApiComponentsBundle\Imagine\FlysystemCacheResolver;
use Silverback\ApiComponentsBundle\Tests\Functional\TestBundle\Entity\DummyMultipleUploadable;
use Silverback\ApiComponentsBundle\Tests\Functional\TestBundle\Entity\DummyUploadable;
use Silverback\ApiComponentsBundle\Tests\Functional\TestBundle\Entity\DummyUploadableAndPublishable;
use Silverback\ApiComponentsBundle\Tests\Functional\TestBundle\Entity\DummyUploadableWithImagineFilters;
use Silverback\ApiComponentsBundle\Tests\Helper\OrphanedResource\OrphanedResourceDatabaseTestCase;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\Routing\RouterInterface;

require_once __DIR__ . '/../../Flysystem/cloud_adapter_stubs.php';

class StoredFileMetadataRewriterTest extends OrphanedResourceDatabaseTestCase
{
    private const string ORIGINAL = 'public, max-age=31536000, immutable';
    private const string IMAGINE = 'public, max-age=2592000';

    private FailingGoogleCloudStorageAdapter $uploads;
    private FailingGoogleCloudStorageAdapter $variants;
    private Filesystem $uploadsFilesystem;
    private Filesystem $variantsFilesystem;
    private UploadableCacheControl $cacheControl;
    private CacheManager $cacheManager;

    protected function setUp(): void
    {
        parent::setUp();
        $this->uploads = new FailingGoogleCloudStorageAdapter();
        $this->variants = new FailingGoogleCloudStorageAdapter();
        $factory = new FilesystemFactory(new ServiceLocator([
            'local' => fn () => $this->uploads,
            'cache' => fn () => $this->variants,
        ]));
        $this->uploadsFilesystem = $factory->create('local');
        $this->variantsFilesystem = $factory->create('cache');
        $this->cacheControl = new UploadableCacheControl($factory, self::ORIGINAL, self::IMAGINE);
        $filterConfiguration = new FilterConfiguration([
            'thumbnail' => ['filters' => []],
            'square_thumbnail' => ['filters' => []],
            'webp_thumbnail' => ['format' => 'webp', 'filters' => []],
        ]);
        $this->cacheManager = new CacheManager(
            $filterConfiguration,
            $this->createStub(RouterInterface::class),
            $this->createStub(SignerInterface::class),
            new EventDispatcher(),
        );
        $this->cacheManager->addResolver('default', new FlysystemCacheResolver($this->variantsFilesystem, '/', 'media/cache', 'public', $filterConfiguration, $this->cacheControl));
    }

    public function test_every_uploadable_class_that_can_hold_rows_is_listed_once(): void
    {
        $classes = $this->rewriter()->uploadableClasses();

        self::assertContains(DummyUploadable::class, $classes);
        self::assertContains(DummyUploadableAndPublishable::class, $classes);
        self::assertNotContains(\Silverback\ApiComponentsBundle\Entity\Core\AbstractComponent::class, $classes);
        self::assertNotContains(\Silverback\ApiComponentsBundle\Entity\Core\Page::class, $classes);
        self::assertSame(array_values(array_unique($classes)), $classes);
    }

    public function test_each_original_is_written_back_from_its_own_content_with_the_disposition_of_its_type_and_the_cache_control_of_its_field(): void
    {
        $object = new DummyMultipleUploadable();
        $object->setFilename('drawing-1a2b3c4d.svg');
        $object->previewFilename = 'preview-1a2b3c4d.png';
        $this->persist($object);
        $this->entityManager->flush();
        $this->uploadsFilesystem->write('drawing-1a2b3c4d.svg', $svg = '<svg xmlns="http://www.w3.org/2000/svg" width="1" height="1"/>');
        $this->uploadsFilesystem->write('preview-1a2b3c4d.png', $png = self::png());
        $this->uploads->writes = [];

        $results = $this->results($this->rewriter()->rewrite([DummyMultipleUploadable::class], false, 50));

        self::assertSame([
            [DummyMultipleUploadable::class, 'file', 'drawing-1a2b3c4d.svg', null, StoredFileMetadataStatus::Updated],
            [DummyMultipleUploadable::class, 'preview', 'preview-1a2b3c4d.png', null, StoredFileMetadataStatus::Updated],
        ], $results);
        self::assertSame($svg, $this->uploadsFilesystem->read('drawing-1a2b3c4d.svg'));
        self::assertSame($png, $this->uploadsFilesystem->read('preview-1a2b3c4d.png'));
        self::assertSame(['contentType' => 'image/svg+xml', 'cacheControl' => self::ORIGINAL, 'contentDisposition' => 'attachment'], $this->uploads->writes['drawing-1a2b3c4d.svg']->get('metadata'));
        self::assertSame('image/svg+xml', $this->uploads->writes['drawing-1a2b3c4d.svg']->get('mimetype'));
        self::assertSame(['contentType' => 'image/png', 'cacheControl' => self::ORIGINAL, 'contentDisposition' => 'inline'], $this->uploads->writes['preview-1a2b3c4d.png']->get('metadata'));
    }

    public function test_a_stored_variant_is_written_back_through_its_resolver_with_its_own_type_and_the_imagine_cache_control_of_its_source_field(): void
    {
        $object = new DummyMultipleUploadable();
        $object->previewFilename = 'preview-1a2b3c4d.png';
        $this->persist($object);
        $this->entityManager->flush();
        $this->uploadsFilesystem->write('preview-1a2b3c4d.png', self::png());
        $this->variantsFilesystem->write('media/cache/thumbnail/preview-1a2b3c4d.png', $variant = self::png());
        $this->variants->writes = [];

        $results = $this->results($this->rewriter()->rewrite([], false, 50));

        self::assertSame([
            [DummyMultipleUploadable::class, 'preview', 'preview-1a2b3c4d.png', null, StoredFileMetadataStatus::Updated],
            [DummyMultipleUploadable::class, 'preview', 'preview-1a2b3c4d.png', 'thumbnail', StoredFileMetadataStatus::Updated],
        ], $results);
        self::assertSame($variant, $this->variantsFilesystem->read('media/cache/thumbnail/preview-1a2b3c4d.png'));
        $config = $this->variants->writes['media/cache/thumbnail/preview-1a2b3c4d.png'];
        self::assertSame(['cacheControl' => 'public, max-age=60', 'contentDisposition' => 'inline'], $config->get('metadata'));
        self::assertSame('image/png', $config->get('mimetype'));
        self::assertSame('public', $config->get('visibility'));
        self::assertSame(self::IMAGINE, $this->cacheControl->forVariantOf('preview-1a2b3c4d.png'));
    }

    public function test_the_filters_of_the_object_are_rewritten_and_a_variant_that_is_not_stored_is_left_alone_unreported(): void
    {
        $object = new DummyUploadableWithImagineFilters();
        $object->setFilename('photo-1a2b3c4d.png');
        $this->persist($object);
        $this->entityManager->flush();
        $this->uploadsFilesystem->write('photo-1a2b3c4d.png', self::png());
        $this->variantsFilesystem->write('media/cache/webp_thumbnail/photo-1a2b3c4d.webp', self::png());
        $this->variants->writes = [];

        $results = $this->results($this->rewriter()->rewrite([DummyUploadableWithImagineFilters::class], false, 50));

        self::assertSame([
            [DummyUploadableWithImagineFilters::class, 'file', 'photo-1a2b3c4d.png', null, StoredFileMetadataStatus::Updated],
            [DummyUploadableWithImagineFilters::class, 'file', 'photo-1a2b3c4d.png', 'webp_thumbnail', StoredFileMetadataStatus::Updated],
        ], $results);
        self::assertSame(['media/cache/webp_thumbnail/photo-1a2b3c4d.webp'], array_keys($this->variants->writes));
        self::assertSame(['cacheControl' => self::IMAGINE, 'contentDisposition' => 'inline'], $this->variants->writes['media/cache/webp_thumbnail/photo-1a2b3c4d.webp']->get('metadata'));
    }

    public function test_an_original_that_is_not_a_raster_image_has_no_variants_read(): void
    {
        $object = new DummyUploadableWithImagineFilters();
        $object->setFilename('drawing-1a2b3c4d.svg');
        $this->persist($object);
        $this->entityManager->flush();
        $this->uploadsFilesystem->write('drawing-1a2b3c4d.svg', '<svg xmlns="http://www.w3.org/2000/svg"/>');
        $this->variantsFilesystem->write('media/cache/thumbnail/drawing-1a2b3c4d.svg', '<svg xmlns="http://www.w3.org/2000/svg"/>');
        $this->variants->writes = [];

        $results = $this->results($this->rewriter()->rewrite([DummyUploadableWithImagineFilters::class], false, 50));

        self::assertSame([[DummyUploadableWithImagineFilters::class, 'file', 'drawing-1a2b3c4d.svg', null, StoredFileMetadataStatus::Updated]], $results);
        self::assertSame([], $this->variants->writes);
    }

    public function test_an_original_that_is_not_an_image_has_no_variants_read(): void
    {
        $object = new DummyUploadableWithImagineFilters();
        $object->setFilename('page-1a2b3c4d.html');
        $this->persist($object);
        $this->entityManager->flush();
        $this->uploadsFilesystem->write('page-1a2b3c4d.html', '<html><body>x</body></html>');
        $this->variantsFilesystem->write('media/cache/thumbnail/page-1a2b3c4d.html', self::png());
        $this->variants->writes = [];

        $results = $this->results($this->rewriter()->rewrite([DummyUploadableWithImagineFilters::class], false, 50));

        self::assertSame([[DummyUploadableWithImagineFilters::class, 'file', 'page-1a2b3c4d.html', null, StoredFileMetadataStatus::Updated]], $results);
        self::assertSame('attachment', $this->uploads->writes['page-1a2b3c4d.html']->get('metadata')['contentDisposition']);
        self::assertSame([], $this->variants->writes);
    }

    public function test_without_imagine_only_the_originals_are_written(): void
    {
        $object = new DummyMultipleUploadable();
        $object->previewFilename = 'preview-1a2b3c4d.png';
        $this->persist($object);
        $this->entityManager->flush();
        $this->uploadsFilesystem->write('preview-1a2b3c4d.png', self::png());
        $this->variantsFilesystem->write('media/cache/thumbnail/preview-1a2b3c4d.png', self::png());
        $this->variants->writes = [];

        $results = $this->results($this->rewriter(null)->rewrite([DummyMultipleUploadable::class], false, 50));

        self::assertSame([[DummyMultipleUploadable::class, 'preview', 'preview-1a2b3c4d.png', null, StoredFileMetadataStatus::Updated]], $results);
        self::assertSame([], $this->variants->writes);
    }

    public function test_a_dry_run_reports_what_it_would_write_and_writes_nothing(): void
    {
        $object = new DummyMultipleUploadable();
        $object->previewFilename = 'preview-1a2b3c4d.png';
        $this->persist($object);
        $this->entityManager->flush();
        $this->uploadsFilesystem->write('preview-1a2b3c4d.png', self::png());
        $this->variantsFilesystem->write('media/cache/thumbnail/preview-1a2b3c4d.png', self::png());
        $this->uploads->writes = [];
        $this->variants->writes = [];

        $results = $this->results($this->rewriter()->rewrite([DummyMultipleUploadable::class], true, 50));

        self::assertSame([
            [DummyMultipleUploadable::class, 'preview', 'preview-1a2b3c4d.png', null, StoredFileMetadataStatus::Pending],
            [DummyMultipleUploadable::class, 'preview', 'preview-1a2b3c4d.png', 'thumbnail', StoredFileMetadataStatus::Pending],
        ], $results);
        self::assertSame([], $this->uploads->writes);
        self::assertSame([], $this->variants->writes);
    }

    public function test_a_missing_original_is_reported_and_its_variants_are_not_read(): void
    {
        $object = new DummyMultipleUploadable();
        $object->previewFilename = 'preview-1a2b3c4d.png';
        $this->persist($object);
        $this->entityManager->flush();
        $this->variantsFilesystem->write('media/cache/thumbnail/preview-1a2b3c4d.png', self::png());
        $this->variants->writes = [];

        $results = $this->results($this->rewriter()->rewrite([DummyMultipleUploadable::class], false, 50));

        self::assertSame([[DummyMultipleUploadable::class, 'preview', 'preview-1a2b3c4d.png', null, StoredFileMetadataStatus::Missing]], $results);
        self::assertSame([], $this->uploads->writes);
        self::assertSame([], $this->variants->writes);
    }

    public function test_a_path_held_by_two_rows_is_written_once(): void
    {
        foreach ([1, 2] as $ignored) {
            $object = new DummyUploadable();
            $object->setFilename('shared-1a2b3c4d.png');
            $this->persist($object);
        }
        $other = new DummyUploadable();
        $other->setFilename('other-1a2b3c4d.png');
        $this->persist($other);
        $this->entityManager->flush();
        $this->uploadsFilesystem->write('shared-1a2b3c4d.png', self::png());
        $this->uploadsFilesystem->write('other-1a2b3c4d.png', self::png());

        $results = $this->results($this->rewriter()->rewrite([DummyUploadable::class], false, 50));

        self::assertSame([
            [DummyUploadable::class, 'file', 'other-1a2b3c4d.png', null, StoredFileMetadataStatus::Updated],
            [DummyUploadable::class, 'file', 'shared-1a2b3c4d.png', null, StoredFileMetadataStatus::Updated],
        ], $results);
    }

    public function test_rows_are_read_in_batches_until_none_are_left(): void
    {
        foreach (['a', 'b', 'c'] as $name) {
            $object = new DummyUploadable();
            $object->setFilename($name . '-1a2b3c4d.png');
            $this->persist($object);
            $this->uploadsFilesystem->write($name . '-1a2b3c4d.png', self::png());
        }
        $this->entityManager->flush();

        foreach ([1, 2, 3] as $batchSize) {
            $results = $this->results($this->rewriter()->rewrite([DummyUploadable::class], true, $batchSize));

            self::assertSame(['a-1a2b3c4d.png', 'b-1a2b3c4d.png', 'c-1a2b3c4d.png'], array_column($results, 2), 'batch size ' . $batchSize);
            self::assertSame(0, $this->entityManager->getUnitOfWork()->size(), 'batch size ' . $batchSize);
        }
    }

    public function test_a_row_with_an_empty_path_is_skipped(): void
    {
        $object = new DummyUploadable();
        $object->setFilename('');
        $this->persist($object);
        $this->entityManager->flush();

        self::assertSame([], $this->results($this->rewriter()->rewrite([DummyUploadable::class], false, 50)));
    }

    public function test_a_class_filter_takes_its_subclasses_and_leaves_out_every_other_class(): void
    {
        $plain = new DummyUploadable();
        $plain->setFilename('plain-1a2b3c4d.png');
        $this->persist($plain);
        $multiple = new DummyMultipleUploadable();
        $multiple->setFilename('multiple-1a2b3c4d.png');
        $this->persist($multiple);
        $this->entityManager->flush();
        $this->uploadsFilesystem->write('plain-1a2b3c4d.png', self::png());
        $this->uploadsFilesystem->write('multiple-1a2b3c4d.png', self::png());

        self::assertSame(['plain-1a2b3c4d.png'], array_column($this->results($this->rewriter()->rewrite([DummyUploadable::class], true, 50)), 2));
        self::assertSame(['multiple-1a2b3c4d.png', 'plain-1a2b3c4d.png'], array_column($this->results($this->rewriter()->rewrite([], true, 50)), 2));
        self::assertSame(['multiple-1a2b3c4d.png', 'plain-1a2b3c4d.png'], array_column($this->results($this->rewriter()->rewrite([\stdClass::class, DummyUploadable::class, DummyMultipleUploadable::class], true, 50)), 2));
    }

    public function test_an_original_that_cannot_be_read_is_reported_and_logged_and_the_next_file_is_still_written(): void
    {
        foreach (['broken', 'fine'] as $name) {
            $object = new DummyUploadable();
            $object->setFilename($name . '-1a2b3c4d.png');
            $this->persist($object);
            $this->uploadsFilesystem->write($name . '-1a2b3c4d.png', self::png());
        }
        $this->entityManager->flush();
        $this->uploads->writes = [];
        $this->uploads->failingReads['broken-1a2b3c4d.png'] = true;
        $logger = self::logger();

        $results = $this->results($this->rewriter($this->cacheManager, $logger)->rewrite([DummyUploadable::class], false, 50));

        self::assertSame([
            [DummyUploadable::class, 'file', 'broken-1a2b3c4d.png', null, StoredFileMetadataStatus::Failed],
            [DummyUploadable::class, 'file', 'fine-1a2b3c4d.png', null, StoredFileMetadataStatus::Updated],
        ], $results);
        self::assertSame([['error', 'The metadata of "broken-1a2b3c4d.png" could not be set: Unable to read file from location: broken-1a2b3c4d.png. cannot read', 'broken-1a2b3c4d.png', null, UnableToReadFile::class]], $logger->records);
        self::assertSame(['fine-1a2b3c4d.png'], array_keys($this->uploads->writes));
    }

    public function test_a_variant_that_cannot_be_read_is_reported_and_logged_and_the_next_variant_is_still_written(): void
    {
        $object = new DummyUploadableWithImagineFilters();
        $object->setFilename('photo-1a2b3c4d.png');
        $this->persist($object);
        $this->entityManager->flush();
        $this->uploadsFilesystem->write('photo-1a2b3c4d.png', self::png());
        $this->variantsFilesystem->write('media/cache/thumbnail/photo-1a2b3c4d.png', self::png());
        $this->variantsFilesystem->write('media/cache/square_thumbnail/photo-1a2b3c4d.png', self::png());
        $this->variants->writes = [];
        $this->variants->failingReads['media/cache/thumbnail/photo-1a2b3c4d.png'] = true;
        $logger = self::logger();

        $results = $this->results($this->rewriter($this->cacheManager, $logger)->rewrite([DummyUploadableWithImagineFilters::class], false, 50));

        self::assertSame([
            [DummyUploadableWithImagineFilters::class, 'file', 'photo-1a2b3c4d.png', null, StoredFileMetadataStatus::Updated],
            [DummyUploadableWithImagineFilters::class, 'file', 'photo-1a2b3c4d.png', 'square_thumbnail', StoredFileMetadataStatus::Updated],
            [DummyUploadableWithImagineFilters::class, 'file', 'photo-1a2b3c4d.png', 'thumbnail', StoredFileMetadataStatus::Failed],
        ], $results);
        self::assertSame([['error', 'The metadata of "photo-1a2b3c4d.png" (imagine filter "thumbnail") could not be set: Unable to read file from location: media/cache/thumbnail/photo-1a2b3c4d.png. cannot read', 'photo-1a2b3c4d.png', 'thumbnail', UnableToReadFile::class]], $logger->records);
        self::assertSame(['media/cache/square_thumbnail/photo-1a2b3c4d.png'], array_keys($this->variants->writes));
    }

    public function test_a_failure_needs_no_logger(): void
    {
        $object = new DummyUploadable();
        $object->setFilename('broken-1a2b3c4d.png');
        $this->persist($object);
        $this->entityManager->flush();
        $this->uploadsFilesystem->write('broken-1a2b3c4d.png', self::png());
        $this->uploads->failingReads['broken-1a2b3c4d.png'] = true;

        $results = $this->results($this->rewriter($this->cacheManager, null)->rewrite([DummyUploadable::class], false, 50));

        self::assertSame([[DummyUploadable::class, 'file', 'broken-1a2b3c4d.png', null, StoredFileMetadataStatus::Failed]], $results);
    }

    private function rewriter(?CacheManager $cacheManager = null, ?AbstractLogger $logger = null): StoredFileMetadataRewriter
    {
        return new StoredFileMetadataRewriter(
            $this->registry,
            new UploadableAttributeReader($this->registry, true),
            new FilesystemProvider(new ServiceLocator(['local' => fn () => $this->uploadsFilesystem])),
            $this->cacheControl,
            \func_num_args() ? $cacheManager : $this->cacheManager,
            $logger,
        );
    }

    /**
     * @param iterable<StoredFileMetadataResult> $results
     *
     * @return list<array{string, string, string, ?string, StoredFileMetadataStatus}>
     */
    private function results(iterable $results): array
    {
        $rows = [];
        foreach ($results as $result) {
            $rows[] = [$result->class, $result->field, $result->path, $result->filter, $result->status];
        }
        usort($rows, static fn (array $a, array $b): int => [$a[0], $a[2], $a[3] ?? ''] <=> [$b[0], $b[2], $b[3] ?? '']);

        return $rows;
    }

    private static function png(): string
    {
        $image = imagecreatetruecolor(2, 2);
        ob_start();
        imagepng($image);

        return (string) ob_get_clean();
    }

    private static function logger(): AbstractLogger
    {
        return new class extends AbstractLogger {
            /** @var list<array{string, string, string, ?string, class-string}> */
            public array $records = [];

            public function log($level, \Stringable|string $message, array $context = []): void
            {
                $this->records[] = [(string) $level, (string) $message, $context['path'], $context['filter'], $context['exception']::class];
            }
        };
    }
}

class FailingGoogleCloudStorageAdapter extends GoogleCloudStorageAdapter
{
    /** @var array<string, true> */
    public array $failingReads = [];

    public function read(string $path): string
    {
        if (isset($this->failingReads[$path])) {
            throw UnableToReadFile::fromLocation($path, 'cannot read');
        }

        return parent::read($path);
    }

    public function readStream(string $path)
    {
        if (isset($this->failingReads[$path])) {
            throw UnableToReadFile::fromLocation($path, 'cannot read');
        }

        return parent::readStream($path);
    }
}
