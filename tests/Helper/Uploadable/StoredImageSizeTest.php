<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Tests\Helper\Uploadable;

use League\Flysystem\Filesystem;
use League\Flysystem\FilesystemOperator;
use League\Flysystem\InMemory\InMemoryFilesystemAdapter;
use PHPUnit\Framework\TestCase;
use Silverback\ApiComponentsBundle\Helper\Uploadable\StoredImageSize;

class StoredImageSizeTest extends TestCase
{
    private const string ASSETS = __DIR__ . '/../../Functional/assets/files/';

    public function test_an_images_width_and_height_are_read_from_a_stream_without_reading_the_object_into_memory(): void
    {
        $inner = new Filesystem(new InMemoryFilesystemAdapter());
        $inner->write('image.png', (string) file_get_contents(self::ASSETS . 'image.png'));
        $streams = [];
        $filesystem = $this->createMock(FilesystemOperator::class);
        $filesystem->expects(self::never())->method('read');
        $filesystem->method('readStream')->willReturnCallback(static function (string $path) use ($inner, &$streams) {
            return $streams[] = $inner->readStream($path);
        });

        self::assertSame([500, 715], StoredImageSize::read($filesystem, 'image.png'));
        self::assertCount(1, $streams);
        self::assertFalse(\is_resource($streams[0]));
    }

    public function test_a_file_that_is_not_a_raster_image_has_no_size(): void
    {
        $filesystem = new Filesystem(new InMemoryFilesystemAdapter());
        $filesystem->write('notes.txt', 'not an image');

        self::assertNull(StoredImageSize::read($filesystem, 'notes.txt'));
    }

    public function test_an_image_with_no_width_or_no_height_has_no_size(): void
    {
        $filesystem = new Filesystem(new InMemoryFilesystemAdapter());
        $filesystem->write('no-width.png', self::pngHeader(0, 10));
        $filesystem->write('no-height.png', self::pngHeader(10, 0));
        $filesystem->write('header.png', self::pngHeader(10, 20));

        self::assertNull(StoredImageSize::read($filesystem, 'no-width.png'));
        self::assertNull(StoredImageSize::read($filesystem, 'no-height.png'));
        self::assertSame([10, 20], StoredImageSize::read($filesystem, 'header.png'));
    }

    public function test_the_reader_is_given_a_local_copy_that_is_removed_with_the_stream_closed_even_when_it_throws(): void
    {
        $inner = new Filesystem(new InMemoryFilesystemAdapter());
        $inner->write('notes.txt', 'some notes');
        $streams = [];
        $filesystem = $this->createStub(FilesystemOperator::class);
        $filesystem->method('readStream')->willReturnCallback(static function (string $path) use ($inner, &$streams) {
            return $streams[] = $inner->readStream($path);
        });
        $localPaths = [];

        self::assertSame('some notes', StoredImageSize::fromLocalCopy($filesystem, 'notes.txt', static function (string $localPath) use (&$localPaths): string {
            $localPaths[] = $localPath;

            return (string) file_get_contents($localPath);
        }));
        try {
            StoredImageSize::fromLocalCopy($filesystem, 'notes.txt', static function (string $localPath) use (&$localPaths): never {
                $localPaths[] = $localPath;

                throw new \LogicException('The reader failed.');
            });
            self::fail('The reader\'s exception was not rethrown.');
        } catch (\LogicException $exception) {
            self::assertSame('The reader failed.', $exception->getMessage());
        }

        self::assertCount(2, $streams);
        self::assertFalse(\is_resource($streams[0]));
        self::assertFalse(\is_resource($streams[1]));
        self::assertCount(2, $localPaths);
        self::assertFileDoesNotExist($localPaths[0]);
        self::assertFileDoesNotExist($localPaths[1]);
    }

    private static function pngHeader(int $width, int $height): string
    {
        return "\x89PNG\r\n\x1a\n" . pack('N', 13) . 'IHDR' . pack('NN', $width, $height) . str_repeat("\0", 20);
    }
}
