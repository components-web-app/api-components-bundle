<?php

/*
 * This file is part of the CWA API Bundle
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Cwa\ApiBundle\Tests\Functional\ChangeHistory;

use Cwa\ApiBundle\Helper\Uploadable\UploadableFileManager;
use Cwa\ApiBundle\Tests\Functional\FunctionalTestCase;
use Cwa\ApiBundle\Tests\Functional\TestBundle\Entity\DummyHtmlContent;
use Cwa\ApiBundle\Tests\Functional\TestBundle\Entity\DummyImageComponent;
use Cwa\ApiBundle\Tests\Functional\TestBundle\Entity\DummyUploadableAndPublishable;
use Cwa\ApiBundle\Tests\Functional\Trait\ApiRequestTrait;
use Cwa\ApiBundle\Tests\Functional\Trait\AuthenticationTrait;
use Cwa\ApiBundle\Tests\Functional\Trait\ResourceTrait;
use Cwa\ApiBundle\Tests\Functional\Trait\SiteTrait;
use Cwa\ApiBundle\Tests\Functional\Trait\UploadsTrait;

final class ChangeHistoryFilesTest extends FunctionalTestCase
{
    use ApiRequestTrait;
    use AuthenticationTrait;
    use ChangeHistoryTrait;
    use ResourceTrait;
    use SiteTrait;
    use UploadsTrait;

    private const array FILES = ['restorable' => false, 'reason' => 'not_kept', 'fields' => ['file']];

    public function test_an_upload_through_the_upload_endpoint_is_an_update_entry_naming_the_admin_with_the_stored_path_under_the_upload_field(): void
    {
        $client = self::createHistoryClient();
        $admin = self::loginAsAdmin($client);
        $component = self::iriOf(self::createRoutedPageWithComponent('/uploaded', self::captioned('Caption'))['component']);
        self::clearHistory();
        static::rebootKernel();

        $response = self::uploadMultipart($client, $component . '/upload', ['file' => 'image.svg']);

        self::assertSame(201, $response->getStatusCode(), $response->getContent(false));
        $path = self::storedPathOf(self::findByIri($component));
        $entries = self::entriesFor($client, $component);
        self::assertCount(1, $entries);
        self::assertSame(['update', ['file' => null], ['file' => $path], $admin->getUsername()], [$entries[0]['kind'], $entries[0]['before'], $entries[0]['after'], $entries[0]['user']['username']]);
        self::assertMatchesRegularExpression('#^images/image-[0-9a-f]{8}\.svg$#', $path);
    }

    public function test_replacing_a_file_with_a_data_uri_records_the_stored_path_before_and_after_beside_the_other_fields(): void
    {
        $client = self::createHistoryClient();
        self::loginAsAdmin($client);
        $created = self::createRoutedPageWithComponent('/replaced', self::captionedFile('First', 'image.png'));
        $component = self::iriOf($created['component']);
        $first = self::storedPathOf($created['component']);
        self::clearHistory();
        static::rebootKernel();

        self::requestJsonLd($client, 'PATCH', $component, ['caption' => 'Second', 'file' => self::dataUriOf('image.svg')]);

        self::assertResponseIsSuccessful();
        $entry = self::entriesFor($client, $component)[0];
        self::assertSame([['caption' => 'First', 'file' => $first], ['caption' => 'Second', 'file' => self::storedPathOf(self::findByIri($component))]], [$entry['before'], $entry['after']]);
        self::assertNotSame($first, $entry['after']['file']);
    }

    public function test_file_changes_by_the_same_admin_merge_into_one_update_entry(): void
    {
        $client = self::createHistoryClient();
        self::loginAsAdmin($client);
        $component = self::iriOf(self::createRoutedPageWithComponent('/merged', self::captioned('Caption'))['component']);
        self::clearHistory();
        static::rebootKernel();

        self::uploadMultipart($client, $component . '/upload', ['file' => 'image.png']);
        self::uploadMultipart($client, $component . '/upload', ['file' => 'image.svg']);

        $entries = self::entriesFor($client, $component);
        self::assertCount(1, $entries);
        self::assertSame([2, ['file' => null], ['file' => self::storedPathOf(self::findByIri($component))]], [$entries[0]['changeCount'], $entries[0]['before'], $entries[0]['after']]);
    }

    public function test_a_draft_holding_only_a_copy_of_the_published_file_records_no_file_change_when_it_is_made_or_published(): void
    {
        $client = self::createHistoryClient();
        self::loginAsAdmin($client);
        $component = self::publishedWithFile('/copied');
        $first = self::storedPathOf(self::findByIri($component));
        self::clearHistory();
        static::rebootKernel();

        self::requestJsonLd($client, 'PATCH', $component, ['uiComponent' => 'Changed']);
        self::assertResponseIsSuccessful();
        self::requestJsonLd($client, 'PATCH', $component, ['publishedAt' => 'now']);
        self::assertResponseIsSuccessful();

        $entries = self::entriesFor($client, $component);
        self::assertSame([['publish', ['uiComponent' => 'Changed']], ['update', ['uiComponent' => 'Changed']]], array_map(static fn (array $entry): array => [$entry['kind'], $entry['after']], $entries));
        self::assertNotSame($first, self::storedPathOf(self::findByIri($component)), 'The published component now holds the copy made for its draft.');
    }

    public function test_a_file_uploaded_to_a_draft_is_recorded_on_the_published_component_and_again_when_it_is_published(): void
    {
        $client = self::createHistoryClient();
        self::loginAsAdmin($client);
        $component = self::publishedWithFile('/replaced-in-draft');
        $first = self::storedPathOf(self::findByIri($component));
        self::clearHistory();
        static::rebootKernel();

        self::requestJsonLd($client, 'PATCH', $component, ['file' => self::dataUriOf('image.svg')]);
        self::assertResponseIsSuccessful();
        self::requestJsonLd($client, 'PATCH', $component, ['publishedAt' => 'now']);
        self::assertResponseIsSuccessful();

        $second = self::storedPathOf(self::findByIri($component));
        self::assertNotSame($first, $second);
        $entries = self::entriesFor($client, $component);
        self::assertSame([
            ['publish', ['file' => $first], ['file' => $second]],
            ['update', ['file' => $first], ['file' => $second]],
        ], array_map(static fn (array $entry): array => [$entry['kind'], $entry['before'], $entry['after']], $entries));
    }

    public function test_the_preview_lists_a_different_file_as_not_restorable_and_the_restore_leaves_the_current_file_while_restoring_other_fields(): void
    {
        $client = self::createHistoryClient();
        self::loginAsAdmin($client);
        $component = self::iriOf(self::createRoutedPageWithComponent('/captioned', self::captionedFile('First', 'image.png'))['component']);
        self::clearHistory();
        static::rebootKernel();
        $version = self::versionBefore($component);
        self::requestJsonLd($client, 'PATCH', $component, ['caption' => 'Second', 'file' => self::dataUriOf('image.svg')]);
        self::assertResponseIsSuccessful();
        $replaced = self::findByIri($component)->getFilename();

        self::assertSame(['changes' => ['caption' => ['now' => 'Second', 'restored' => 'First'], 'file' => ['now' => $replaced, 'restored' => null, 'restorable' => false, 'reason' => 'not_kept']], 'result' => 'live', 'files' => self::FILES], self::previewRestore($client, $version)->toArray());
        $response = self::restore($client, $version);

        self::assertSame(200, $response->getStatusCode(), $response->getContent(false));
        $body = $response->toArray();
        self::assertSame(['live', self::FILES, 'First'], [$body['result'], $body['files'], $body['resource']['caption']]);
        self::assertSame(['First', $replaced], [self::findByIri($component)->caption, self::findByIri($component)->getFilename()]);
        self::assertSame([['caption' => 'Second'], ['caption' => 'First']], [$body['entry']['before'], $body['entry']['after']]);
    }

    public function test_a_version_whose_only_difference_is_a_file_lists_it_as_not_restorable_and_restores_nothing(): void
    {
        $client = self::createHistoryClient();
        self::loginAsAdmin($client);
        $component = self::iriOf(self::createRoutedPageWithComponent('/file-only', self::captionedFile('Caption', 'image.png'))['component']);
        self::clearHistory();
        static::rebootKernel();
        $version = self::versionBefore($component);
        self::requestJsonLd($client, 'PATCH', $component, ['file' => self::dataUriOf('image.svg')]);
        self::assertResponseIsSuccessful();
        self::assertCount(2, self::entriesFor($client, $component), 'Replacing a file is recorded.');
        $replaced = self::findByIri($component)->getFilename();

        self::assertSame(['changes' => ['file' => ['now' => $replaced, 'restored' => null, 'restorable' => false, 'reason' => 'not_kept']], 'result' => 'live', 'files' => self::FILES], self::previewRestore($client, $version)->toArray());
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

    private static function publishedWithFile(string $path): string
    {
        $published = new DummyUploadableAndPublishable();
        $published->setPublishedAt(new \DateTime('-1 day'));
        $published->file = self::assetFile('image.png');
        static::getContainer()->get(UploadableFileManager::class)->persistFiles($published);

        return self::iriOf(self::createRoutedPageWithComponent($path, $published)['component']);
    }

    private static function captioned(string $caption): DummyImageComponent
    {
        $component = new DummyImageComponent();
        $component->caption = $caption;

        return $component;
    }

    private static function captionedFile(string $caption, string $file): DummyImageComponent
    {
        $component = self::captioned($caption);
        $component->file = self::assetFile($file);
        static::getContainer()->get(UploadableFileManager::class)->persistFiles($component);

        return $component;
    }
}
