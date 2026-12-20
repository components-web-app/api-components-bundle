<?php

/*
 * This file is part of the CWA API Bundle
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Cwa\ApiBundle\Tests\Functional\Mcp;

use Cwa\ApiBundle\Entity\Core\ComponentGroup;
use Cwa\ApiBundle\Helper\Uploadable\UploadableFileManager;
use Cwa\ApiBundle\Mcp\FileCopies;
use Cwa\ApiBundle\Tests\Functional\ChangeHistory\ChangeHistoryTrait;
use Cwa\ApiBundle\Tests\Functional\FunctionalTestCase;
use Cwa\ApiBundle\Tests\Functional\TestBundle\Entity\DummyImageComponent;
use Cwa\ApiBundle\Tests\Functional\TestBundle\Entity\DummyUploadableAndPublishable;
use Cwa\ApiBundle\Tests\Functional\TestBundle\Entity\DummyUploadableWithPublishedConstraints;
use Cwa\ApiBundle\Tests\Functional\TestBundle\Stub\HubStub;
use Cwa\ApiBundle\Tests\Functional\Trait\AuthenticationTrait;
use Cwa\ApiBundle\Tests\Functional\Trait\LogRecordsTrait;
use Cwa\ApiBundle\Tests\Functional\Trait\MercureTrait;
use Cwa\ApiBundle\Tests\Functional\Trait\SiteTrait;
use Cwa\ApiBundle\Tests\Functional\Trait\UploadsTrait;
use League\Flysystem\StorageAttributes;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Mercure\Update;

class CopyFilesToolTest extends FunctionalTestCase
{
    use AuthenticationTrait;
    use ChangeHistoryTrait;
    use LogRecordsTrait;
    use McpTrait;
    use MercureTrait;
    use SiteTrait;
    use UploadsTrait;

    public function test_a_copy_is_a_new_file_that_outlives_the_source_and_the_source_outlives_it(): void
    {
        $client = self::createMcpClient();
        ['group' => $group, 'source' => $source] = self::hiddenPlaceWithPhoto();
        $sourcePath = self::storedPathOf(self::findByIri($source));
        self::loginToMcp($client);

        $copies = [];
        foreach ([1, 2] as $copy) {
            $copies[] = self::callToolSuccessfully($client, 'add_component', ['group' => $group, 'type' => 'DummyImageComponent', 'copyFiles' => ['file' => ['from' => $source]]])['@id'];
        }
        [$firstPath, $secondPath] = array_map(static fn (string $iri): string => self::storedPathOf(self::findByIri($iri)), $copies);

        self::assertCount(3, array_unique([$sourcePath, $firstPath, $secondPath]));
        foreach ([$firstPath, $secondPath] as $path) {
            self::assertSame(self::filesystem()->read($sourcePath), self::filesystem()->read($path));
        }
        self::remove($copies[0]);
        self::assertStoredFileNotExists($firstPath);
        self::assertStoredFileExists($sourcePath);
        self::remove($source);
        self::assertStoredFileNotExists($sourcePath);
        self::assertStoredFileExists($secondPath);
    }

    public function test_the_upload_field_of_a_source_of_another_type_can_be_named(): void
    {
        $client = self::createMcpClient();
        ['group' => $group] = self::hiddenPlaceWithPhoto();
        $source = self::iriOf(self::createUploadable(new DummyUploadableAndPublishable(), ['file' => 'image.svg']));
        self::loginToMcp($client);

        $copy = self::callToolSuccessfully($client, 'add_component', ['group' => $group, 'type' => 'DummyImageComponent', 'copyFiles' => ['file' => ['from' => $source, 'field' => 'file']]]);

        self::assertSame(file_get_contents(self::assetPath('image.svg')), self::filesystem()->read(self::storedPathOf(self::findByIri($copy['@id']))));
    }

    public function test_the_copy_gets_the_imagine_variants_of_its_own_field(): void
    {
        $client = self::createMcpClient();
        ['group' => $group, 'source' => $source] = self::hiddenPlaceWithPhoto();
        self::loginToMcp($client);

        $copy = self::callToolSuccessfully($client, 'add_component', ['group' => $group, 'type' => 'DummyImageComponent', 'copyFiles' => ['file' => ['from' => $source]]]);

        self::assertSame([null, 'thumbnail', 'square_thumbnail'], array_map(static fn (array $mediaObject): ?string => $mediaObject['imagineFilter'] ?? null, $copy['_metadata']['mediaObjects']['file']));
    }

    public function test_a_published_component_gets_the_copy_in_its_draft_and_keeps_its_live_file(): void
    {
        $client = self::createMcpClient();
        $published = self::createUploadable((new DummyUploadableAndPublishable())->setPublishedAt(new \DateTime('-1 day')), ['file' => 'image.png']);
        $publishedIri = self::iriOf($published);
        $livePath = self::storedPathOf($published);
        $source = self::iriOf(self::createUploadable(new DummyUploadableAndPublishable(), ['file' => 'image.svg']));
        self::loginToMcp($client);

        $draft = self::callToolSuccessfully($client, 'update_component', ['iri' => $publishedIri, 'copyFiles' => ['file' => ['from' => $source]]]);

        self::assertNotSame($publishedIri, $draft['@id']);
        self::assertSame($livePath, self::storedPathOf(self::findByIri($publishedIri)));
        self::assertSame(file_get_contents(self::assetPath('image.png')), self::filesystem()->read($livePath));
        self::assertSame(file_get_contents(self::assetPath('image.svg')), self::filesystem()->read(self::storedPathOf(self::findByIri($draft['@id']))));
    }

    public function test_the_file_of_the_row_get_resource_returns_is_copied_so_a_draft_comes_before_its_published_version(): void
    {
        $client = self::createMcpClient();
        ['group' => $group] = self::hiddenPlaceWithPhoto();
        $published = (new DummyUploadableAndPublishable())->setPublishedAt(new \DateTime('-1 day'));
        $draft = (new DummyUploadableAndPublishable())->setPublishedResource($published);
        $published->file = self::assetFile('image.png');
        $draft->file = self::assetFile('image.svg');
        foreach ([$published, $draft] as $component) {
            static::getContainer()->get(UploadableFileManager::class)->persistFiles($component);
        }
        self::persistAndFlush($published, $draft);
        $publishedIri = self::iriOf($published);
        $draftIri = self::iriOf($draft);
        self::loginToMcp($client);

        $read = self::callToolSuccessfully($client, 'get_resource', ['iri' => $publishedIri]);
        $copy = self::callToolSuccessfully($client, 'add_component', ['group' => $group, 'type' => 'DummyImageComponent', 'copyFiles' => ['file' => ['from' => $publishedIri]]]);

        self::assertSame($draftIri, $read['@id']);
        self::assertSame(file_get_contents(self::assetPath('image.svg')), self::filesystem()->read(self::storedPathOf(self::findByIri($copy['@id']))));
    }

    public function test_a_video_is_copied(): void
    {
        $client = self::createMcpClient();
        ['group' => $group, 'source' => $source] = self::hiddenPlaceWithPhoto();
        $video = "\0\0\0\x18ftypmp42\0\0\0\0mp42isom";
        self::filesystem()->write(self::storedPathOf(self::findByIri($source)), $video);
        self::loginToMcp($client);

        $copy = self::callToolSuccessfully($client, 'add_component', ['group' => $group, 'type' => 'DummyImageComponent', 'copyFiles' => ['file' => ['from' => $source]]]);

        $path = self::storedPathOf(self::findByIri($copy['@id']));
        self::assertStringEndsWith('.mp4', $path);
        self::assertSame($video, self::filesystem()->read($path));
    }

    public function test_a_component_scheduled_to_be_published_is_refused_and_nothing_is_stored(): void
    {
        $client = self::createMcpClient();
        $scheduled = self::createUploadable((new DummyUploadableAndPublishable())->setPublishedAt(new \DateTime('+1 day')), ['file' => 'image.png']);
        $source = self::iriOf(self::createUploadable(new DummyUploadableAndPublishable(), ['file' => 'image.svg']));
        $stored = self::storedFiles();
        self::loginToMcp($client);

        self::assertToolRefuses('scheduled to be published', $client, 'update_component', ['iri' => self::iriOf($scheduled), 'copyFiles' => ['file' => ['from' => $source]]]);

        self::assertSame($stored, self::storedFiles());
        self::assertSame(2, self::countEntities(DummyUploadableAndPublishable::class));
    }

    public function test_a_component_with_no_draft_is_refused_where_visitors_see_it(): void
    {
        $client = self::createMcpClient();
        $site = self::createRoutedPageWithComponent('/live', self::photo());
        [$group, $source] = [self::iriOf($site['group']), self::iriOf($site['component'])];
        $stored = self::storedFiles();
        self::loginToMcp($client);

        self::assertToolRefuses('Visitors can see this place', $client, 'add_component', ['group' => $group, 'type' => 'DummyImageComponent', 'copyFiles' => ['file' => ['from' => $source]]]);
        self::assertToolRefuses('Visitors can see this place', $client, 'update_component', ['iri' => $source, 'copyFiles' => ['file' => ['from' => $source]]]);

        self::assertSame($stored, self::storedFiles());
        self::assertSame(1, self::countEntities(DummyImageComponent::class));
    }

    public function test_a_source_the_assistant_cannot_read_is_refused_as_get_resource_refuses_it(): void
    {
        $client = self::createMcpClient();
        ['group' => $group, 'source' => $source] = self::hiddenPlaceWithPhoto();
        $stored = self::storedFiles();
        self::loginToMcp($client);

        $read = self::callTool($client, 'get_resource', ['iri' => $source], 'http://locked.example.com/mcp');
        $copy = self::callTool($client, 'add_component', ['group' => $group, 'type' => 'DummyImageComponent', 'copyFiles' => ['file' => ['from' => $source]]], 'http://locked.example.com/mcp');

        self::assertTrue($read['result']['isError']);
        self::assertSame($read['result']['content'], $copy['result']['content']);
        self::assertSame($read['result']['_meta'], $copy['result']['_meta']);
        self::assertSame($stored, self::storedFiles());
        self::assertSame(1, self::countEntities(DummyImageComponent::class));
    }

    public static function sourcesThatAreNotComponents(): iterable
    {
        yield 'a web address' => ['https://example.com/photo.png', 'a web address or file data cannot be copied'];
        yield 'a web address without a scheme' => ['//example.com/photo.png', 'a web address or file data cannot be copied'];
        yield 'file data' => ['data:image/png;base64,iVBORw0KGgo=', 'copyFiles.file.from: text cannot start with "data:"'];
        yield 'a group' => ['GROUP', 'is not the @id of an existing Component'];
        yield 'a path that is no resource' => ['/nowhere', 'is not the @id of an existing Component'];
    }

    #[DataProvider('sourcesThatAreNotComponents')]
    public function test_a_source_that_is_not_a_component_of_this_site_is_refused(string $from, string $message): void
    {
        $client = self::createMcpClient();
        ['group' => $group] = self::hiddenPlaceWithPhoto();
        $stored = self::storedFiles();
        self::loginToMcp($client);

        self::assertToolRefuses($message, $client, 'add_component', ['group' => $group, 'type' => 'DummyImageComponent', 'copyFiles' => ['file' => ['from' => 'GROUP' === $from ? $group : $from]]]);

        self::assertSame($stored, self::storedFiles());
        self::assertSame(1, self::countEntities(DummyImageComponent::class));
    }

    public function test_a_copy_that_cannot_be_made_is_refused_and_nothing_is_stored(): void
    {
        $client = self::createMcpClient();
        ['group' => $group, 'source' => $source] = self::hiddenPlaceWithPhoto();
        $empty = new DummyImageComponent();
        self::persistAndFlush($empty);
        $empty = self::iriOf($empty);
        $missing = self::createUploadable(new DummyImageComponent());
        $missingIri = self::iriOf($missing);
        self::removeStoredFilesOf($missing);
        $stored = self::storedFiles();
        self::loginToMcp($client);

        foreach ([
            'copyFiles.file.field: "caption" is not an upload field of DummyImageComponent. Its upload fields are: file.' => ['file' => ['from' => $source, 'field' => 'caption']],
            'copyFiles: "caption" is not an upload field of DummyImageComponent. Its upload fields are: file.' => ['caption' => ['from' => $source]],
            \sprintf('copyFiles.file: %s has no file in its file field.', $empty) => ['file' => ['from' => $empty]],
            \sprintf('copyFiles.file: the file of %s is missing from storage.', $missingIri) => ['file' => ['from' => $missingIri]],
            'copyFiles.file: send {"from": "<@id of a component>", "field": "<its upload field>"}.' => ['file' => ['field' => 'file']],
        ] as $message => $copyFiles) {
            self::assertToolRefuses($message, $client, 'add_component', ['group' => $group, 'type' => 'DummyImageComponent', 'copyFiles' => $copyFiles]);
        }
        self::assertToolRefuses('copyFiles: "file" is not an upload field of DummyComponent. It has no upload fields.', $client, 'add_component', ['group' => $group, 'type' => 'DummyComponent', 'copyFiles' => ['file' => ['from' => $source]]]);

        self::assertSame($stored, self::storedFiles());
        self::assertSame(3, self::countEntities(DummyImageComponent::class));
    }

    public function test_a_file_at_the_limit_is_copied_whole(): void
    {
        $client = self::createMcpClient();
        ['group' => $group, 'source' => $source] = self::hiddenPlaceWithPhoto();
        self::filesystem()->write(self::storedPathOf(self::findByIri($source)), str_repeat('a', FileCopies::MAX_BYTES));
        self::loginToMcp($client);

        $copy = self::callToolSuccessfully($client, 'add_component', ['group' => $group, 'type' => 'DummyImageComponent', 'copyFiles' => ['file' => ['from' => $source]]]);

        self::assertSame(FileCopies::MAX_BYTES, self::filesystem()->fileSize(self::storedPathOf(self::findByIri($copy['@id']))));
    }

    public function test_a_file_over_the_limit_is_refused_before_it_is_read(): void
    {
        $client = self::createMcpClient();
        ['group' => $group, 'source' => $source] = self::hiddenPlaceWithPhoto();
        self::filesystem()->write(self::storedPathOf(self::findByIri($source)), str_repeat('a', FileCopies::MAX_BYTES + 1));
        $stored = self::storedFiles();
        self::loginToMcp($client);

        self::assertToolRefuses(\sprintf('copyFiles.file: the file of %s takes this call over the 10 MiB an assistant can copy at once. An admin can upload it in the CMS.', $source), $client, 'add_component', ['group' => $group, 'type' => 'DummyImageComponent', 'copyFiles' => ['file' => ['from' => $source]]]);

        self::assertSame($stored, self::storedFiles());
        self::assertSame(1, self::countEntities(DummyImageComponent::class));
    }

    public function test_a_file_the_target_field_does_not_accept_is_refused_by_its_constraints(): void
    {
        $client = self::createMcpClient();
        ['group' => $group] = self::hiddenPlaceWithPhoto();
        $source = self::iriOf(self::createUploadable(new DummyUploadableAndPublishable(), ['file' => 'image.svg']));
        $stored = self::storedFiles();
        self::loginToMcp($client);

        self::assertToolRefuses('file: The mime type of the file is invalid', $client, 'add_component', ['group' => $group, 'type' => 'DummyUploadableWithPublishedConstraints', 'copyFiles' => ['file' => ['from' => $source]]]);

        self::assertSame($stored, self::storedFiles());
        self::assertSame(0, self::countEntities(DummyUploadableWithPublishedConstraints::class));
    }

    public function test_the_copy_is_one_write_published_once_and_logged_as_the_tool_call(): void
    {
        $client = self::createMcpClient();
        ['group' => $group, 'source' => $source] = self::hiddenPlaceWithPhoto();
        self::loginToMcp($client);
        $session = self::startMcpSession($client);
        HubStub::clearPublished();

        $message = self::postJsonRpc($client, '/mcp', self::toolCall('add_component', ['group' => $group, 'type' => 'DummyImageComponent', 'copyFiles' => ['file' => ['from' => $source]]]), $session)->toArray();
        $copy = json_decode($message['result']['content'][0]['text'], true);

        $published = array_map(static fn (Update $update): array => [$update->isPrivate(), self::mercureUpdateData($update)['@id']], self::mercureUpdates());
        self::assertSame($published, array_values(array_unique($published, \SORT_REGULAR)));
        self::assertCount(1, array_filter(self::mercureUpdates(), static fn (Update $update): bool => $copy['@id'] === (self::mercureUpdateData($update)['component'] ?? null)));
        $records = array_values(array_filter(self::logRecords(), static fn ($record): bool => 'MCP tool call' === $record->message));
        self::assertSame([['user' => 'new_user', 'tool' => 'add_component', 'iri' => $copy['@id'], 'status' => 201]], array_map(static fn ($record): array => $record->context, $records));
    }

    public function test_an_upload_field_is_still_refused_in_fields_and_the_refusal_names_copy_files(): void
    {
        $client = self::createMcpClient();
        ['group' => $group, 'source' => $source] = self::hiddenPlaceWithPhoto();
        self::loginToMcp($client);

        self::assertToolRefuses('These fields cannot be set: file. The fields are caption, uiClassNames, uiComponent. An upload field is set with copyFiles.', $client, 'add_component', ['group' => $group, 'type' => 'DummyImageComponent', 'fields' => ['file' => $source]]);

        self::assertSame(1, self::countEntities(DummyImageComponent::class));
    }

    public function test_a_copy_onto_a_stored_component_is_recorded_in_the_change_history_with_the_file_before_and_after(): void
    {
        $client = self::createMcpClient();
        ['source' => $target] = self::hiddenPlaceWithPhoto();
        $before = self::storedPathOf(self::findByIri($target));
        $source = self::iriOf(self::createUploadable(new DummyUploadableAndPublishable(), ['file' => 'image.svg']));
        self::loginToMcp($client);
        self::clearHistory();

        self::callToolSuccessfully($client, 'update_component', ['iri' => $target, 'copyFiles' => ['file' => ['from' => $source]]]);

        $entries = self::entriesFor($client, $target);
        self::assertCount(1, $entries);
        self::assertSame(['update', ['file' => $before], ['file' => self::storedPathOf(self::findByIri($target))]], [$entries[0]['kind'], $entries[0]['before'], $entries[0]['after']]);
    }

    /**
     * @return array{group: string, source: string}
     */
    private static function hiddenPlaceWithPhoto(): array
    {
        $site = self::createRoutedPageWithComponent('/hidden', self::photo());
        self::setRouteLiveAt('/hidden', null);

        return ['group' => self::iriOf(self::getEntityManager()->getRepository(ComponentGroup::class)->findOneBy([])), 'source' => self::iriOf($site['component'])];
    }

    private static function photo(string $asset = 'image.png'): DummyImageComponent
    {
        $photo = new DummyImageComponent();
        $photo->file = self::assetFile($asset);
        static::getContainer()->get(UploadableFileManager::class)->persistFiles($photo);

        return $photo;
    }

    private static function remove(string $iri): void
    {
        $manager = self::getEntityManager();
        $manager->clear();
        $manager->remove(self::findByIri($iri));
        $manager->flush();
    }

    /**
     * @return list<string>
     */
    private static function storedFiles(): array
    {
        $paths = self::filesystem()->listContents('', true)->filter(static fn (StorageAttributes $item): bool => $item->isFile())->map(static fn (StorageAttributes $item): string => $item->path())->toArray();
        sort($paths);

        return $paths;
    }
}
