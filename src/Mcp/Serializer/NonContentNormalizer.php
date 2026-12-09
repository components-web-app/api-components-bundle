<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Mcp\Serializer;

use ApiPlatform\Metadata\IriConverterInterface;
use ApiPlatform\Metadata\ResourceClassResolverInterface;
use Doctrine\Persistence\ManagerRegistry;
use Silverback\ApiComponentsBundle\Mcp\ContentClasses;
use Silverback\ApiComponentsBundle\Mcp\ToolRequest;
use Silverback\ApiComponentsBundle\Mercure\MercureResourcePublisher;
use Silverback\ApiComponentsBundle\Model\Form\FormView;
use Silverback\ApiComponentsBundle\Model\Uploadable\MediaObject;
use Silverback\ApiComponentsBundle\Serializer\ResourceMetadata\ResourceMetadataInterface;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Component\Serializer\Normalizer\NormalizerInterface;

final readonly class NonContentNormalizer implements NormalizerInterface
{
    public function __construct(
        private RequestStack $requestStack,
        private ResourceClassResolverInterface $resourceClassResolver,
        private ManagerRegistry $registry,
        private IriConverterInterface $iriConverter,
    ) {
    }

    public function normalize(mixed $data, ?string $format = null, array $context = []): ?string
    {
        return $this->resourceClassResolver->isResourceClass($data::class) ? $this->iriConverter->getIriFromResource($data) : null;
    }

    public function supportsNormalization(mixed $data, ?string $format = null, array $context = []): bool
    {
        return \is_object($data)
            && ToolRequest::isReadByTool($this->requestStack->getCurrentRequest())
            && !isset($context[MercureResourcePublisher::NORMALIZATION_CONTEXT_KEY])
            && !$this->isContent($data);
    }

    public function getSupportedTypes(?string $format): array
    {
        return ['object' => false];
    }

    private function isContent(object $data): bool
    {
        if ($data instanceof MediaObject || $data instanceof ResourceMetadataInterface || ContentClasses::contain($data::class) || \in_array($data::class, ContentClasses::RESPONSES, true)) {
            return true;
        }

        return !$data instanceof FormView
            && !$data instanceof UserInterface
            && !$this->resourceClassResolver->isResourceClass($data::class)
            && null === $this->registry->getManagerForClass($data::class);
    }
}
