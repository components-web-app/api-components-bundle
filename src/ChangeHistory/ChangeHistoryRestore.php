<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\ChangeHistory;

use ApiPlatform\Metadata\Exception\ExceptionInterface;
use ApiPlatform\Metadata\IriConverterInterface;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityNotFoundException;
use Doctrine\Persistence\ManagerRegistry;
use Silverback\ApiComponentsBundle\AttributeReader\PublishableAttributeReader;
use Silverback\ApiComponentsBundle\Entity\Core\AbstractComponent;
use Silverback\ApiComponentsBundle\Entity\Core\AbstractPage;
use Silverback\ApiComponentsBundle\Entity\Core\ComponentGroup;
use Silverback\ApiComponentsBundle\Entity\Core\ComponentPosition;
use Silverback\ApiComponentsBundle\Entity\Core\Route;
use Silverback\ApiComponentsBundle\Exception\ResourceVersionConflictException;
use Silverback\ApiComponentsBundle\Helper\SubRequest\SubRequestKernel;
use Silverback\ApiComponentsBundle\Mcp\ComponentFields;
use Silverback\ApiComponentsBundle\Mcp\HiddenContentChecker;
use Silverback\ApiComponentsBundle\Mcp\LiveChanges;
use Silverback\ApiComponentsBundle\Mcp\PublishableComponents;
use Silverback\ApiComponentsBundle\Mcp\SignIn\Security\AssistantToken;
use Silverback\ApiComponentsBundle\Mcp\ToolRefusedException;
use Silverback\ApiComponentsBundle\Mercure\AnonymousResourceReader;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;
use Symfony\Component\PropertyAccess\PropertyAccess;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;

/**
 * @phpstan-type Plan array{entry: array<string, mixed>, resource: object, target: object, class: class-string, changes: array<string, array<string, mixed>>, write: array<string, mixed>, isOrder: bool, isDate: bool, result: string}
 */
