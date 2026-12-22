<?php

/*
 * This file is part of the CWA API Bundle
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Cwa\ApiBundle\Helper\ChangeHistory;

use ApiPlatform\Metadata\Exception\ExceptionInterface;
use ApiPlatform\Metadata\IriConverterInterface;
use Cwa\ApiBundle\AttributeReader\PublishableAttributeReader;
use Cwa\ApiBundle\AttributeReader\UploadableAttributeReader;
use Cwa\ApiBundle\Entity\Core\ComponentGroup;
use Cwa\ApiBundle\Entity\Core\ComponentPosition;
use Cwa\ApiBundle\Entity\Core\Route;
use Cwa\ApiBundle\Event\ChangeHistoryRestoreEvent;
use Cwa\ApiBundle\Exception\ResourceVersionConflictException;
use Cwa\ApiBundle\Helper\Realtime\LastWriteResolver;
use Cwa\ApiBundle\Helper\SubRequest\EntityManagers;
use Cwa\ApiBundle\Helper\SubRequest\SubRequestKernel;
use Cwa\ApiBundle\Helper\SubRequest\SubRequests;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityNotFoundException;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;
use Symfony\Component\PropertyAccess\PropertyAccess;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

/**
 * @phpstan-type Plan array{entry: array<string, mixed>, resource: object, target: object, class: class-string, changes: array<string, array<string, mixed>>, write: array<string, mixed>, isOrder: bool, isDate: bool, result: string, files: array{restorable: false, reason: string, fields: list<string>}|null}
 */
