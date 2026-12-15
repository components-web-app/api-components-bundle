<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Tests\Helper\OrphanedFile;

use League\Flysystem\Filesystem;
use League\Flysystem\FilesystemOperator;
use League\Flysystem\InMemory\InMemoryFilesystemAdapter;
use PHPUnit\Framework\TestCase;
use Silverback\ApiComponentsBundle\Helper\OrphanedFile\StoredFile;

class StoredFileTest extends TestCase
{
    private const string ASSETS = __DIR__ . '/../../Functional/assets/files/';

    public function test_cached_file_info_is_used_without_reading_the_object(): void
    {
        $filesystem = $this->createMock(FilesystemOperator::class);
        $filesystem->expects(self::never())->method(self::anything());

        $file = new StoredFile($filesystem, 'nested/photo-0a1b2c3d.jpg', ['mimeType' => 'image/jpeg', 'fileSize' => 2048, 'width' => 640, 'height' => 480]);

        self::assertSame('nested/photo-0a1b2c3d.jpg', $file->getPath());
        self::assertSame('photo-0a1b2c3d.jpg', $file->getFilename());
        self::assertSame('image/jpeg', $file->getMimeType());
        self::assertSame(2048, $file->getSize());
        self::assertSame([640, 480], $file->getCachedDimensions());
        self::assertFalse($file->isSvg());
    }

    public function test_cached_file_info_without_both_dimensions_holds_none(): void
    {
        $filesystem = $this->createMock(FilesystemOperator::class);
        $filesystem->expects(self::never())->method(self::anything());

        self::assertFalse((new StoredFile($filesystem, 'a.pdf', ['mimeType' => 'application/pdf', 'fileSize' => 1, 'width' => null, 'height' => null]))->getCachedDimensions());
        self::assertFalse((new StoredFile($filesystem, 'a.png', ['mimeType' => 'image/png', 'fileSize' => 1, 'width' => 10, 'height' => null]))->getCachedDimensions());
        self::assertFalse((new StoredFile($filesystem, 'a.png', ['mimeType' => 'image/png', 'fileSize' => 1, 'width' => null, 'height' => 10]))->getCachedDimensions());
    }

    public function test_without_file_info_the_metadata_is_read_from_the_filesystem_once_and_no_dimensions_are_cached(): void
    {
        $inner = new Filesystem(new InMemoryFilesystemAdapter());
        $inner->write('image.png', (string) file_get_contents(self::ASSETS . 'image.png'));
        $filesystem = $this->createMock(FilesystemOperator::class);
        $filesystem->expects(self::once())->method('mimeType')->with('image.png')->willReturnCallback($inner->mimeType(...));
        $filesystem->expects(self::once())->method('fileSize')->with('image.png')->willReturnCallback($inner->fileSize(...));
        $filesystem->expects(self::never())->method('readStream');

        $file = new StoredFile($filesystem, 'image.png');

        self::assertSame('image/png', $file->getMimeType());
        self::assertSame('image/png', $file->getMimeType());
        self::assertSame(3467, $file->getSize());
        self::assertSame(3467, $file->getSize());
        self::assertNull($file->getCachedDimensions());
    }

    public function test_an_svg_is_an_svg_by_its_mime_type(): void
    {
        $filesystem = $this->createStub(FilesystemOperator::class);

        self::assertTrue((new StoredFile($filesystem, 'a.png', ['mimeType' => StoredFile::SVG_MIME_TYPE, 'fileSize' => 1, 'width' => null, 'height' => null]))->isSvg());
        self::assertFalse((new StoredFile($filesystem, 'a.svg', ['mimeType' => 'image/png', 'fileSize' => 1, 'width' => null, 'height' => null]))->isSvg());
    }

    public function test_the_stream_is_the_filesystems(): void
    {
        $filesystem = new Filesystem(new InMemoryFilesystemAdapter());
        $filesystem->write('a.txt', 'content');

        $stream = (new StoredFile($filesystem, 'a.txt'))->readStream();

        self::assertSame('content', stream_get_contents($stream));
    }
}
