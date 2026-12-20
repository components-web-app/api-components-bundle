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

use Cwa\ApiBundle\Entity\Core\ComponentGroup;
use Cwa\ApiBundle\Fixture\CwaFixtureBuilder;
use Cwa\ApiBundle\Tests\Functional\FunctionalTestCase;
use Cwa\ApiBundle\Tests\Functional\TestBundle\Entity\DummyComponent;
use Cwa\ApiBundle\Tests\Functional\TestBundle\Entity\DummyUploadableAndPublishable;
use Cwa\ApiBundle\Tests\Functional\Trait\ConsoleTrait;
use Symfony\Component\HttpFoundation\File\File;

final class PurgeBinCommandTest extends FunctionalTestCase
{
    use ComponentBinTrait;
    use ConsoleTrait;

    public function test_what_has_been_binned_too_long_goes_for_good_with_everything_only_it_holds(): void
    {
        [$container, $child, $recent, $shared] = [new DummyComponent(), new DummyComponent(), new DummyComponent(), new DummyComponent()];
        self::buildSite(static function (CwaFixtureBuilder $cwa) use ($container, $child, $recent, $shared): void {
            $cwa->component($container)->group('outer')->add($child);
            self::addPage($cwa, 'home', $container, $recent, $shared);
            self::addPage($cwa, 'other', $shared);
        });
        $old = [self::positionOnPage($container, 'home'), self::positionOnPage($shared, 'home')];
        $kept = [self::positionOnPage($recent, 'home'), self::positionOnPage($shared, 'other')];
        array_walk($old, static fn (string $position) => self::binInDatabase($position, '-31 days'));
        self::binInDatabase($kept[0], '-29 days');
        $groups = self::countEntities(ComponentGroup::class);

        $tester = self::runConsoleCommand('cwa:api:purge-bin');

        self::assertSame([0, "Deleted 2 items from the bin.\n"], [$tester->getStatusCode(), $tester->getDisplay(true)]);
        foreach ([...$old, self::iriOf($container), self::iriOf($child)] as $iri) {
            self::assertResourceNotExists($iri);
        }
        foreach ([...$kept, self::iriOf($recent), self::iriOf($shared)] as $iri) {
            self::assertResourceExists($iri);
        }
        self::assertSame($groups - 1, self::countEntities(ComponentGroup::class));
    }

    public function test_a_component_binned_twice_goes_with_its_last_placement(): void
    {
        $component = new DummyComponent();
        self::buildSite(static function (CwaFixtureBuilder $cwa) use ($component): void {
            self::addPage($cwa, 'home', $component);
            self::addPage($cwa, 'other', $component);
        });
        foreach (['home', 'other'] as $page) {
            self::binInDatabase(self::positionOnPage($component, $page), '-60 days');
        }

        self::assertStringContainsString('Deleted 2 items', self::runConsoleCommand('cwa:api:purge-bin')->getDisplay());

        self::assertResourceNotExists(self::iriOf($component));
    }

    public function test_the_stored_file_of_a_component_goes_with_it_and_not_before(): void
    {
        $component = new DummyUploadableAndPublishable();
        $component->setPublishedAt(new \DateTime('-1 day'));
        $component->file = new File(__DIR__ . '/../assets/files/image.png');
        self::buildPage('home', $component);
        $path = $component->getFilename();
        $filesystem = static::getContainer()->get('cwa_api.flysystem.filesystem_provider')->getFilesystem('local');
        self::binInDatabase(self::positionOnPage($component, 'home'), '-31 days');
        self::assertTrue($filesystem->fileExists($path));

        self::runConsoleCommand('cwa:api:purge-bin');

        self::assertFalse($filesystem->fileExists($path));
    }
}
