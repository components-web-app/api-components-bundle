<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Tests\Mcp;

use ApiPlatform\Metadata\IriConverterInterface;
use ApiPlatform\Metadata\ResourceClassResolverInterface;
use Doctrine\Persistence\ManagerRegistry;
use Doctrine\Persistence\ObjectManager;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Silverback\ApiComponentsBundle\Entity\Core\FileInfo;
use Silverback\ApiComponentsBundle\Entity\Core\Page;
use Silverback\ApiComponentsBundle\Entity\Core\SiteConfigParameter;
use Silverback\ApiComponentsBundle\Mcp\Serializer\NonContentNormalizer;
use Silverback\ApiComponentsBundle\Mcp\ToolRequest;
use Silverback\ApiComponentsBundle\Mercure\MercureResourcePublisher;
use Silverback\ApiComponentsBundle\Model\Form\FormView;
use Silverback\ApiComponentsBundle\Model\Uploadable\MediaObject;
use Silverback\ApiComponentsBundle\Serializer\ResourceMetadata\ResourceMetadata;
use Silverback\ApiComponentsBundle\Tests\Functional\TestBundle\Entity\DummyComponent;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Security\Core\User\InMemoryUser;

#[CoversClass(NonContentNormalizer::class)]
final class NonContentNormalizerTest extends TestCase
{
    public function test_content_files_metadata_and_values_are_left_alone(): void
    {
        foreach ([new Page(), new DummyComponent(), self::instance(MediaObject::class), new ResourceMetadata(), new \DateTimeImmutable(), new \stdClass(), 'text', null, []] as $data) {
            self::assertFalse($this->normalizer()->supportsNormalization($data));
        }
    }

    public function test_a_resource_that_is_not_content_is_only_its_iri(): void
    {
        $parameter = new SiteConfigParameter();

        self::assertTrue($this->normalizer()->supportsNormalization($parameter));
        self::assertSame('/iri', $this->normalizer()->normalize($parameter));
    }

    public function test_a_user_an_entity_and_a_form_are_nothing(): void
    {
        foreach ([new InMemoryUser('a', null), self::instance(FileInfo::class), self::instance(FormView::class)] as $data) {
            self::assertTrue($this->normalizer()->supportsNormalization($data));
            self::assertNull($this->normalizer()->normalize($data));
        }
    }

    public function test_only_what_a_tool_reads_is_changed(): void
    {
        self::assertFalse($this->normalizer(false)->supportsNormalization(new SiteConfigParameter()));
        self::assertFalse($this->normalizer()->supportsNormalization(new SiteConfigParameter(), null, [MercureResourcePublisher::NORMALIZATION_CONTEXT_KEY => true]));
        self::assertSame(['object' => false], $this->normalizer()->getSupportedTypes(null));
    }

    /**
     * @param class-string $class
     */
    private static function instance(string $class): object
    {
        return (new \ReflectionClass($class))->newInstanceWithoutConstructor();
    }

    private function normalizer(bool $isReadByTool = true): NonContentNormalizer
    {
        $request = Request::create('/x');
        if ($isReadByTool) {
            ToolRequest::mark(null, $request);
        }
        $requestStack = new RequestStack();
        $requestStack->push($request);
        $resources = self::createStub(ResourceClassResolverInterface::class);
        $resources->method('isResourceClass')->willReturnCallback(static fn (string $class): bool => \in_array($class, [SiteConfigParameter::class, MediaObject::class, ResourceMetadata::class], true));
        $registry = self::createStub(ManagerRegistry::class);
        $registry->method('getManagerForClass')->willReturnCallback(static fn (string $class): ?ObjectManager => FileInfo::class === $class ? self::createStub(ObjectManager::class) : null);
        $iriConverter = self::createStub(IriConverterInterface::class);
        $iriConverter->method('getIriFromResource')->willReturn('/iri');

        return new NonContentNormalizer($requestStack, $resources, $registry, $iriConverter);
    }
}
