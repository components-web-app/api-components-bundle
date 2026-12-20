<?php

/*
 * This file is part of the CWA API Bundle
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Cwa\ApiBundle\Mcp;

use Cwa\ApiBundle\Annotation\UploadableField;
use Cwa\ApiBundle\AttributeReader\UploadableAttributeReader;
use Cwa\ApiBundle\Entity\Core\AbstractComponent;
use Cwa\ApiBundle\Flysystem\FilesystemProvider;
use Cwa\ApiBundle\Helper\Uploadable\UploadableFileManager;
use League\Flysystem\Filesystem;
use Symfony\Component\HttpFoundation\Response;

final readonly class FileCopies
{
    public const int MAX_BYTES = 10 * 1024 * 1024;

    public function __construct(
        private ContentApi $contentApi,
        private ContentIriResolver $iriResolver,
        private UploadableAttributeReader $uploadableAttributeReader,
        private UploadableFileManager $uploadableFileManager,
        private FilesystemProvider $filesystemProvider,
    ) {
    }

    /**
     * @param class-string<AbstractComponent> $class
     * @param array<array-key, mixed>         $copyFiles
     *
     * @return array<string, string>
     */
    public function dataUris(string $class, array $copyFiles): array
    {
        $files = [];
        $bytes = 0;
        foreach ($copyFiles as $field => $copy) {
            $field = (string) $field;
            $this->uploadField($class, $field, 'copyFiles');
            [$from, $sourceField] = $this->source($field, $copy);
            [$filesystem, $path] = $files[$field] = $this->storedFile($field, $from, $sourceField);
            $bytes += $filesystem->fileSize($path);
            if ($bytes > self::MAX_BYTES) {
                throw new ToolRefusedException(\sprintf('copyFiles.%s: the file of %s takes this call over the 10 MiB an assistant can copy at once. An admin can upload it in the CMS.', $field, $from), Response::HTTP_REQUEST_ENTITY_TOO_LARGE);
            }
        }

        return array_map(static fn (array $file): string => \sprintf('data:%s;base64,%s', $file[0]->mimeType($file[1]), base64_encode($file[0]->read($file[1]))), $files);
    }

    /**
     * @return array{string, string}
     */
    private function source(string $field, mixed $copy): array
    {
        $copy = \is_array($copy) ? $copy + ['from' => null, 'field' => $field] : [];
        if (2 !== \count($copy) || !\is_string($copy['from']) || !\is_string($copy['field'])) {
            throw new ToolRefusedException(\sprintf('copyFiles.%s: send {"from": "<@id of a component>", "field": "<its upload field>"}.', $field));
        }
        if (!str_starts_with($copy['from'], '/') || str_starts_with($copy['from'], '//')) {
            throw new ToolRefusedException(\sprintf('copyFiles.%s.from: a web address or file data cannot be copied. Send the @id of a component on this site.', $field));
        }

        return [$copy['from'], $copy['field']];
    }

    /**
     * @return array{Filesystem, string}
     */
    private function storedFile(string $field, string $from, string $sourceField): array
    {
        $this->iriResolver->assertItem($from, AbstractComponent::class);
        $response = $this->contentApi->get($from)->response;
        if (!$response->isSuccessful()) {
            throw new ToolRefusedException((string) $response->getContent(), $response->getStatusCode(), $from);
        }
        $source = $this->iriResolver->resource(json_decode((string) $response->getContent(), true)['@id'], AbstractComponent::class);

        $configuration = $this->uploadField($source::class, $sourceField, \sprintf('copyFiles.%s.field', $field));
        $path = $this->uploadableFileManager->getStoredFilePaths($source)[$configuration->property];
        if (null === $path || '' === $path) {
            throw new ToolRefusedException(\sprintf('copyFiles.%s: %s has no file in its %s field.', $field, $from, $sourceField));
        }
        $filesystem = $this->filesystemProvider->getFilesystem($configuration->adapter);
        if (!$filesystem->fileExists($path)) {
            throw new ToolRefusedException(\sprintf('copyFiles.%s: the file of %s is missing from storage.', $field, $from), Response::HTTP_CONFLICT);
        }

        return [$filesystem, $path];
    }

    /**
     * @param class-string $class
     */
    private function uploadField(string $class, string $field, string $argument): UploadableField
    {
        $fields = $this->uploadableAttributeReader->isConfigured($class) ? iterator_to_array($this->uploadableAttributeReader->getConfiguredProperties($class)) : [];

        return $fields[$field] ?? throw new ToolRefusedException(\sprintf('%s: "%s" is not an upload field of %s. %s', $argument, $field, (new \ReflectionClass($class))->getShortName(), [] === $fields ? 'It has no upload fields.' : \sprintf('Its upload fields are: %s.', implode(', ', array_keys($fields)))));
    }
}
