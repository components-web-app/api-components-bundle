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

use PHPUnit\Framework\TestCase;
use Silverback\ApiComponentsBundle\Entity\Core\AbstractPageData;
use Silverback\ApiComponentsBundle\Entity\Core\Page;
use Silverback\ApiComponentsBundle\Metadata\Factory\PageDataMetadataFactoryInterface;
use Silverback\ApiComponentsBundle\Serializer\Normalizer\PageDataNormalizer;
use Silverback\ApiComponentsBundle\Serializer\ResourceMetadata\ResourceMetadataProvider;
use Symfony\Component\Serializer\Normalizer\NormalizerInterface;

class PageDataNormalizerTest extends TestCase
{
    private PageDataNormalizer $normalizer;

    protected function setUp(): void
    {
        $this->normalizer = new PageDataNormalizer(
            $this->createStub(PageDataMetadataFactoryInterface::class),
            $this->createStub(ResourceMetadataProvider::class)
        );
    }

    public function test_supports_normalization_returns_false_for_traversable_object(): void
    {
        $traversablePageData = new class extends AbstractPageData implements \IteratorAggregate {
            public Page $page;

            public function getIterator(): \Traversable
            {
                return new \ArrayIterator([]);
            }
        };

        $this->assertFalse($this->normalizer->supportsNormalization($traversablePageData));
    }

    public function test_supports_normalization_returns_false_for_non_object(): void
    {
        $this->assertFalse($this->normalizer->supportsNormalization('not an object'));
        $this->assertFalse($this->normalizer->supportsNormalization(42));
        $this->assertFalse($this->normalizer->supportsNormalization(null));
    }

    public function test_supports_normalization_returns_false_for_non_page_data_object(): void
    {
        $this->assertFalse($this->normalizer->supportsNormalization(new \stdClass()));
    }

    public function test_supports_normalization_returns_true_for_abstract_page_data(): void
    {
        $pageData = new class extends AbstractPageData {
            public Page $page;
        };

        $this->assertTrue($this->normalizer->supportsNormalization($pageData));
    }

    public function test_supports_normalization_returns_false_when_already_called_context(): void
    {
        $pageData = new class extends AbstractPageData {
            public Page $page;
        };

        $context = ['PAGE_DATA_NORMALIZER_ALREADY_CALLED' => [spl_object_id($pageData)]];

        $this->assertFalse($this->normalizer->supportsNormalization($pageData, null, $context));
    }

    public function test_supports_normalization_returns_false_for_object_without_id(): void
    {
        $objectWithoutId = new class {
        };

        $this->assertFalse($this->normalizer->supportsNormalization($objectWithoutId));
    }

    public function test_page_data_embedded_in_other_page_data_with_the_same_id_is_supported_within_its_normalization(): void
    {
        $pageData = new class extends AbstractPageData {
            public Page $page;
        };
        $embedded = clone $pageData;
        $inner = $this->createStub(NormalizerInterface::class);
        $inner->method('normalize')->willReturnCallback(fn (object $object, ?string $format, array $context): array => [
            $this->normalizer->supportsNormalization($pageData, $format, $context),
            $this->normalizer->supportsNormalization($embedded, $format, $context),
        ]);
        $this->normalizer->setNormalizer($inner);

        $this->assertSame([false, true], $this->normalizer->normalize($pageData));
    }
}
