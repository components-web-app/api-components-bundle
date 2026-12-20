<?php

/*
 * This file is part of the CWA API Bundle
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Cwa\ApiBundle\Tests\Mcp;

use Cwa\ApiBundle\Helper\SubRequest\SubRequestKernel;
use Cwa\ApiBundle\Mcp\ContentApi;
use Cwa\ApiBundle\Mcp\FileCopies;
use Cwa\ApiBundle\Tests\Functional\TestBundle\Entity\DummyComponent;
use Cwa\ApiBundle\Tests\Functional\TestBundle\Entity\DummyImageComponent;
use Cwa\ApiBundle\Tests\Functional\TestBundle\Entity\DummyMultipleUploadable;
use PHPUnit\Framework\Attributes\CoversClass;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\HttpKernelInterface;

#[CoversClass(FileCopies::class)]
final class FileCopiesTest extends ContentToolsTestCase
{
    private ?Response $response = null;

    /**
     * @var list<string>
     */
    private array $read = [];

    public function test_the_stored_files_are_returned_as_data_uris_by_target_field(): void
    {
        $first = $this->image('first.txt', 'first');
        $second = $this->image('second.txt', 'second');

        self::assertSame([], $this->copies()->dataUris(DummyComponent::class, []));
        self::assertSame(
            ['file' => 'data:text/plain;base64,' . base64_encode('first'), 'preview' => 'data:text/plain;base64,' . base64_encode('second')],
            $this->copies()->dataUris(DummyMultipleUploadable::class, ['file' => ['from' => $first], 'preview' => ['from' => $second, 'field' => 'file']]),
        );
        self::assertSame([$first, $second], $this->read);
    }

    public function test_the_row_the_read_returned_is_the_one_copied(): void
    {
        $published = $this->image('published.txt', 'published');
        $draft = $this->image('draft.txt', 'draft');
        $this->response = new Response(json_encode(['@id' => $draft]));

        self::assertSame(['file' => 'data:text/plain;base64,' . base64_encode('draft')], $this->copies()->dataUris(DummyImageComponent::class, ['file' => ['from' => $published]]));
        self::assertSame([$published], $this->read);
    }

    public function test_a_source_that_cannot_be_read_is_refused_with_the_answer_of_the_read(): void
    {
        $source = $this->image('first.txt', 'first');
        $this->response = new Response('No.', 406);

        self::assertRefused(406, 'No.', fn () => $this->copies()->dataUris(DummyImageComponent::class, ['file' => ['from' => $source]]));
    }

    public function test_anything_but_a_component_of_this_site_is_refused_before_anything_is_read(): void
    {
        foreach (['https://example.com/a.png', '//example.com/a.png', 'component', ''] as $from) {
            self::assertRefused(422, 'copyFiles.file.from: a web address or file data cannot be copied. Send the @id of a component on this site.', fn () => $this->copies()->dataUris(DummyImageComponent::class, ['file' => ['from' => $from]]));
        }
        self::assertRefused(404, 'is not the @id of an existing Component', fn () => $this->copies()->dataUris(DummyImageComponent::class, ['file' => ['from' => $this->iri($this->persist($this->page()))]]));
        foreach (['/a', null, [], ['field' => 'file'], ['from' => 1], ['from' => '/a', 'field' => 1], ['from' => '/a', 'url' => '/b']] as $copy) {
            self::assertRefused(422, 'copyFiles.file: send {"from": "<@id of a component>", "field": "<its upload field>"}.', fn () => $this->copies()->dataUris(DummyImageComponent::class, ['file' => $copy]));
        }
        self::assertSame([], $this->read);
    }

    public function test_only_upload_fields_that_hold_a_stored_file_are_copied(): void
    {
        $source = $this->image('first.txt', 'first');
        $empty = $this->image(null);
        $missing = $this->image('missing.txt');

        foreach ([
            [422, 'copyFiles: "caption" is not an upload field of DummyMultipleUploadable. Its upload fields are: file, preview.', DummyMultipleUploadable::class, ['caption' => ['from' => $source]]],
            [422, 'copyFiles: "file" is not an upload field of DummyComponent. It has no upload fields.', DummyComponent::class, ['file' => ['from' => $source]]],
            [422, 'copyFiles.preview.field: "preview" is not an upload field of DummyImageComponent. Its upload fields are: file.', DummyMultipleUploadable::class, ['preview' => ['from' => $source]]],
            [422, \sprintf('copyFiles.file: %s has no file in its file field.', $empty), DummyImageComponent::class, ['file' => ['from' => $empty]]],
            [409, \sprintf('copyFiles.file: the file of %s is missing from storage.', $missing), DummyImageComponent::class, ['file' => ['from' => $missing]]],
        ] as [$status, $message, $class, $copyFiles]) {
            self::assertRefused($status, $message, fn () => $this->copies()->dataUris($class, $copyFiles));
        }
    }

    public function test_the_limit_is_for_all_the_files_of_one_call(): void
    {
        self::assertSame(10_485_760, FileCopies::MAX_BYTES);
        $half = $this->image('half.txt', str_repeat('a', FileCopies::MAX_BYTES / 2));
        $more = $this->image('more.txt', str_repeat('a', FileCopies::MAX_BYTES / 2 + 1));

        self::assertCount(2, $this->copies()->dataUris(DummyMultipleUploadable::class, ['file' => ['from' => $half], 'preview' => ['from' => $half, 'field' => 'file']]));
        self::assertRefused(413, \sprintf('copyFiles.preview: the file of %s takes this call over the 10 MiB an assistant can copy at once. An admin can upload it in the CMS.', $more), fn () => $this->copies()->dataUris(DummyMultipleUploadable::class, ['file' => ['from' => $half], 'preview' => ['from' => $more, 'field' => 'file']]));
    }

    private function copies(): FileCopies
    {
        $this->read = [];
        $kernel = self::createStub(HttpKernelInterface::class);
        $kernel->method('handle')->willReturnCallback(function (Request $request): Response {
            $this->read[] = $request->getPathInfo();

            return $this->response ?? new Response(json_encode(['@id' => $request->getPathInfo()]));
        });

        return $this->fileCopies(new ContentApi(new SubRequestKernel($kernel), new RequestStack(), $this->registry, []));
    }
}
