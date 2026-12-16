<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Tests\Serializer\Normalizer;

use ApiPlatform\Validator\Exception\ValidationException;
use Doctrine\Persistence\ManagerRegistry;
use Doctrine\Persistence\Mapping\ClassMetadata;
use Doctrine\Persistence\ObjectManager;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Silverback\ApiComponentsBundle\Annotation\UploadableField;
use Silverback\ApiComponentsBundle\AttributeReader\UploadableAttributeReaderInterface;
use Silverback\ApiComponentsBundle\Entity\Core\AbstractComponent;
use Silverback\ApiComponentsBundle\Entity\Core\AbstractPageData;
use Silverback\ApiComponentsBundle\Entity\Core\Page;
use Silverback\ApiComponentsBundle\Helper\RichText\RichTextCleaner;
use Silverback\ApiComponentsBundle\Serializer\Normalizer\RichTextDenormalizer;
use Silverback\ApiComponentsBundle\Tests\Functional\TestBundle\Entity\DummyComponent;
use Silverback\ApiComponentsBundle\Tests\Functional\TestBundle\Entity\DummyUploadable;
use Silverback\ApiComponentsBundle\Tests\Functional\TestBundle\Entity\PageData;
use Symfony\Component\Serializer\Normalizer\DenormalizerInterface;

#[CoversClass(RichTextDenormalizer::class)]
final class RichTextDenormalizerTest extends TestCase
{
    private array $calls = [];

    /**
     * @param array<class-string, list<string>> $associations
     * @param array<class-string, list<string>> $uploadableFields
     */
    private function denormalizer(array $associations = [], array $uploadableFields = []): RichTextDenormalizer
    {
        $registry = $this->createStub(ManagerRegistry::class);
        $registry->method('getManagerForClass')->willReturnCallback(function (string $class) use ($associations): ?ObjectManager {
            if (!isset($associations[$class])) {
                return null;
            }
            $metadata = $this->createStub(ClassMetadata::class);
            $metadata->method('getAssociationNames')->willReturn($associations[$class]);
            $manager = $this->createStub(ObjectManager::class);
            $manager->method('getClassMetadata')->willReturn($metadata);

            return $manager;
        });
        $reader = $this->createStub(UploadableAttributeReaderInterface::class);
        $reader->method('isConfigured')->willReturnCallback(static fn (string $class): bool => isset($uploadableFields[$class]));
        $reader->method('getConfiguredProperties')->willReturnCallback(static function (string $class) use ($uploadableFields): \Generator {
            foreach ($uploadableFields[$class] as $field) {
                yield $field => new UploadableField(adapter: 'local');
            }
        });

        $denormalizer = new RichTextDenormalizer(new RichTextCleaner(), $registry, $reader);
        $denormalizer->setDenormalizer(new class($this->calls) implements DenormalizerInterface {
            public function __construct(private array &$calls)
            {
            }

            public function denormalize(mixed $data, string $type, ?string $format = null, array $context = []): mixed
            {
                $this->calls[] = [$data, $type, $format, $context];

                return new \stdClass();
            }

            public function supportsDenormalization(mixed $data, string $type, ?string $format = null, array $context = []): bool
            {
                return true;
            }

            public function getSupportedTypes(?string $format): array
            {
                return ['*' => false];
            }
        });

        return $denormalizer;
    }

    public static function supported(): iterable
    {
        yield 'a component' => [['a' => 1], DummyComponent::class, [], true];
        yield 'page data' => [['a' => 1], PageData::class, [], true];
        yield 'a page' => [['a' => 1], Page::class, [], false];
        yield 'an IRI' => ['/component/dummy_components/1', DummyComponent::class, [], false];
        yield 'a component already cleaned' => [['a' => 1], DummyComponent::class, ['RICH_TEXT_DENORMALIZER_CLEANED_PATH' => ''], false];
        yield 'a component nested in one already cleaned' => [['a' => 1], DummyComponent::class, ['RICH_TEXT_DENORMALIZER_CLEANED_PATH' => '', 'deserialization_path' => 'related'], true];
        yield 'a nested component already cleaned' => [['a' => 1], DummyComponent::class, ['RICH_TEXT_DENORMALIZER_CLEANED_PATH' => 'related', 'deserialization_path' => 'related'], false];
    }

