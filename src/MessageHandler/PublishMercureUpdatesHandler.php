<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\MessageHandler;

use Psr\Log\LoggerInterface;
use Silverback\ApiComponentsBundle\Mercure\AnonymousResourceReader;
use Silverback\ApiComponentsBundle\Mercure\DraftTopic;
use Silverback\ApiComponentsBundle\Mercure\WriterResourceReader;
use Silverback\ApiComponentsBundle\Message\PublishMercureUpdatesMessage;
use Symfony\Component\Mercure\Exception\RuntimeException as MercureRuntimeException;
use Symfony\Component\Mercure\HubRegistry;
use Symfony\Component\Mercure\Update;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface as HttpClientExceptionInterface;

final readonly class PublishMercureUpdatesHandler
{
    private const string SERIALIZATION_ID_PATTERN = '~"@id":"[^"]*(?:\\.well-known(?:\\\\/|/)genid|media_objects)(?:\\\\/|/)[^"]*"~';

    /**
     * @param array<string, list<string>> $formats
     */
    public function __construct(
        private HubRegistry $hubRegistry,
        private AnonymousResourceReader $anonymousResourceReader,
        private WriterResourceReader $writerResourceReader,
        private array $formats,
        private ?LoggerInterface $logger = null,
    ) {
    }

    public function __invoke(PublishMercureUpdatesMessage $message): void
    {
        $hub = $this->hubRegistry->getHub($message->hub);
        foreach ($this->updates($message) as $update) {
            $hub->publish($update);
        }
    }

    public function publish(PublishMercureUpdatesMessage $message): void
    {
        $hub = $this->hubRegistry->getHub($message->hub);
        foreach ($this->updates($message) as $update) {
            try {
                $hub->publish($update);
            } catch (MercureRuntimeException|HttpClientExceptionInterface $exception) {
                self::logPublishFailure($this->logger, $update->getTopics(), $message->absoluteIri, $exception);
            }
        }
    }

    /**
     * @param list<string> $topics
     */
    public static function logPublishFailure(?LoggerInterface $logger, array $topics, string $resourceIri, \Throwable $exception): void
    {
        $logger?->error(\sprintf('The Mercure update for "%s" could not be published and was dropped; the write itself was saved: %s', implode('", "', $topics), $exception->getMessage()), [
            'topics' => $topics,
            'resource' => $resourceIri,
            'exception' => $exception,
        ]);
    }

    /**
     * @return list<Update>
     */
    public function updates(PublishMercureUpdatesMessage $message): array
    {
        $topics = $message->topics;
        $id = DraftTopic::without($message->iri);
        $deleteData = json_encode(['@id' => $id], \JSON_THROW_ON_ERROR);

        if (PublishMercureUpdatesMessage::DELETE === $message->type) {
            $updates = [$this->buildUpdate($topics, $deleteData, $message)];
            if (null !== $message->lastWrite) {
                $updates[] = $this->buildUpdate(DraftTopic::with($topics), json_encode(['@id' => $id, '_metadata' => ['deleted' => true, 'lastWrite' => $message->lastWrite]], \JSON_THROW_ON_ERROR), $message, true);
            }

            return $updates;
        }

        if (isset($message->options['data'])) {
            return [$this->buildUpdate($topics, $message->options['data'], $message)];
        }

        if ($message->draft) {
            $writerData = $this->writerResourceReader->read($message);
            $updates = [];
            if ($message->leftPublic) {
                $updates[] = $this->buildUpdate(DraftTopic::without($topics), $deleteData, $message);
            }
            if (null !== $writerData) {
                $updates[] = $this->buildUpdate(DraftTopic::with($topics), $writerData, $message, true);
            }

            return $updates;
        }

        $publicData = $this->anonymousResourceReader->read($message->iri, $this->acceptedMimeType(), $message->server);
        $updates = [];
        if (null !== $publicData) {
            $updates[] = $this->buildUpdate($topics, $publicData, $message);
        } elseif ($message->leftPublic) {
            $updates[] = $this->buildUpdate($topics, $deleteData, $message);
        }
        $writerData = $this->writerResourceReader->read($message);
        if (null !== $writerData && (null === $publicData || self::withoutSerializationIds($writerData) !== self::withoutSerializationIds($publicData))) {
            $updates[] = $this->buildUpdate(DraftTopic::with($topics), $writerData, $message, true);
        }

        return $updates;
    }

    private static function withoutSerializationIds(string $data): string
    {
        return (string) preg_replace(self::SERIALIZATION_ID_PATTERN, '', $data);
    }

    private function acceptedMimeType(): string
    {
        $mimeTypes = (array) current($this->formats);

        return (string) reset($mimeTypes);
    }

    /**
     * @param string|list<string> $topics
     */
    private function buildUpdate(string|array $topics, string $data, PublishMercureUpdatesMessage $message, bool $private = false): Update
    {
        $options = $message->options;

        return new Update($topics, $data, $private || ($options['private'] ?? false), $options['id'] ?? null, $options['type'] ?? null, $options['retry'] ?? null);
    }
}
