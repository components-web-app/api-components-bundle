<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Command\StoredFileMetadata;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Mapping\ClassMetadata;
use Doctrine\Persistence\ManagerRegistry;
use League\Flysystem\Filesystem;
use League\Flysystem\FilesystemException;
use Liip\ImagineBundle\Model\Binary;
use Psr\Log\LoggerInterface;
use Silverback\ApiComponentsBundle\Annotation\UploadableField;
use Silverback\ApiComponentsBundle\AttributeReader\UploadableAttributeReader;
use Silverback\ApiComponentsBundle\Entity\Core\FileInfo;
use Silverback\ApiComponentsBundle\Entity\Utility\ImagineFiltersInterface;
use Silverback\ApiComponentsBundle\Flysystem\FilesystemProvider;
use Silverback\ApiComponentsBundle\Helper\Uploadable\UploadableCacheControl;
use Silverback\ApiComponentsBundle\Imagine\CacheManager;
use Silverback\ApiComponentsBundle\Utility\ClassMetadataTrait;

final class StoredFileMetadataRewriter
{
    use ClassMetadataTrait;

    public function __construct(
        ManagerRegistry $registry,
        private readonly UploadableAttributeReader $uploadableAttributeReader,
        private readonly FilesystemProvider $filesystemProvider,
        private readonly UploadableCacheControl $cacheControl,
        private readonly ?CacheManager $imagineCacheManager = null,
        private readonly ?LoggerInterface $logger = null,
    ) {
        $this->initRegistry($registry);
    }

    /**
     * @return list<class-string>
     */
    public function uploadableClasses(): array
    {
        $classes = [];
        foreach ($this->uploadableMetadata($this->getEntityManager(FileInfo::class)) as $metadata) {
            $classes[] = $metadata->getName();
        }

        return $classes;
    }

    /**
     * @param list<class-string> $classes
     *
     * @return \Generator<int, StoredFileMetadataResult>
     */
    public function rewrite(array $classes, bool $dryRun, int $batchSize): \Generator
    {
        $entityManager = $this->getEntityManager(FileInfo::class);
        $done = [];
        foreach ($this->uploadableMetadata($entityManager) as $metadata) {
            if ($classes && !array_filter($classes, static fn (string $class): bool => is_a($metadata->getName(), $class, true))) {
                continue;
            }
            yield from $this->rewriteClass($entityManager, $metadata, $dryRun, $batchSize, $done);
        }
    }

    /**
     * @param ClassMetadata<object> $metadata
     * @param array<string, true>   $done
     *
     * @return \Generator<int, StoredFileMetadataResult>
     */
    private function rewriteClass(EntityManagerInterface $entityManager, ClassMetadata $metadata, bool $dryRun, int $batchSize, array &$done): \Generator
    {
        $fields = iterator_to_array($this->uploadableAttributeReader->getConfiguredProperties($metadata->getName()));
        $queryBuilder = $entityManager->createQueryBuilder()
            ->select('e')
            ->from($metadata->getName(), 'e')
            ->orderBy('e.' . $metadata->getSingleIdentifierFieldName())
            ->setMaxResults($batchSize);
        $hasPath = $queryBuilder->expr()->orX();
        foreach ($fields as $field) {
            $hasPath->add($queryBuilder->expr()->isNotNull('e.' . $field->property));
        }
        $queryBuilder->where($hasPath);
        if (\count($metadata->subClasses)) {
            $queryBuilder->andWhere(\sprintf('e NOT INSTANCE OF (%s)', implode(', ', $metadata->subClasses)));
        }

        $offset = 0;
        do {
            $objects = $queryBuilder->setFirstResult($offset)->getQuery()->getResult();
            foreach ($objects as $object) {
                foreach ($fields as $fileProperty => $field) {
                    $path = $metadata->getFieldValue($object, $field->property);
                    if (!\is_string($path) || '' === $path || isset($done[$field->adapter . "\0" . $path])) {
                        continue;
                    }
                    $done[$field->adapter . "\0" . $path] = true;
                    yield from $this->rewriteField($metadata->getName(), $object, $fileProperty, $field, $path, $dryRun);
                }
            }
            $entityManager->clear();
            $offset += $batchSize;
        } while (\count($objects) === $batchSize);
    }

