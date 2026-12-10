<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Tests\Functional\ChangeHistory;

use Silverback\ApiComponentsBundle\Helper\Uploadable\UploadableFileManager;
use Silverback\ApiComponentsBundle\Tests\Functional\FunctionalTestCase;
use Silverback\ApiComponentsBundle\Tests\Functional\TestBundle\Entity\DummyHtmlContent;
use Silverback\ApiComponentsBundle\Tests\Functional\TestBundle\Entity\DummyImageComponent;
use Silverback\ApiComponentsBundle\Tests\Functional\Trait\ApiRequestTrait;
use Silverback\ApiComponentsBundle\Tests\Functional\Trait\AuthenticationTrait;
use Silverback\ApiComponentsBundle\Tests\Functional\Trait\ResourceTrait;
use Silverback\ApiComponentsBundle\Tests\Functional\Trait\SiteTrait;
use Silverback\ApiComponentsBundle\Tests\Functional\Trait\UploadsTrait;

final class ChangeHistoryRestoreFilesTest extends FunctionalTestCase
{
    use ApiRequestTrait;
    use AuthenticationTrait;
    use ChangeHistoryTrait;
    use ResourceTrait;
    use SiteTrait;
    use UploadsTrait;

    private const array FILES = ['restorable' => false, 'reason' => 'not_kept', 'fields' => ['file']];

    public function test_restoring_a_version_of_a_resource_with_upload_fields_restores_its_other_fields_and_says_earlier_files_are_not_kept(): void
    {
        $client = self::createHistoryClient();
        self::loginAsAdmin($client);
        $component = self::iriOf(self::createRoutedPageWithComponent('/captioned', self::captionedFile('First', 'image.png'))['component']);
        self::clearHistory();
        static::rebootKernel();
        $version = self::versionBefore($component);
        self::requestJsonLd($client, 'PATCH', $component, ['caption' => 'Second', 'file' => self::dataUriOf('image.svg')]);
        self::assertResponseIsSuccessful();
        $entry = self::entriesFor($client, $component)[0];
        self::assertSame([['caption' => 'First'], ['caption' => 'Second']], [$entry['before'], $entry['after']]);
        $replaced = self::findByIri($component)->getFilename();

        self::assertSame(['changes' => ['caption' => ['now' => 'Second', 'restored' => 'First']], 'result' => 'live', 'files' => self::FILES], self::previewRestore($client, $version)->toArray());
        $response = self::restore($client, $version);

        self::assertSame(200, $response->getStatusCode(), $response->getContent(false));
        $body = $response->toArray();
        self::assertSame(['live', self::FILES, 'First'], [$body['result'], $body['files'], $body['resource']['caption']]);
        self::assertSame(['First', $replaced], [self::findByIri($component)->caption, self::findByIri($component)->getFilename()]);
    }

    public function test_a_version_whose_only_difference_is_a_file_has_nothing_to_restore_and_still_says_earlier_files_are_not_kept(): void
    {
        $client = self::createHistoryClient();
        self::loginAsAdmin($client);
        $component = self::iriOf(self::createRoutedPageWithComponent('/file-only', self::captionedFile('Caption', 'image.png'))['component']);
        self::clearHistory();
        static::rebootKernel();
        $version = self::versionBefore($component);
        self::requestJsonLd($client, 'PATCH', $component, ['file' => self::dataUriOf('image.svg')]);
        self::assertResponseIsSuccessful();
        self::assertCount(1, self::entriesFor($client, $component), 'Replacing a file is not recorded.');
        $replaced = self::findByIri($component)->getFilename();

        self::assertSame(['changes' => [], 'result' => 'live', 'files' => self::FILES], self::previewRestore($client, $version)->toArray());
        $response = self::restore($client, $version);

        self::assertSame(200, $response->getStatusCode(), $response->getContent(false));
        $body = $response->toArray();
        self::assertSame(['live', 'restore', null, self::FILES], [$body['result'], $body['entry']['kind'], $body['resource'], $body['files']]);
        self::assertSame(['Caption', $replaced], [self::findByIri($component)->caption, self::findByIri($component)->getFilename()]);
    }

    public function test_a_resource_with_no_upload_fields_has_no_file_notice(): void
    {
        $client = self::createHistoryClient();
        self::loginAsAdmin($client);
        $component = new DummyHtmlContent();
        $component->html = '<p>First</p>';
        $component = self::iriOf(self::createRoutedPageWithComponent('/no-files', $component)['component']);
        self::clearHistory();
        static::rebootKernel();
        $version = self::versionBefore($component);
        self::requestJsonLd($client, 'PATCH', $component, ['html' => '<p>Second</p>']);

        self::assertArrayNotHasKey('files', self::previewRestore($client, $version)->toArray());
        self::assertArrayNotHasKey('files', self::restore($client, $version)->toArray());
    }

    private static function captionedFile(string $caption, string $file): DummyImageComponent
    {
        $component = new DummyImageComponent();
        $component->caption = $caption;
        $component->file = self::assetFile($file);
        static::getContainer()->get(UploadableFileManager::class)->persistFiles($component);

        return $component;
    }
}
