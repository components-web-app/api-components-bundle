<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\ApiResource;

use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Get;
use Silverback\ApiComponentsBundle\DataProvider\StateProvider\BundleVersionStateProvider;
use Symfony\Component\Serializer\Normalizer\AbstractObjectNormalizer;

#[ApiResource]
#[Get(
    uriTemplate: '/version',
    cacheHeaders: ['public' => false, 'no_store' => true],
    normalizationContext: [AbstractObjectNormalizer::SKIP_NULL_VALUES => false],
    security: "is_granted('ROLE_CMS_ADMIN')",
    provider: BundleVersionStateProvider::class,
)]
final readonly class BundleVersion
{
    public function __construct(public string $version, public ?string $reference)
    {
    }
}
