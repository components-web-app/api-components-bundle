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
use Silverback\ApiComponentsBundle\ApiResource\ResourceManifest;
use Silverback\ApiComponentsBundle\Entity\Core\Page;
use Silverback\ApiComponentsBundle\HttpCache\CwaTagCollector;
use Silverback\ApiComponentsBundle\Serializer\Normalizer\ResourceManifestNormalizer;
use Symfony\Component\Serializer\Normalizer\NormalizerInterface;

class ResourceManifestNormalizerTest extends TestCase
{
    public function test_the_manifest_is_the_depth_groups_of_its_entity_normalized_in_the_manifest_context(): void
    {
        $page = new Page();
        $page->reference = 'page';
        $page->layout = null;
        $calls = [];
        $inner = $this->createMock(NormalizerInterface::class);
        $inner->expects(self::once())->method('normalize')
            ->with($page, 'jsonld', self::callback(static fn (array $context): bool => true === $context[CwaTagCollector::MANIFEST_CONTEXT_KEY]))
            ->willReturnCallback(static function () use (&$calls): array {
                $calls[] = 'normalize';

                return ['@id' => '/_/pages/1'];
            });

        $manifest = new ResourceManifest();
        $manifest->entity = $page;
        $normalizer = new ResourceManifestNormalizer();
        $normalizer->setNormalizer($inner);

        self::assertSame(['resource_iris' => [['iri' => '/_/pages/1', 'children' => []]]], $normalizer->normalize($manifest, 'jsonld'));
        self::assertSame(['normalize'], $calls);
    }
}
