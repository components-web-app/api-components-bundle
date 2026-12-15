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
use ApiPlatform\Metadata\Resource\Factory\ResourceMetadataCollectionFactoryInterface;
use ApiPlatform\State\SerializerContextBuilderInterface;
use Doctrine\Persistence\ManagerRegistry;
use Silverback\ApiComponentsBundle\Helper\Realtime\LastWriteResolver;
use Silverback\ApiComponentsBundle\Message\PublishMercureUpdatesMessage;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Component\Serializer\SerializerInterface;

final readonly class WriterResourceReader
{
    public const string FIREWALL_NAME = 'cwa_mercure_writer';

    /**
     * @param iterable<CallerScopedStateInterface> $callerScopedStates
     * @param array<string, list<string>>          $formats
     */
    public function __construct(
        private SerializerInterface $serializer,
        private SerializerContextBuilderInterface $serializerContextBuilder,
        private ResourceMetadataCollectionFactoryInterface $resourceMetadataFactory,
        private ManagerRegistry $registry,
        private TokenStorageInterface $tokenStorage,
        private iterable $callerScopedStates,
        private array $formats,
    ) {
    }

    public function read(PublishMercureUpdatesMessage $message): ?string
    {
        if ([] === $message->identifier || \in_array(null, $message->identifier, true)) {
            return null;
        }

        $object = $this->registry->getManagerForClass($message->resourceClass)?->find($message->resourceClass, $message->identifier);
        if (null === $object) {
            return null;
        }

        $token = $this->tokenStorage->getToken();
        $restores = [];
        foreach ($this->callerScopedStates as $callerScopedState) {
            $restores[] = $callerScopedState->isolate();
        }
        $this->tokenStorage->setToken($this->writerToken($message->writer));

        try {
            $request = Request::create($message->iri, Request::METHOD_GET, [], [], [], $message->server);
            $context = $this->serializerContextBuilder->createFromRequest($request, true, [
                'operation' => $this->resourceMetadataFactory->create($message->resourceClass)->getOperation(),
                'resource_class' => $message->resourceClass,
            ]);
            $context = array_merge($context, $message->options['normalization_context'] ?? [], [
                MercureResourcePublisher::NORMALIZATION_CONTEXT_KEY => true,
                LastWriteResolver::CONTEXT_KEY => $message->lastWrite,
            ]);

            return $this->serializer->serialize($object, (string) array_key_first($this->formats), $context);
        } catch (InvalidArgumentException) {
            return null;
        } finally {
            $this->tokenStorage->setToken($token);
            foreach (array_reverse($restores) as $restore) {
                $restore();
            }
        }
    }

    /**
     * @param array{class: class-string, id: string}|null $writer
     */
    private function writerToken(?array $writer): ?TokenInterface
    {
        if (null === $writer) {
            return null;
        }

        $user = $this->registry->getManagerForClass($writer['class'])?->find($writer['class'], $writer['id']);
        if (!$user instanceof UserInterface) {
            return null;
        }

        return new UsernamePasswordToken($user, self::FIREWALL_NAME, $user->getRoles());
    }
}
