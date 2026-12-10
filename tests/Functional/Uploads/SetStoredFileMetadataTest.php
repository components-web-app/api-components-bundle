<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Tests\Functional\Uploads;

use Silverback\ApiComponentsBundle\Tests\Functional\FunctionalTestCase;
use Silverback\ApiComponentsBundle\Tests\Functional\TestBundle\Entity\DummyUploadableWithImagineFilters;
use Silverback\ApiComponentsBundle\Tests\Functional\Trait\ConsoleTrait;
use Symfony\Component\Console\Output\OutputInterface;

final class SetStoredFileMetadataTest extends FunctionalTestCase
{
    use ConsoleTrait;
    use UploadsAreaTrait;

    private const string COMMAND = 'silverback:api-components:stored-files:set-metadata';

    public function test_every_stored_original_and_variant_is_written_back_unchanged_in_content(): void
    {
        static::bootKernel();
        self::emptyUploadFilestores();
        $resource = self::createUploadable(new DummyUploadableWithImagineFilters());
        $path = (string) $resource->getFilename();
        $original = self::filesystem()->read($path);
        self::runConsoleCommand('silverback:api-components:imagine:generate');

        $tester = self::runConsoleCommand(self::COMMAND, [], OutputInterface::VERBOSITY_VERBOSE);

        self::assertSame(0, $tester->getStatusCode(), $tester->getDisplay());
        self::assertStringContainsString(\sprintf('  updated: %s (thumbnail)', $path), $tester->getDisplay());
        self::assertStringContainsString("Written: 4\nMissing: 0\nFailed: 0\n", $tester->getDisplay());
        self::assertSame($original, self::filesystem()->read($path));
        self::assertSame(1, self::countFileInfoRows('thumbnail'));
    }

    public function test_a_dry_run_counts_the_files_and_a_missing_original_is_reported(): void
    {
        static::bootKernel();
        self::emptyUploadFilestores();
        $resource = self::createUploadable(new DummyUploadableWithImagineFilters());
        self::filesystem()->delete((string) $resource->getFilename());

        $tester = self::runConsoleCommand(self::COMMAND, ['--dry-run' => true]);

        self::assertSame(0, $tester->getStatusCode(), $tester->getDisplay());
        self::assertSame("To write: 0\nMissing: 1\nFailed: 0\n", $tester->getDisplay());
    }
}