final readonly class ChangeHistoryRestore
{
    public const string GONE = 'The resource of this version no longer exists.';
    public const string PLACE_GONE = 'The component group this version puts the component back in no longer exists.';
    public const string RACE = 'The content changed while this version was being restored. Compare it with the current state.';
    public const string DRAFT = 'draft';
    public const string LIVE = 'live';

    public function __construct(
        private ChangeHistoryReader $reader,
        private Snapshots $snapshots,
        private FieldAccess $fieldAccess,
        private ChangeHistoryRecorder $recorder,
        private ManagerRegistry $registry,
        private IriConverterInterface $iriConverter,
        private PublishableAttributeReader $publishableAttributeReader,
        private SubRequestKernel $subRequestKernel,
        private RequestStack $requestStack,
        private TokenStorageInterface $tokenStorage,
        private ?LiveChanges $liveChanges = null,
        private ?HiddenContentChecker $hiddenContentChecker = null,
        private ?ComponentFields $componentFields = null,
        private ?PublishableComponents $publishableComponents = null,
    ) {
    }

    public function preview(string $id): Response
    {
        $plan = $this->plan($id);
        if ($plan instanceof Response) {
            return $plan;
        }

        return self::private(new JsonResponse(['changes' => (object) $plan['changes'], 'result' => $plan['result']]));
    }

    public function restore(string $id): Response
    {
        $plan = $this->plan($id);
        if ($plan instanceof Response) {
            return $plan;
        }
        $entry = $plan['entry'];
        $write = $plan['write'];
        if ([] !== $write) {
            $this->assertAssistantMayWrite($plan['resource'], array_keys($plan['isDate'] ? [] : $write));
            $this->assertLiveChangesAllowed($plan['resource'], $write, $plan['isDate']);
        }

        $response = null;
        try {
            $this->recorder->recordRestore((string) $entry['resource'], $plan['class'], \is_string($entry['label']) ? $entry['label'] : null, ['id' => (string) $entry['id'], 'createdAt' => (string) $entry['createdAt']], function () use ($plan, $write, &$response): bool {
                if ([] === $write) {
                    return true;
                }
                $response = $plan['isOrder']
                    ? $this->send($plan['entry']['resource'] . '/order', $write, null)
                    : $this->send((string) $this->iriConverter->getIriFromResource($plan['target']), $write, $this->rowVersion($plan['target']));

                return $response->isSuccessful();
            });
        } catch (ResourceVersionConflictException) {
            $this->resetManagers();
            $resource = $this->resource((string) $entry['resource']);

            return self::conflict(self::RACE, null === $resource ? null : $this->current($resource, $plan['isOrder'], $plan['isDate'], array_keys($write)));
        }
        if ($response instanceof Response && !$response->isSuccessful()) {
            return self::private($response);
        }

        return self::private(new JsonResponse([
            'result' => $plan['result'],
            'entry' => $this->reader->latest((string) $entry['resource']),
            'resource' => null === $response ? null : json_decode((string) $response->getContent(), false),
        ]));
    }

    /**
     * @return Plan|Response
     */
    private function plan(string $id): array|Response
    {
        $entry = $this->reader->find($id, true) ?? throw new NotFoundHttpException('There is no such change.');
        if (!\in_array($entry['kind'], ChangeHistoryReader::RESTORABLE, true)) {
            throw new UnprocessableEntityHttpException(\sprintf('A %s has no version to restore.', $entry['kind']));
        }
        $resource = $this->resource((string) $entry['resource']);
        if (null === $resource) {
            return self::conflict(self::GONE, null);
        }
        $class = $this->className($resource);
        $target = $this->draftOf($resource) ?? $resource;
        $after = (array) ($entry['after'] ?? []);
        $dateField = $this->dateField($resource);
        $isOrder = $resource instanceof ComponentGroup && \array_key_exists(ChangeHistoryRecorder::POSITIONS, $after);
        $isDate = !$isOrder && ChangeHistoryRecorder::SCHEDULE === $entry['kind'] && null !== $dateField;
        $restored = match (true) {
            $isOrder => [ChangeHistoryRecorder::POSITIONS => $after[ChangeHistoryRecorder::POSITIONS]],
            $isDate => [$dateField => $after[$dateField] ?? null],
            default => $this->restoredState((string) $entry['resource'], (int) $entry['sequence'], [ChangeHistoryRecorder::POSITIONS, $resource instanceof Route ? null : $dateField]),
        };
        $denied = $isOrder ? [] : $this->fieldAccess->denied($class, array_keys($restored));
        $restored = array_diff_key($restored, array_flip($denied));
        $recorded = $isOrder || $isDate ? array_keys($restored) : $this->snapshots->properties($class);
        $current = $this->current($resource, $isOrder, $isDate, array_values(array_intersect(array_keys($restored), $recorded)));

        ksort($restored);
        $changes = [];
        $write = [];
        foreach ($restored as $field => $value) {
            $now = $current[$field] ?? null;
            if (!\in_array($field, $recorded, true) || Snapshots::isOmitted($value)) {
                $changes[$field] = ['now' => $now, 'restored' => null, 'restorable' => false, 'reason' => \in_array($field, $recorded, true) ? 'omitted' : 'removed'];
                continue;
            }
            if (!Snapshots::same($now, $value)) {
                $changes[$field] = ['now' => $now, 'restored' => $value];
                $write[$field] = $value;
            }
        }
        if ($resource instanceof ComponentPosition && \is_string($write['componentGroup'] ?? null) && !$this->resource($write['componentGroup']) instanceof ComponentGroup) {
            return self::conflict(self::PLACE_GONE, $current);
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
        ];
    }

    /**
     * @param list<string|null> $excluded
     *
     * @return array<string, mixed>
     */
    private function restoredState(string $iri, int $sequence, array $excluded): array
    {
        $state = [];
        $later = [];
        foreach ($this->reader->versions($iri) as $version) {
            if ($version['sequence'] <= $sequence) {
                $state = array_replace($state, $version['after']);
                continue;
            }
            $later += $version['before'];
        }
        $state += $later;

        return array_diff_key($state, array_flip(array_filter($excluded, \is_string(...))));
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
            $field = (string) $this->dateField($resource);

            return [$field => Snapshots::value(PropertyAccess::createPropertyAccessor()->getValue($target, $field))];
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

    private function resetManagers(): void
    {
        foreach ($this->registry->getManagers() as $name => $manager) {
            if (!$manager instanceof EntityManagerInterface || $manager->isOpen()) {
                $manager->clear();
                continue;
            }
            $this->registry->resetManager($name);
        }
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

    /**
     * @param list<string> $fields
     */
    private function assertAssistantMayWrite(object $resource, array $fields): void
    {
        if (!$this->tokenStorage->getToken() instanceof AssistantToken || !$resource instanceof AbstractComponent) {
            return;
        }
        $refused = null === $this->componentFields ? $fields : $this->componentFields->refused($resource::class, $fields);
        if ([] !== $refused) {
            throw new AccessDeniedHttpException(\sprintf('An assistant cannot write %s, so it cannot restore this version.', implode(', ', $refused)));
        }
        if (null === $this->publishableComponents || !$this->publishableComponents->isPublishable($resource)) {
            return;
        }

        try {
            $this->publishableComponents->assertWritesDrafts($resource);
        } catch (ToolRefusedException $exception) {
            throw new AccessDeniedHttpException($exception->getMessage(), $exception);
        }
    }

    /**
     * @param array<string, mixed> $write
     */
    private function assertLiveChangesAllowed(object $resource, array $write, bool $isDate): void
    {
        if (!$this->tokenStorage->getToken() instanceof AssistantToken || null === $this->liveChanges || $this->liveChanges->isAllowed()) {
            return;
        }
        if (!$isDate && !$this->isLive($resource) && !$this->restoresVisibleState($resource, $write)) {
            return;
        }

        throw new AccessDeniedHttpException('Restoring this version would change what visitors see. This needs the permission to make live changes, which the admin turns on for this assistant in the CMS.');
    }

    /**
     * @param array<string, mixed> $write
     */
    private function restoresVisibleState(object $resource, array $write): bool
    {
        if ($resource instanceof AbstractPage) {
            return $this->restoresVisiblePage($write);
        }
        if (!$resource instanceof ComponentPosition || !\is_string($write['componentGroup'] ?? null)) {
            return false;
        }
        $group = $this->resource($write['componentGroup']);

        return !$group instanceof ComponentGroup || null === $this->hiddenContentChecker || !$this->hiddenContentChecker->isGroupHidden($group);
    }

    /**
     * @param array<string, mixed> $write
     */
    private function restoresVisiblePage(array $write): bool
    {
        if (\array_key_exists('parentPage', $write) || \array_key_exists('parentPageData', $write) || true === ($write['isReachableWithoutRoute'] ?? null)) {
            return true;
        }
        if (!\is_string($write['route'] ?? null)) {
            return false;
        }
        $route = $this->resource($write['route']);

        return !$route instanceof Route || null !== $route->getLiveAt();
    }

    private function isLive(object $resource): bool
    {
        if ($this->publishableAttributeReader->isConfigured($resource)) {
            return false;
        }
        $checker = $this->hiddenContentChecker;

        return match (true) {
            null === $checker => true,
            $resource instanceof AbstractComponent => !$checker->isComponentHidden($resource),
            $resource instanceof ComponentGroup => !$checker->isGroupHidden($resource),
            $resource instanceof ComponentPosition => null !== $resource->componentGroup && !$checker->isGroupHidden($resource->componentGroup),
            $resource instanceof AbstractPage => !$checker->isPageHidden($resource),
            default => true,
        };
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
        $server = array_intersect_key($this->requestStack->getMainRequest()?->server->all() ?? [], array_flip(AnonymousResourceReader::DEPLOYMENT_SERVER_KEYS));
        $server['HTTP_ACCEPT'] = 'application/ld+json';
        $server['CONTENT_TYPE'] = 'application/merge-patch+json';
        if (null !== $version) {
            $server['HTTP_IF_MATCH'] = '"' . $version . '"';
        }

        return $this->subRequestKernel->handle(Request::create($uri, Request::METHOD_PATCH, [], [], [], $server, json_encode((object) $body, \JSON_THROW_ON_ERROR | \JSON_PRESERVE_ZERO_FRACTION)));
    }

    /**
     * @param array<string, mixed>|null $current
     */
    private static function conflict(string $detail, ?array $current): JsonResponse
    {
        return self::private(new JsonResponse(['title' => 'An error occurred', 'status' => 409, 'detail' => $detail, 'current' => $current], 409, ['Content-Type' => 'application/problem+json']));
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
