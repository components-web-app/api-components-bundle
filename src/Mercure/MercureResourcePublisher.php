<?php

/*
 * This file is part of the CWA API Bundle
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Cwa\ApiBundle\Mercure;

use ApiPlatform\Metadata\Exception\InvalidArgumentException;
use ApiPlatform\Metadata\Exception\OperationNotFoundException;
use ApiPlatform\Metadata\Exception\RuntimeException;
use ApiPlatform\Metadata\IriConverterInterface;
use ApiPlatform\Metadata\Resource\Factory\ResourceMetadataCollectionFactoryInterface;
use ApiPlatform\Metadata\ResourceClassResolverInterface;
use ApiPlatform\Metadata\UrlGeneratorInterface;
use Cwa\ApiBundle\DataCollector\CwaCollectorData;
use Cwa\ApiBundle\Entity\Core\AbstractComponent;
use Cwa\ApiBundle\Entity\Core\AbstractPage;
use Cwa\ApiBundle\Entity\Core\ComponentPosition;
use Cwa\ApiBundle\Entity\Core\Route;
use Cwa\ApiBundle\Entity\User\AbstractUser;
use Cwa\ApiBundle\Helper\Publishable\PublishableStatusChecker;
use Cwa\ApiBundle\Helper\Realtime\LastWriteResolver;
use Cwa\ApiBundle\HttpCache\ResourceChangedPropagatorInterface;
use Cwa\ApiBundle\Message\PublishMercureUpdatesMessage;
use Cwa\ApiBundle\MessageHandler\PublishMercureUpdatesHandler;
use Cwa\ApiBundle\Metadata\Factory\ComponentUsageMetadataFactory;
use Cwa\ApiBundle\Utility\PublicationDate;
use Cwa\ApiBundle\Utility\ResourceClassInfoTrait;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\PersistentCollection;
use Doctrine\Persistence\ManagerRegistry;
use Psr\Log\LoggerInterface;
use Symfony\Component\ExpressionLanguage\ExpressionFunction;
use Symfony\Component\ExpressionLanguage\ExpressionLanguage;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Mercure\Exception\RuntimeException as MercureRuntimeException;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Transport\Sender\SendersLocatorInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface as HttpClientExceptionInterface;
use Symfony\Contracts\Service\ResetInterface;

class MercureResourcePublisher implements ResourceChangedPropagatorInterface, ResetInterface
{
    use DispatchTrait;
    use ResourceClassInfoTrait;
    private const ALLOWED_KEYS = [
        'topics' => true,
        'data' => true,
        'private' => true,
        'id' => true,
        'type' => true,
        'retry' => true,
        'normalization_context' => true,
        'hub' => true,
        'enable_async_update' => true,
    ];
    private const array MESSAGE_OPTIONS = [
        'data' => true,
        'private' => true,
        'id' => true,
        'type' => true,
        'retry' => true,
        'normalization_context' => true,
    ];
    public const string NORMALIZATION_CONTEXT_KEY = 'cwa_api_mercure_update';

    private readonly ?ExpressionLanguage $expressionLanguage;
    private \SplObjectStorage $createdObjects;
    private \SplObjectStorage $updatedObjects;
    private \SplObjectStorage $deletedObjects;
    private bool $isPropagating = false;

    /** @var list<PublishMercureUpdatesMessage> */
    private array $queued = [];

    public function __construct(
        private readonly IriConverterInterface $iriConverter,
        private readonly RequestStack $requestStack,
        private readonly PublishableStatusChecker $publishableStatusChecker,
        private readonly ManagerRegistry $registry,
        private readonly PublishMercureUpdatesHandler $publishUpdatesHandler,
        ResourceMetadataCollectionFactoryInterface $resourceMetadataFactory,
        ResourceClassResolverInterface $resourceClassResolver,
        ?MessageBusInterface $messageBus = null,
        private readonly ?SendersLocatorInterface $sendersLocator = null,
        private readonly ?TokenStorageInterface $tokenStorage = null,
        ?ExpressionLanguage $expressionLanguage = null,
        private readonly ?CwaCollectorData $collectorData = null,
        private readonly ?LoggerInterface $logger = null,
        private readonly ?LastWriteResolver $lastWriteResolver = null,
        private readonly ?ComponentUsageMetadataFactory $componentUsageFactory = null,
    ) {
        $this->reset();
        $this->resourceClassResolver = $resourceClassResolver;
        $this->resourceMetadataFactory = $resourceMetadataFactory;
        $this->messageBus = $messageBus;
        $this->expressionLanguage = $expressionLanguage ?? (class_exists(ExpressionLanguage::class) ? new ExpressionLanguage() : null);
        if ($this->expressionLanguage) {
            $rawurlencode = ExpressionFunction::fromPhp('rawurlencode', 'escape');
            $this->expressionLanguage->addFunction($rawurlencode);

            $this->expressionLanguage->addFunction(
                new ExpressionFunction('iri', static fn (string $apiResource, int $referenceType = UrlGeneratorInterface::ABS_URL): string => \sprintf('iri(%s, %d)', $apiResource, $referenceType), static fn (array $arguments, $apiResource, int $referenceType = UrlGeneratorInterface::ABS_URL): string => $iriConverter->getIriFromResource($apiResource, $referenceType))
            );
        }
    }

    public function reset(): void
    {
        $this->clearCollected();
        $this->queued = [];
    }

    private function clearCollected(): void
    {
        $this->createdObjects = new \SplObjectStorage();
        $this->updatedObjects = new \SplObjectStorage();
        $this->deletedObjects = new \SplObjectStorage();
        $this->isPropagating = false;
    }

    public function add(object $item, ?string $type = null): void
    {
        $property = \sprintf('%sObjects', $type);
        if (!isset($this->{$property})) {
            throw new \InvalidArgumentException(\sprintf('Cannot collect Mercure resource with type %s : the property %s does not exist.', $type, $property));
        }

        if (!is_iterable($item)) {
            $this->storeObjectToPublish($item, $property);

            return;
        }

        if ($item instanceof PersistentCollection) {
            $item = clone $item;
        }

        foreach ($item as $i) {
            $this->storeObjectToPublish($i, $property);
        }
    }

    private function storeObjectToPublish(object $object, string $property): void
    {
        $options = $this->getObjectMercureOptions($object);
        if (null === $options) {
            return;
        }

        $id = $this->iriConverter->getIriFromResource($object);
        $iri = $this->iriConverter->getIriFromResource($object, UrlGeneratorInterface::ABS_URL);
        $objectData = ['id' => $id, 'iri' => $iri, 'mercureOptions' => $this->normalizeMercureOptions($options, $object), 'leftPublic' => false];

        if ('deletedObjects' === $property) {
            $this->createdObjects->offsetUnset($object);
            $this->updatedObjects->offsetUnset($object);
            $this->deletedObjects[$object] = $objectData;

            return;
        }

        if ('createdObjects' === $property) {
            $this->updatedObjects->offsetUnset($object);
            $this->createdObjects[$object] = $objectData;

            return;
        }

        if ($this->createdObjects->offsetExists($object)) {
            return;
        }

        if ($object instanceof ComponentPosition && $object->isBinned()) {
            if ($this->isBinnedInThisWrite($object)) {
                $this->deletedObjects[$object] = $objectData;
            }

            return;
        }

        $objectData['leftPublic'] = ($this->updatedObjects[$object]['leftPublic'] ?? false) || $this->leftPublicInThisWrite($object);
        $this->updatedObjects[$object] = $objectData;
    }

    private function isDraft(object $object): bool
    {
        $attributeReader = $this->publishableStatusChecker->getAttributeReader();
        if (!$attributeReader->isConfigured($object)) {
            return false;
        }

        if (!$this->publishableStatusChecker->isActivePublishedAt($object)) {
            return true;
        }

        $manager = $this->registry->getManagerForClass($this->getObjectClass($object));

        return $manager instanceof EntityManagerInterface && null !== $manager->getClassMetadata($this->getObjectClass($object))->getFieldValue($object, $attributeReader->getConfiguration($object)->associationName);
    }

    private function leftPublicInThisWrite(object $object): bool
    {
        $manager = $this->registry->getManagerForClass($this->getObjectClass($object));
        if (!$manager instanceof EntityManagerInterface) {
            return false;
        }

        $changeSet = $manager->getUnitOfWork()->getEntityChangeSet($object);
        $attributeReader = $this->publishableStatusChecker->getAttributeReader();
        if ($attributeReader->isConfigured($object) && $this->leftActiveDate($changeSet, $attributeReader->getConfiguration($object)->fieldName)) {
            return true;
        }

        if ($object instanceof AbstractComponent) {
            return !$this->isDraft($object) && array_any($manager->getUnitOfWork()->getScheduledEntityUpdates(), fn (object $entity): bool => $entity instanceof ComponentPosition && $entity->component === $object && $this->isBinnedInThisWrite($entity))
                && 1 === $this->componentUsageFactory?->create($object)->getTotal();
        }

        if ($object instanceof Route) {
            return $this->leftActiveDate($changeSet, 'liveAt')
                || (isset($changeSet['liveUntil']) && !PublicationDate::hasEnded($changeSet['liveUntil'][0]) && PublicationDate::hasEnded($changeSet['liveUntil'][1]));
        }

        if ($object instanceof AbstractPage) {
            return (isset($changeSet['route']) && null !== $changeSet['route'][0] && null === $changeSet['route'][1])
                || isset($changeSet['parentPage'])
                || isset($changeSet['parentPageData']);
        }

        return false;
    }

    private function isBinnedInThisWrite(ComponentPosition $position): bool
    {
        $manager = $this->registry->getManagerForClass(ComponentPosition::class);
        $change = $manager instanceof EntityManagerInterface ? $manager->getUnitOfWork()->getEntityChangeSet($position)['deletedAt'] ?? null : null;

        return null !== $change && null === $change[0];
    }

    private function leftActiveDate(array $changeSet, string $fieldName): bool
    {
        return isset($changeSet[$fieldName]) && PublicationDate::isActive($changeSet[$fieldName][0]) && !PublicationDate::isActive($changeSet[$fieldName][1]);
    }

    private function getObjectMercureOptions(object $object): ?array
    {
        if (null === $resourceClass = $this->getResourceClass($object)) {
            return null;
        }

        try {
            $options = $this->resourceMetadataFactory->create($resourceClass)->getOperation()->getMercure() ?? false;
        } catch (OperationNotFoundException) {
            return null;
        }

        if (\is_string($options)) {
            if (null === $this->expressionLanguage) {
                throw new RuntimeException('The Expression Language component is not installed. Try running "composer require symfony/expression-language".');
            }

            $options = $this->expressionLanguage->evaluate($options, ['object' => $object]);
        }

        if (false === $options) {
            return null;
        }

        if (true === $options) {
            return [];
        }

        if (!\is_array($options)) {
            throw new InvalidArgumentException(\sprintf('The value of the "mercure" attribute of the "%s" resource class must be a boolean, an array of options or an expression returning this array, "%s" given.', $resourceClass, \gettype($options)));
        }

        foreach ($options as $key => $value) {
            if (!isset(self::ALLOWED_KEYS[$key])) {
                throw new InvalidArgumentException(\sprintf('The option "%s" set in the "mercure" attribute of the "%s" resource does not exist. Existing options: "%s"', $key, $resourceClass, implode('", "', array_keys(self::ALLOWED_KEYS))));
            }
        }

        return $options;
    }

    private function normalizeMercureOptions(array $options, object $object): array
    {
        $options['enable_async_update'] ??= true;

        if ($options['topics'] ?? false) {
            $topics = [];
            foreach ((array) $options['topics'] as $topic) {
                if (!\is_string($topic) || !str_starts_with($topic, '@=')) {
                    $topics[] = $topic;
                    continue;
                }

                if (null === $this->expressionLanguage) {
                    throw new \LogicException('The "@=" expression syntax cannot be used without the Expression Language component. Try running "composer require symfony/expression-language".');
                }

                $topics[] = $this->expressionLanguage->evaluate(substr($topic, 2), ['object' => $object]);
            }

            $options['topics'] = $topics;
        }

        return $options;
    }

    public function propagate(): void
    {
        if ($this->isPropagating) {
            return;
        }
        $this->isPropagating = true;
        $messages = [];
        try {
            foreach ($this->createdObjects as $object) {
                $messages[] = $this->createMessage($object, $this->createdObjects[$object], PublishMercureUpdatesMessage::CREATE);
            }

            foreach ($this->updatedObjects as $object) {
                $messages[] = $this->createMessage($object, $this->updatedObjects[$object], PublishMercureUpdatesMessage::UPDATE);
            }

            foreach ($this->deletedObjects as $object) {
                $messages[] = $this->createMessage($object, $this->deletedObjects[$object], PublishMercureUpdatesMessage::DELETE);
            }
        } finally {
            $this->isPropagating = false;
            $this->clearCollected();
        }

        foreach ($messages as [$message, $asyncEnabled]) {
            $this->send($message, $asyncEnabled);
        }
    }

    public function onKernelTerminate(): void
    {
        $queued = $this->queued;
        $this->queued = [];
        try {
            foreach ($queued as $message) {
                $this->publishUpdatesHandler->publish($message);
            }
        } finally {
            $this->queued = [];
        }
    }

    /**
     * @return array{PublishMercureUpdatesMessage, bool}
     */
    private function createMessage(object $object, array $objectData, string $type): array
    {
        $options = $objectData['mercureOptions'];
        $resourceClass = $this->getObjectClass($object);
        $isDelete = PublishMercureUpdatesMessage::DELETE === $type;

        $message = new PublishMercureUpdatesMessage(
            type: $type,
            resourceClass: $resourceClass,
            identifier: $isDelete ? [] : $this->identifier($object, $resourceClass),
            iri: $objectData['id'],
            absoluteIri: $objectData['iri'],
            topics: $options['topics'] ?? $objectData['iri'],
            options: array_intersect_key($options, self::MESSAGE_OPTIONS),
            hub: $options['hub'] ?? null,
            draft: !$isDelete && !isset($options['data']) && $this->isDraft($object),
            leftPublic: $objectData['leftPublic'],
            server: AnonymousResourceReader::deploymentServer($this->requestStack->getMainRequest()),
            writer: $isDelete ? null : $this->writer(),
            lastWrite: $this->lastWriteResolver?->resolve(),
        );

        foreach ((array) $message->topics as $topic) {
            $this->collectorData?->recordMercurePublication($topic);
        }

        return [$message, (bool) $options['enable_async_update']];
    }

    /**
     * @return array<string, mixed>
     */
    private function identifier(object $object, string $resourceClass): array
    {
        $manager = $this->registry->getManagerForClass($resourceClass);
        if (!$manager instanceof EntityManagerInterface) {
            return [];
        }

        return array_map(static fn (mixed $value): mixed => $value instanceof \Stringable ? (string) $value : $value, $manager->getClassMetadata($resourceClass)->getIdentifierValues($object));
    }

    /**
     * @return array{class: class-string, id: string}|null
     */
    private function writer(): ?array
    {
        $user = $this->tokenStorage?->getToken()?->getUser();
        if (!$user instanceof AbstractUser || null === $user->getId()) {
            return null;
        }

        $class = $this->getObjectClass($user);
        if (null === $this->registry->getManagerForClass($class)) {
            return null;
        }

        return ['class' => $class, 'id' => (string) $user->getId()];
    }

    private function send(PublishMercureUpdatesMessage $message, bool $asyncEnabled): void
    {
        if ($asyncEnabled && $this->messageBus && $this->isRoutedToTransport($message)) {
            try {
                $this->dispatch($message);
            } catch (MercureRuntimeException|HttpClientExceptionInterface $exception) {
                PublishMercureUpdatesHandler::logPublishFailure($this->logger, (array) $message->topics, $message->absoluteIri, $exception);
            }

            return;
        }

        if (null !== $this->requestStack->getMainRequest()) {
            $this->queued[] = $message;

            return;
        }

        $this->publishUpdatesHandler->publish($message);
    }

    private function isRoutedToTransport(PublishMercureUpdatesMessage $message): bool
    {
        foreach ($this->sendersLocator?->getSenders(new Envelope($message)) ?? [] as $sender) {
            return true;
        }

        return false;
    }
}
