<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Tests\Validator\StoredFile;

use League\Flysystem\Filesystem;
use League\Flysystem\FilesystemOperator;
use League\Flysystem\InMemory\InMemoryFilesystemAdapter;
use PHPUnit\Framework\TestCase;
use Silverback\ApiComponentsBundle\Helper\OrphanedFile\StoredFile;
use Silverback\ApiComponentsBundle\Validator\StoredFile\StoredFileStandIn;

class StoredFileStandInTest extends TestCase
{
    private const string ASSETS = __DIR__ . '/../../Functional/assets/files/';

    public function test_a_sized_stand_in_has_the_stored_size_name_and_type_and_reads_nothing(): void
    {
        $standIn = StoredFileStandIn::sized($this->cached('image/jpeg', 5000, 10, 20));

        self::assertSame(5000, filesize($standIn->getPathname()));
        self::assertSame('photo.jpg', $standIn->getClientOriginalName());
        self::assertSame('image/jpeg', $standIn->getMimeType());
        self::assertTrue($standIn->isValid());
        self::assertFalse(@getimagesize($standIn->getPathname()));
    }

    public function test_a_raster_image_with_cached_dimensions_is_measured_from_them_without_reading_the_object(): void
    {
        $standIn = StoredFileStandIn::measurable($this->cached('image/jpeg', 5000, 640, 480));

        self::assertSame(5000, filesize($standIn->getPathname()));
        self::assertSame([640, 480], \array_slice((array) getimagesize($standIn->getPathname()), 0, 2));
        self::assertSame('image/jpeg', $standIn->getMimeType());
    }

    public function test_a_raster_image_whose_row_holds_no_dimensions_cannot_be_measured(): void
    {
        $standIn = StoredFileStandIn::measurable($this->cached('image/png', 5000, null, null));

        self::assertSame(5000, filesize($standIn->getPathname()));
        self::assertFalse(@getimagesize($standIn->getPathname()));
    }

    public function test_an_svg_and_a_file_with_no_row_are_copied_from_the_object_and_the_stream_is_closed(): void
    {
        $inner = new Filesystem(new InMemoryFilesystemAdapter());
        $inner->write('photo.svg', (string) file_get_contents(self::ASSETS . 'image.svg'));
        $inner->write('photo.png', (string) file_get_contents(self::ASSETS . 'image.png'));
        $streams = [];
        $filesystem = $this->createStub(FilesystemOperator::class);
        $filesystem->method('mimeType')->willReturnCallback($inner->mimeType(...));
        $filesystem->method('fileSize')->willReturnCallback($inner->fileSize(...));
        $filesystem->method('readStream')->willReturnCallback(static function (string $path) use ($inner, &$streams) {
            return $streams[] = $inner->readStream($path);
        });

        foreach ([
            new StoredFile($filesystem, 'photo.svg', ['mimeType' => StoredFile::SVG_MIME_TYPE, 'fileSize' => 5000, 'width' => 1, 'height' => 1]),
            new StoredFile($filesystem, 'photo.png'),
        ] as $file) {
            $standIn = StoredFileStandIn::measurable($file);
            self::assertSame($inner->read($file->getPath()), file_get_contents($standIn->getPathname()));
        }
        self::assertCount(2, $streams);
        foreach ($streams as $stream) {
            self::assertFalse(\is_resource($stream));
        }
    }

    public function test_a_row_smaller_than_a_measurable_header_gets_a_header_just_long_enough_to_measure(): void
    {
        foreach ([1, 24, 25] as $size) {
            $standIn = StoredFileStandIn::measurable($this->cached('image/png', $size, 3, 4));

            self::assertSame(25, filesize($standIn->getPathname()), (string) $size);
            self::assertSame([3, 4], \array_slice((array) getimagesize($standIn->getPathname()), 0, 2), (string) $size);
        }
    }

    public function test_the_local_file_is_removed_with_the_stand_in(): void
    {
        $standIn = StoredFileStandIn::sized($this->cached('image/png', 10, 1, 1));
        $path = $standIn->getPathname();
        self::assertFileExists($path);

        unset($standIn);

        self::assertFileDoesNotExist($path);
    }

    private function cached(string $mimeType, int $size, ?int $width, ?int $height): StoredFile
    {
        $filesystem = $this->createMock(FilesystemOperator::class);
        $filesystem->expects(self::never())->method(self::anything());

        return new StoredFile($filesystem, 'nested/photo.jpg', ['mimeType' => $mimeType, 'fileSize' => $size, 'width' => $width, 'height' => $height]);
    }
}
