<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Mercure;

use ApiPlatform\Metadata\Exception\InvalidArgumentException;
use ApiPlatform\Metadata\IriConverterInterface;
use Silverback\ApiComponentsBundle\DataCollector\CwaCollectorData;
use Silverback\ApiComponentsBundle\Exception\InvalidArgumentException as RouteNotFoundException;
use Silverback\ApiComponentsBundle\Helper\Publishable\PublishableStatusChecker;
use Silverback\ApiComponentsBundle\Utility\ApiResourceRouteFinder;
use Symfony\Component\Mercure\HubInterface;
use Symfony\Component\Mercure\Jwt\TokenFactoryInterface;
use Symfony\Component\Mercure\Jwt\TokenProviderInterface;
use Symfony\Component\Mercure\ProtocolVersion;
use Symfony\Component\Mercure\RemoteHubInterface;
use Symfony\Component\Mercure\Update;

class PublishableAwareHub implements RemoteHubInterface
{
    public function __construct(private HubInterface $decorated, private PublishableStatusChecker $publishableStatusChecker, private IriConverterInterface $iriConverter, private readonly ApiResourceRouteFinder $routeFinder, private readonly ?CwaCollectorData $collectorData = null)
    {
    }

    public function getUrl(): string
    {
        if (!method_exists($this->decorated, 'getUrl')) {
            throw new \LogicException(\sprintf('The decorated hub "%s" has no internal URL.', $this->decorated::class));
        }

        return $this->decorated->getUrl();
    }

    public function getPublicUrl(): string
    {
        return $this->decorated->getPublicUrl();
    }

    public function getProvider(): TokenProviderInterface
    {
        if (!method_exists($this->decorated, 'getProvider')) {
            throw new \LogicException(\sprintf('The decorated hub "%s" has no token provider.', $this->decorated::class));
        }

        return $this->decorated->getProvider();
    }

    public function getFactory(): ?TokenFactoryInterface
    {
        return $this->decorated->getFactory();
    }

    public function getProtocolVersion(): ProtocolVersion
    {
        return $this->decorated->getProtocolVersion();
    }

    public function getCookieName(): string
    {
        return $this->decorated->getCookieName();
    }

    public function publish(Update $update): string
    {
        $data = json_decode($update->getData(), true);
        $iri = \is_array($data) ? $data['@id'] ?? null : null;
        if (!\is_string($iri) || $this->isPublicDelete($update, $data) || null === $resourceClass = $this->findHiddenPublishableClass($iri)) {
            return $this->decorated->publish($update);
        }

        $topics = DraftTopic::with($update->getTopics());
        $this->collectorData?->recordMercurePrivateUpgrade($topics, $resourceClass);

        return $this->decorated->publish(new Update(topics: $topics, data: $update->getData(), private: true, id: $update->getId(), type: $update->getType(), retry: $update->getRetry()));
    }

    private function findHiddenPublishableClass(string $iri): ?string
    {
        $attributeReader = $this->publishableStatusChecker->getAttributeReader();

        try {
            $resource = $this->iriConverter->getResourceFromIri($iri, ['filters' => ['published' => true]]);
        } catch (InvalidArgumentException) {
            $resourceClass = $this->findResourceClass($iri);

            return null !== $resourceClass && $attributeReader->isConfigured($resourceClass) ? $resourceClass : null;
        }

        return $attributeReader->isConfigured($resource) && !$this->publishableStatusChecker->isActivePublishedAt($resource) ? $resource::class : null;
    }

    private function findResourceClass(string $iri): ?string
    {
        try {
            return $this->routeFinder->findByIri($iri)['_api_resource_class'];
        } catch (RouteNotFoundException) {
            return null;
        }
    }

    private function isPublicDelete(Update $update, array $data): bool
    {
        if (['@id'] !== array_keys($data)) {
            return false;
        }

        foreach ($update->getTopics() as $topic) {
            if (str_contains($topic, '?draft=1')) {
                return false;
            }
        }

        return true;
    }
}
