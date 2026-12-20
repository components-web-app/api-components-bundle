<?php

/*
 * This file is part of the CWA API Bundle
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Cwa\ApiBundle\Tests\Functional\ComponentBin;

use Cwa\ApiBundle\Tests\Functional\FunctionalTestCase;
use Cwa\ApiBundle\Tests\Functional\TestBundle\Entity\DummyNavigationLink;
use Cwa\ApiBundle\Tests\Functional\Trait\ConsoleTrait;

final class BinFixturesTest extends FunctionalTestCase
{
    use ComponentBinTrait;
    use ConsoleTrait;

    public function test_a_generated_scaffold_leaves_out_what_is_in_the_bin_and_says_so(): void
    {
        [$kept, $binned] = [new DummyNavigationLink(), new DummyNavigationLink()];
        [$kept->label, $binned->label] = ['Kept link', 'Binned link'];
        self::buildPage('home', $kept, $binned);
        self::binInDatabase(self::positionOnPage($binned, 'home'));
        $directory = sys_get_temp_dir() . '/cwa-bin-' . bin2hex(random_bytes(8));
        mkdir($directory);
        $output = $directory . '/BinScaffold.php';

        try {
            $tester = self::runConsoleCommand('cwa:api:generate-fixtures', ['--output' => $output]);

            self::assertSame(0, $tester->getStatusCode(), $tester->getDisplay());
            self::assertStringContainsString('could not be reproduced', $tester->getDisplay());
            self::assertStringContainsString('What is in the bin is left out (1 position).', $tester->getDisplay());
            $scaffold = (string) file_get_contents($output);
            self::assertStringContainsString('Kept link', $scaffold);
            self::assertStringNotContainsString('Binned link', $scaffold);
        } finally {
            array_map(unlink(...), glob($directory . '/*.php') ?: []);
            rmdir($directory);
        }
    }
}