    /**
     * @param class-string $class
     *
     * @return \Generator<int, StoredFileMetadataResult>
     */
    private function rewriteField(string $class, object $object, string $fileProperty, UploadableField $field, string $path, bool $dryRun): \Generator
    {
        $result = static fn (?string $filter, StoredFileMetadataStatus $status): StoredFileMetadataResult => new StoredFileMetadataResult($class, $fileProperty, $path, $filter, $status);
        $filesystem = $this->filesystemProvider->getFilesystem($field->adapter);
        try {
            if (!$filesystem->fileExists($path)) {
                yield $result(null, StoredFileMetadataStatus::Missing);

                return;
            }
            $mimeType = $filesystem->mimeType($path);
            if (!$dryRun) {
                $this->rewriteOriginal($filesystem, $path, $mimeType, $field);
            }
        } catch (FilesystemException $exception) {
            $this->failed($path, null, $exception);
            yield $result(null, StoredFileMetadataStatus::Failed);

            return;
        }
        yield $result(null, $dryRun ? StoredFileMetadataStatus::Pending : StoredFileMetadataStatus::Updated);

        if (null === $this->imagineCacheManager || !str_starts_with($mimeType, 'image/') || 'image/svg+xml' === $mimeType) {
            return;
        }
        $filters = $field->imagineFilters ?? [];
        if ($object instanceof ImagineFiltersInterface) {
            array_push($filters, ...$object->getImagineFilters($fileProperty, null));
        }
        $this->cacheControl->registerVariantSource($path, $field);
        try {
            foreach (array_unique($filters) as $filter) {
                try {
                    $content = $this->imagineCacheManager->readStored($path, $filter);
                    if (null === $content) {
                        continue;
                    }
                    if (!$dryRun) {
                        $this->imagineCacheManager->store(new Binary($content, self::mimeTypeOf($content)), $path, $filter);
                    }
                } catch (FilesystemException $exception) {
                    $this->failed($path, $filter, $exception);
                    yield $result($filter, StoredFileMetadataStatus::Failed);
                    continue;
                }
                yield $result($filter, $dryRun ? StoredFileMetadataStatus::Pending : StoredFileMetadataStatus::Updated);
            }
        } finally {
            $this->cacheControl->unregisterVariantSource($path);
        }
    }

    private function rewriteOriginal(Filesystem $filesystem, string $path, string $mimeType, UploadableField $field): void
    {
        $copy = fopen('php://temp', 'w+');
        stream_copy_to_stream($filesystem->readStream($path), $copy);
        $filesystem->writeStream(
            $path,
            $copy,
            $this->cacheControl->writeConfig(
                $filesystem,
                ['mimetype' => $mimeType, 'metadata' => ['contentType' => $mimeType]],
                $this->cacheControl->forOriginal($field),
                $mimeType,
            ),
        );
    }

    private function failed(string $path, ?string $filter, FilesystemException $exception): void
    {
        $this->logger?->error(\sprintf('The metadata of "%s"%s could not be set: %s', $path, null === $filter ? '' : \sprintf(' (imagine filter "%s")', $filter), $exception->getMessage()), [
            'path' => $path,
            'filter' => $filter,
            'exception' => $exception,
        ]);
    }

    private static function mimeTypeOf(string $content): string
    {
        return (string) (new \finfo(\FILEINFO_MIME_TYPE))->buffer($content);
    }

    /**
     * @return iterable<ClassMetadata<object>>
     */
    private function uploadableMetadata(EntityManagerInterface $entityManager): iterable
    {
        foreach ($entityManager->getMetadataFactory()->getAllMetadata() as $metadata) {
            if ($metadata->isMappedSuperclass || $metadata->getReflectionClass()->isAbstract() || !$this->uploadableAttributeReader->isConfigured($metadata->getName())) {
                continue;
            }
            yield $metadata;
        }
    }
}
