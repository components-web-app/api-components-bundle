<?php

/*
 * This file is part of the CWA API Bundle
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Cwa\ApiBundle\Tests\Model\Uploadable;

use Cwa\ApiBundle\Model\Uploadable\DataUriFile;
use PHPUnit\Framework\TestCase;

class DataUriFileTest extends TestCase
{
    private const string IMAGE = __DIR__ . '/../../Functional/assets/files/image.png';

    public function test_a_base64_data_uri_is_decoded_to_a_temporary_file_named_with_its_mime_types_extension(): void
    {
        $file = new DataUriFile('data:image/png;base64,' . base64_encode((string) file_get_contents(self::IMAGE)));

        try {
            self::assertSame(realpath(sys_get_temp_dir()), realpath($file->getPath()));
            self::assertMatchesRegularExpression('/^DataUriFile\w+\.png$/', $file->getFilename());
            self::assertFileEquals(self::IMAGE, $file->getPathname());
        } finally {
            @unlink($file->getPathname());
        }
    }

    public function test_a_url_encoded_data_uri_is_decoded_to_a_temporary_file_named_with_its_mime_types_extension(): void
    {
        $file = new DataUriFile('data:text/plain,' . rawurlencode('Hello, world'));

        try {
            self::assertSame(realpath(sys_get_temp_dir()), realpath($file->getPath()));
            self::assertMatchesRegularExpression('/^DataUriFile\w+\.txt$/', $file->getFilename());
            self::assertStringEqualsFile($file->getPathname(), 'Hello, world');
        } finally {
            @unlink($file->getPathname());
        }
    }

    public function test_a_mime_type_with_a_digit_is_accepted(): void
    {
        $file = new DataUriFile('data:video/mp4;base64,' . base64_encode('video'));

        try {
            self::assertStringEndsWith('.mp4', $file->getFilename());
            self::assertStringEqualsFile($file->getPathname(), 'video');
        } finally {
            @unlink($file->getPathname());
        }
    }
}
