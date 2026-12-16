<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Tests\Fixture\Asset;

use League\Flysystem\Filesystem;
use League\Flysystem\InMemory\InMemoryFilesystemAdapter;
use PHPUnit\Framework\TestCase;
use Silverback\ApiComponentsBundle\Fixture\Asset\FixtureAssetManifest;
use Silverback\ApiComponentsBundle\Fixture\Asset\FixtureAssetPrunePlan;
use Silverback\ApiComponentsBundle\Fixture\Asset\FixtureAssetPruner;
use Silverback\ApiComponentsBundle\Fixture\Asset\FixtureAssetStore;

class FixtureAssetPrunerTest extends TestCase
{
    private const string A = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
    private const string B = 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';
    private const string C = 'cccccccccccccccccccccccccccccccccccccccccccccccccccccccccccccccc';
    private const string D = 'dddddddddddddddddddddddddddddddddddddddddddddddddddddddddddddddd';

    private string $directory;
    private Filesystem $filesystem;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/cwa-asset-pruner-' . bin2hex(random_bytes(6));
        mkdir($this->directory);
        $this->filesystem = new Filesystem(new InMemoryFilesystemAdapter());
        foreach ([self::A, self::B, self::C, self::D] as $hash) {
            $this->filesystem->write($hash, $hash);
        }
    }

    protected function tearDown(): void
    {
        array_map('unlink', glob($this->directory . '/*') ?: []);
        rmdir($this->directory);
    }

    public function test_a_local_store_loses_only_what_the_previous_manifest_named_and_no_manifest_names_now(): void
    {
        $this->writeManifest('Site', self::A, self::B, self::C);
        $this->writeManifest('Other', self::C);

        $plan = $this->plan('Site');

        self::assertTrue($plan->prunes());
        self::assertNull($plan->invalidManifest);
        self::assertSame([self::B], $plan->prune($this->manifest(self::A)));
        self::assertSame([self::A, self::C, self::D], $this->stored());
    }

    public function test_a_previous_hash_already_gone_from_the_store_is_not_reported(): void
    {
        $this->writeManifest('Site', self::A, self::B);
        $this->filesystem->delete(self::B);

        self::assertSame([self::A], $this->plan('Site')->prune($this->manifest()));
    }

    public function test_with_no_previous_manifest_nothing_is_pruned(): void
    {
        $this->writeManifest('Other', self::A);

        self::assertSame([], $this->plan('Site')->prune($this->manifest()));
        self::assertSame([self::A, self::B, self::C, self::D], $this->stored());
    }

    public function test_an_invalid_previous_manifest_prunes_nothing_and_says_so(): void
    {
        file_put_contents(FixtureAssetManifest::pathFor($this->directory, 'Site'), '{');
        $this->writeManifest('Other', self::A);

        $plan = $this->plan('Site');

        self::assertFalse($plan->prunes());
        self::assertSame('The previous asset manifest is not valid', $plan->invalidManifest);
        self::assertSame([], $plan->prune($this->manifest()));
        self::assertSame([self::A, self::B, self::C, self::D], $this->stored());
    }

    public function test_the_first_invalid_manifest_of_another_scaffold_is_named_and_nothing_is_pruned(): void
    {
        $this->writeManifest('Site', self::A);
        file_put_contents(FixtureAssetManifest::pathFor($this->directory, 'Beta'), '[]');
        file_put_contents(FixtureAssetManifest::pathFor($this->directory, 'Gamma'), '{');

        $plan = $this->plan('Site');

        self::assertSame(\sprintf('The fixture asset manifest %s is not valid', FixtureAssetManifest::pathFor($this->directory, 'Beta')), $plan->invalidManifest);
        self::assertSame([], $plan->prune($this->manifest()));
        self::assertSame([self::A, self::B, self::C, self::D], $this->stored());
    }

    public function test_an_invalid_previous_manifest_is_reported_before_another_one(): void
    {
        file_put_contents(FixtureAssetManifest::pathFor($this->directory, 'Site'), '{');
        file_put_contents(FixtureAssetManifest::pathFor($this->directory, 'Other'), '{');

        self::assertSame('The previous asset manifest is not valid', $this->plan('Site')->invalidManifest);
    }

    public function test_a_store_that_is_not_local_is_never_pruned_and_no_manifest_is_read(): void
    {
        $this->writeManifest('Site', self::A, self::B);
        file_put_contents(FixtureAssetManifest::pathFor($this->directory, 'Other'), '{');

        $plan = (new FixtureAssetPruner())->plan(new FixtureAssetStore($this->filesystem, '', false, 'bucket'), FixtureAssetManifest::pathFor($this->directory, 'Site'));

        self::assertFalse($plan->prunes());
        self::assertNull($plan->invalidManifest);
        self::assertSame([], $plan->prune($this->manifest()));
        self::assertSame([self::A, self::B, self::C, self::D], $this->stored());
    }

    private function plan(string $className): FixtureAssetPrunePlan
    {
        return (new FixtureAssetPruner())->plan(new FixtureAssetStore($this->filesystem, '', true, $this->directory), FixtureAssetManifest::pathFor($this->directory, $className));
    }

    private function writeManifest(string $className, string ...$hashes): void
    {
        file_put_contents(FixtureAssetManifest::pathFor($this->directory, $className), $this->manifest(...$hashes)->toJson());
    }

    private function manifest(string ...$hashes): FixtureAssetManifest
    {
        $manifest = new FixtureAssetManifest();
        foreach ($hashes as $hash) {
            $manifest->add($hash, $hash . '.png', 'image/png', 1, 'file');
        }

        return $manifest;
    }

    /**
     * @return list<string>
     */
    private function stored(): array
    {
        return (new FixtureAssetStore($this->filesystem, '', true, 'store'))->hashes();
    }
}
