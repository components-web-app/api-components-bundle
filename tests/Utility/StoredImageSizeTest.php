<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Tests\Utility;

use League\Flysystem\Filesystem;
use League\Flysystem\FilesystemOperator;
use League\Flysystem\InMemory\InMemoryFilesystemAdapter;
use PHPUnit\Framework\TestCase;
use Silverback\ApiComponentsBundle\Utility\StoredImageSize;

class StoredImageSizeTest extends TestCase
{
    private const string ASSETS = __DIR__ . '/../Functional/assets/files/';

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
}