    #[DataProvider('supported')]
    public function test_only_component_and_page_data_documents_not_yet_cleaned_at_their_path_are_supported(mixed $data, string $type, array $context, bool $expected): void
    {
        self::assertSame($expected, $this->denormalizer()->supportsDenormalization($data, $type, 'jsonld', $context));
        self::assertSame([AbstractComponent::class => false, AbstractPageData::class => false], $this->denormalizer()->getSupportedTypes('jsonld'));
    }

    public function test_every_value_is_cleaned_in_order_except_associations_and_upload_fields(): void
    {
        $denormalizer = $this->denormalizer([DummyUploadable::class => ['related']], [DummyUploadable::class => ['file']]);
        $data = ['title' => '<p onclick="x">a</p>', 'related' => ['html' => '<script>x</script>'], 'file' => 'data:text/plain;base64,YQ==', 'fields' => ['b' => '<b>b</b><script>x</script>'], 'n' => 1];

        $result = $denormalizer->denormalize($data, DummyUploadable::class, 'jsonld', ['key' => 'value']);

        self::assertEquals(new \stdClass(), $result);
        self::assertSame([[
            ['title' => '<p>a</p>', 'related' => ['html' => '<script>x</script>'], 'file' => 'data:text/plain;base64,YQ==', 'fields' => ['b' => '<b>b</b>'], 'n' => 1],
            DummyUploadable::class,
            'jsonld',
            ['key' => 'value', 'RICH_TEXT_DENORMALIZER_CLEANED_PATH' => ''],
        ]], $this->calls);
    }

    public function test_a_class_with_no_entity_manager_and_no_uploads_has_every_value_cleaned(): void
    {
        $this->denormalizer()->denormalize(['related' => ['html' => '<script>x</script>a'], 'file' => '<i>a</i><iframe></iframe>'], DummyComponent::class, null, ['deserialization_path' => 'component']);

        self::assertSame([[
            ['related' => ['html' => 'a'], 'file' => '<i>a</i>'],
            DummyComponent::class,
            null,
            ['deserialization_path' => 'component', 'RICH_TEXT_DENORMALIZER_CLEANED_PATH' => 'component'],
        ]], $this->calls);
    }

    public function test_an_image_on_any_web_host_is_kept(): void
    {
        $this->denormalizer()->denormalize(['html' => '<img src="https://images.example/a.jpg">'], DummyComponent::class);

        self::assertSame(['html' => '<img src="https://images.example/a.jpg" />'], $this->calls[0][0]);
    }

    public function test_a_value_that_cannot_be_made_safe_is_a_violation_on_its_path(): void
    {
        $data = ['fields' => ['link' => 'javascript:x']];
        try {
            $this->denormalizer()->denormalize($data, PageData::class, 'jsonld', ['deserialization_path' => 'parentPageData']);
            self::fail('The value was not refused.');
        } catch (ValidationException $exception) {
            $violations = $exception->getConstraintViolationList();
            self::assertCount(1, $violations);
            $reason = 'text cannot start with "javascript:", because a site may use it as a link and the browser would run it. Reword it if it is a sentence.';
            self::assertSame(['parentPageData.fields.link', $reason, $reason, [], $data], [$violations[0]->getPropertyPath(), $violations[0]->getMessage(), $violations[0]->getMessageTemplate(), $violations[0]->getParameters(), $violations[0]->getRoot()]);
            self::assertNull($violations[0]->getInvalidValue());
        }
        self::assertSame([], $this->calls);
    }
}
