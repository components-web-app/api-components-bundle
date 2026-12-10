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

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Silverback\ApiComponentsBundle\Utility\StoredFileDisposition;

class StoredFileDispositionTest extends TestCase
{
    public static function mimeTypes(): iterable
    {
        yield 'a PNG' => ['image/png', true];
        yield 'a JPEG' => ['image/jpeg', true];
        yield 'a GIF' => ['image/gif', true];
        yield 'a WebP' => ['image/webp', true];
        yield 'an AVIF' => ['image/avif', true];
        yield 'a HEIC' => ['image/heic', true];
        yield 'a HEIF' => ['image/heif', true];
        yield 'a raster type in capitals' => ['IMAGE/PNG', true];
        yield 'a raster type with a parameter' => ['image/png; charset=binary', true];
        yield 'a raster type with a space before its parameter' => ['image/jpeg ; q=1', true];
        yield 'a raster type with a leading space' => [' image/gif', true];
        yield 'an SVG' => ['image/svg+xml', false];
        yield 'HTML' => ['text/html', false];
        yield 'XHTML' => ['application/xhtml+xml', false];
        yield 'XML' => ['text/xml', false];
        yield 'a PDF' => ['application/pdf', false];
        yield 'plain text' => ['text/plain', false];
        yield 'an unknown type' => ['application/octet-stream', false];
        yield 'an empty type' => ['', false];
        yield 'a parameter naming a raster type' => ['text/html; image/png', false];
    }

    #[DataProvider('mimeTypes')]
    public function test_only_a_raster_image_is_served_inline(string $mimeType, bool $inline): void
    {
        self::assertSame($inline, StoredFileDisposition::isInline($mimeType));
        self::assertSame($inline ? 'inline' : 'attachment', StoredFileDisposition::disposition($mimeType, false));
    }

    #[DataProvider('mimeTypes')]
    public function test_a_forced_download_is_always_an_attachment(string $mimeType, bool $inline): void
    {
        self::assertSame($inline, StoredFileDisposition::isInline($mimeType));
        self::assertSame('attachment', StoredFileDisposition::disposition($mimeType, true));
    }

    public function test_the_policy_sandboxes_the_file_and_refuses_framing(): void
    {
        self::assertSame("sandbox; frame-ancestors 'none'", StoredFileDisposition::CONTENT_SECURITY_POLICY);
    }
}