final readonly class ChangeHistoryRestore
{
    public const string GONE = 'The resource of this version no longer exists.';
    public const string IN_BIN = 'This is in the bin. Restore it from the bin, or move it to another place, first.';
    public const string PLACE_GONE = 'The component group this version puts the component back in no longer exists.';
    public const string OTHER_ITEM = 'A different item now has this address, so this version is not one of its own.';
    public const string RACE = 'The content changed while this version was being restored. Compare it with the current state.';
    public const string REASON_GONE = 'gone';
    public const string REASON_GROUP_GONE = 'group_gone';
    public const string REASON_BINNED = 'binned';
    public const string REASON_CHANGED = 'changed';
    public const string REASON_ADDRESS_REUSED = 'address_reused';
    public const string DRAFT = 'draft';
    public const string LIVE = 'live';
    public const string FILES_NOT_KEPT = 'not_kept';
    public const string AFTER = 'after';
    public const string BEFORE = 'before';

    public function __construct(
        private ChangeHistoryReaderInterface $reader,
        private Snapshots $snapshots,
        private FieldAccess $fieldAccess,
        private ChangeHistoryRecorder $recorder,
        private ManagerRegistry $registry,
        private IriConverterInterface $iriConverter,
        private PublishableAttributeReader $publishableAttributeReader,
        private UploadableAttributeReader $uploadableAttributeReader,
        private SubRequestKernel $subRequestKernel,
        private RequestStack $requestStack,
        private EventDispatcherInterface $eventDispatcher,
    ) {
    }

    public function preview(string $id, bool $before = false): Response
    {
        $plan = $this->plan($id, $before);
        if ($plan instanceof Response) {
            return $plan;
        }

        return self::private(new JsonResponse(['changes' => (object) $plan['changes'], 'result' => $plan['result']] + self::filesNotice($plan)));
    }

    public function restore(string $id, bool $before = false): Response
    {
        $plan = $this->plan($id, $before);
        if ($plan instanceof Response) {
            return $plan;
        }
        $entry = $plan['entry'];
        $write = $plan['write'];
        if ([] !== $write) {
            $this->eventDispatcher->dispatch(new ChangeHistoryRestoreEvent($plan['resource'], $plan['target'], $write, $plan['isDate']));
        }

        $response = null;
        try {
            $this->recorder->recordRestore($plan['resource'], (string) $entry['resource'], ['id' => (string) $entry['id'], 'createdAt' => (string) $entry['createdAt'], 'version' => $before ? self::BEFORE : self::AFTER], $this->snapshots->label($plan['target'], $write), function () use ($plan, $write, &$response): bool {
                if ([] === $write) {
                    return true;
                }
                $response = $plan['isOrder']
                    ? $this->send($plan['entry']['resource'] . '/order', $write, null)
                    : $this->send((string) $this->iriConverter->getIriFromResource($plan['target']), $write, $this->rowVersion($plan['target']));

                return $response->isSuccessful();
            });
        } catch (ResourceVersionConflictException) {
            EntityManagers::clear($this->registry);
            $resource = $this->resource((string) $entry['resource']);

            return self::conflict(self::REASON_CHANGED, self::RACE, null === $resource ? null : $this->current($resource, $plan['isOrder'], $plan['isDate'], array_keys($write)));
        }
        if ($response instanceof Response && !$response->isSuccessful()) {
            return self::private($response);
        }

        return self::private(new JsonResponse([
            'result' => $plan['result'],
            'entry' => $this->reader->latest((string) $entry['resource']),
            'resource' => null === $response ? null : json_decode((string) $response->getContent(), false),
        ] + self::filesNotice($plan)));
    }

    /**
     * @return Plan|Response
     */
    private function plan(string $id, bool $before): array|Response
    {
        $entry = $this->reader->find($id, true) ?? throw new NotFoundHttpException('There is no such change.');
        if (!\in_array($entry['kind'], ChangeHistoryReader::RESTORABLE, true)) {
            throw new UnprocessableEntityHttpException(\sprintf('A %s has no version to restore.', $entry['kind']));
        }
        if ($before && ChangeHistoryRecorder::CREATE === $entry['kind']) {
            throw new UnprocessableEntityHttpException('A create has no version before it.');
        }
        $resource = $this->resource((string) $entry['resource']);
        if (null === $resource) {
            return self::conflict(self::REASON_GONE, self::GONE, null);
        }
        $resourceId = $this->snapshots->id($resource);
        if (\is_string($entry['resourceId'] ?? null) && strtolower($entry['resourceId']) !== $resourceId) {
            return self::conflict(self::REASON_ADDRESS_REUSED, self::OTHER_ITEM, null);
        }
        if ($resource instanceof ComponentPosition && $resource->isBinned()) {
            return self::conflict(self::REASON_BINNED, self::IN_BIN, null);
        }
        $class = $this->className($resource);
        $target = $this->draftOf($resource) ?? $resource;
        $values = (array) ($entry[$before ? self::BEFORE : self::AFTER] ?? []);
        $dateField = $this->dateField($resource);
        $isOrder = $resource instanceof ComponentGroup && \array_key_exists(ChangeHistoryRecorder::POSITIONS, $values);
        $isDate = !$isOrder && ChangeHistoryRecorder::SCHEDULE === $entry['kind'] && null !== $dateField;
        $restored = match (true) {
            $isOrder => [ChangeHistoryRecorder::POSITIONS => $values[ChangeHistoryRecorder::POSITIONS]],
            $isDate => [$dateField => $values[$dateField] ?? null] + ($resource instanceof Route ? array_intersect_key($values, ['liveUntil' => true]) : []),
            default => $this->restoredState((string) $entry['resource'], $resourceId, (int) $entry['sequence'], (string) $entry['id'], $class, [ChangeHistoryRecorder::POSITIONS, $resource instanceof Route ? null : $dateField], $before ? $values : null),
        };
        $denied = $isOrder ? [] : $this->fieldAccess->denied($class, array_keys($restored));
        $restored = array_diff_key($restored, array_flip($denied));
        $recorded = $isOrder || $isDate ? array_keys($restored) : $this->snapshots->properties($class);
        $current = $this->current($resource, $isOrder, $isDate, array_values(array_intersect(array_keys($restored), $recorded)));

        ksort($restored);
        $files = $isOrder || $isDate ? [] : $this->snapshots->files($class);
        $changes = [];
        $write = [];
        foreach ($restored as $field => $value) {
            $now = $current[$field] ?? null;
            if (isset($files[$field])) {
                if (!Snapshots::same($now, $value)) {
                    $changes[$field] = ['now' => $now, 'restored' => null, 'restorable' => false, 'reason' => self::FILES_NOT_KEPT];
                }
                continue;
            }
            if (!\in_array($field, $recorded, true)) {
                $changes[$field] = ['now' => $now, 'restored' => null, 'restorable' => false, 'reason' => 'removed'];
                continue;
            }
            if (Snapshots::isOmitted($value)) {
                if (!Snapshots::same($now, $value)) {
                    $changes[$field] = ['now' => $now, 'restored' => null, 'restorable' => false, 'reason' => 'omitted'];
                }
                continue;
            }
            if (!Snapshots::same($now, $value)) {
                $changes[$field] = ['now' => $now, 'restored' => $value];
                $write[$field] = $value;
            }
        }
        if ($resource instanceof ComponentPosition && \is_string($write['componentGroup'] ?? null) && !$this->resource($write['componentGroup']) instanceof ComponentGroup) {
            return self::conflict(self::REASON_GROUP_GONE, self::PLACE_GONE, $current);
        }

        return [
            'entry' => $entry,
            'resource' => $resource,
            'target' => $target,
            'class' => $class,
            'changes' => $changes,
            'write' => $write,
            'isOrder' => $isOrder,
            'isDate' => $isDate,
            'result' => $this->publishableAttributeReader->isConfigured($resource) ? self::DRAFT : self::LIVE,
            'files' => $this->files($class),
        ];
    }

    /**
     * @param class-string $class
     *
     * @return array{restorable: false, reason: string, fields: list<string>}|null
     */
    private function files(string $class): ?array
    {
        if (!$this->uploadableAttributeReader->isConfigured($class)) {
            return null;
        }

        return ['restorable' => false, 'reason' => self::FILES_NOT_KEPT, 'fields' => array_keys(iterator_to_array($this->uploadableAttributeReader->getConfiguredProperties($class)))];
    }

    /**
     * @param Plan $plan
     *
     * @return array{files?: array{restorable: false, reason: string, fields: list<string>}}
     */
    private static function filesNotice(array $plan): array
    {
        return null === $plan['files'] ? [] : ['files' => $plan['files']];
    }

    /**
     * @param class-string              $class
     * @param list<string|null>         $excluded
     * @param array<string, mixed>|null $before
     *
     * @return array<string, mixed>
     */
    private function restoredState(string $iri, ?string $resourceId, int $sequence, string $id, string $class, array $excluded, ?array $before): array
    {
        $excluded = array_filter($excluded, \is_string(...));
        $state = ($before ?? []) + $this->reader->versionAt($iri, $resourceId, $sequence, $id, array_values(array_diff($this->snapshots->properties($class), $excluded)), null === $before);

        return array_diff_key($state, array_flip($excluded));
    }

    /**
     * @param list<string> $fields
     *
     * @return array<string, mixed>
     */
    private function current(object $resource, bool $isOrder, bool $isDate, array $fields): array
    {
        if ($isOrder && $resource instanceof ComponentGroup) {
            return [ChangeHistoryRecorder::POSITIONS => $this->order($resource)];
        }
        $target = $this->draftOf($resource) ?? $resource;
        if ($isDate) {
            $accessor = PropertyAccess::createPropertyAccessor();

            return array_combine($fields, array_map(static fn (string $field): mixed => Snapshots::value($accessor->getValue($target, $field)), $fields));
        }

        return $this->snapshots->of($target, null, $fields);
    }

    private function dateField(object $resource): ?string
    {
        if ($resource instanceof Route) {
            return 'liveAt';
        }

        return $this->publishableAttributeReader->isConfigured($resource) ? $this->publishableAttributeReader->getConfiguration($resource)->fieldName : null;
    }

    /**
     * @return class-string
     */
    private function className(object $resource): string
    {
        $entityManager = $this->registry->getManagerForClass($resource::class);

        return $entityManager instanceof EntityManagerInterface ? $entityManager->getClassMetadata($resource::class)->getName() : $resource::class;
    }

    private function rowVersion(object $resource): ?int
    {
        $entityManager = $this->registry->getManagerForClass($resource::class);
        if (!$entityManager instanceof EntityManagerInterface) {
            return null;
        }
        $metadata = $entityManager->getClassMetadata($resource::class);
        $version = $metadata->isVersioned && null !== $metadata->versionField ? $metadata->getFieldValue($resource, $metadata->versionField) : null;

        return \is_int($version) ? $version : null;
    }

    private function resource(string $iri): ?object
    {
        try {
            $reference = $this->iriConverter->getResourceFromIri($iri, ['fetch_data' => false]);
        } catch (ExceptionInterface) {
            return null;
        }
        $entityManager = $this->registry->getManagerForClass($reference::class);
        if (!$entityManager instanceof EntityManagerInterface) {
            return null;
        }
        $metadata = $entityManager->getClassMetadata($reference::class);

        try {
            $entity = $entityManager->find($metadata->getName(), $metadata->getIdentifierValues($reference));
            if (null !== $entity) {
                $entityManager->initializeObject($entity);
            }
        } catch (EntityNotFoundException) {
            return null;
        }

        return $entity;
    }

    private function draftOf(object $resource): ?object
    {
        if (!$this->publishableAttributeReader->isConfigured($resource)) {
            return null;
        }
        $draft = PropertyAccess::createPropertyAccessor()->getValue($resource, $this->publishableAttributeReader->getConfiguration($resource)->reverseAssociationName);

        return \is_object($draft) ? $draft : null;
    }

    /**
     * @return list<string|null>
     */
    private function order(ComponentGroup $group): array
    {
        $positions = $group->componentPositions->toArray();
        usort($positions, static fn (ComponentPosition $a, ComponentPosition $b): int => [$a->sortValue, (string) $a->getId()] <=> [$b->sortValue, (string) $b->getId()]);

        return array_map($this->snapshots->iri(...), $positions);
    }

    /**
     * @param array<string, mixed> $body
     */
    private function send(string $uri, array $body, ?int $version): Response
    {
        $server = [];
        $clientId = $this->requestStack->getMainRequest()?->headers->get(LastWriteResolver::HEADER);
        if (null !== $clientId) {
            $server['HTTP_X_CWA_CLIENT_ID'] = $clientId;
        }
        if (null !== $version) {
            $server['HTTP_IF_MATCH'] = '"' . $version . '"';
        }

        return $this->subRequestKernel->handle(SubRequests::json($this->requestStack->getMainRequest(), Request::METHOD_PATCH, $uri, 'application/merge-patch+json', $body, $server));
    }

    /**
     * @param array<string, mixed>|null $current
     */
    private static function conflict(string $reason, string $detail, ?array $current): JsonResponse
    {
        return self::private(new JsonResponse(['title' => 'An error occurred', 'status' => 409, 'reason' => $reason, 'detail' => $detail, 'current' => $current], 409, ['Content-Type' => 'application/problem+json']));
    }

    /**
     * @template T of Response
     *
     * @param T $response
     *
     * @return T
     */
    private static function private(Response $response): Response
    {
        $response->headers->set('Cache-Control', 'private, no-store');

        return $response;
    }
}
