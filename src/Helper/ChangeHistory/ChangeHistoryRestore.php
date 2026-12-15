<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Helper\ChangeHistory;

use ApiPlatform\Metadata\Exception\ExceptionInterface;
use ApiPlatform\Metadata\IriConverterInterface;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityNotFoundException;
use Doctrine\Persistence\ManagerRegistry;
use Silverback\ApiComponentsBundle\AttributeReader\PublishableAttributeReader;
use Silverback\ApiComponentsBundle\AttributeReader\UploadableAttributeReader;
use Silverback\ApiComponentsBundle\Entity\Component\Collection;
use Silverback\ApiComponentsBundle\Entity\Core\AbstractComponent;
use Silverback\ApiComponentsBundle\Entity\Core\AbstractPage;
use Silverback\ApiComponentsBundle\Entity\Core\ComponentGroup;
use Silverback\ApiComponentsBundle\Entity\Core\ComponentPosition;
use Silverback\ApiComponentsBundle\Entity\Core\Layout;
use Silverback\ApiComponentsBundle\Entity\Core\Page;
use Silverback\ApiComponentsBundle\Entity\Core\Route;
use Silverback\ApiComponentsBundle\Exception\ResourceVersionConflictException;
use Silverback\ApiComponentsBundle\Helper\Realtime\LastWriteResolver;
use Silverback\ApiComponentsBundle\Helper\SubRequest\SubRequestKernel;
use Silverback\ApiComponentsBundle\Mcp\ComponentFields;
use Silverback\ApiComponentsBundle\Mcp\ContentIriResolver;
use Silverback\ApiComponentsBundle\Mcp\HiddenContentChecker;
use Silverback\ApiComponentsBundle\Mcp\LiveChanges;
use Silverback\ApiComponentsBundle\Mcp\PublishableComponents;
use Silverback\ApiComponentsBundle\Mcp\SignIn\Security\AssistantToken;
use Silverback\ApiComponentsBundle\Mcp\ToolGate;
use Silverback\ApiComponentsBundle\Mcp\ToolRefusedException;
use Silverback\ApiComponentsBundle\Mcp\ToolRequest;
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
 * @phpstan-type Plan array{entry: array<string, mixed>, resource: object, target: object, class: class-string, changes: array<string, array<string, mixed>>, write: array<string, mixed>, isOrder: bool, isDate: bool, result: string, files: array{restorable: false, reason: string, fields: list<string>}|null}
 */
final readonly class ChangeHistoryRestore
{
    public const string GONE = 'The resource of this version no longer exists.';
    public const string PLACE_GONE = 'The component group this version puts the component back in no longer exists.';
    public const string OTHER_ITEM = 'A different item now has this address, so this version is not one of its own.';
    public const string RACE = 'The content changed while this version was being restored. Compare it with the current state.';
    public const string REASON_GONE = 'gone';
    public const string REASON_GROUP_GONE = 'group_gone';
    public const string REASON_CHANGED = 'changed';
    public const string REASON_ADDRESS_REUSED = 'address_reused';
    public const string DRAFT = 'draft';
    public const string LIVE = 'live';
    public const string FILES_NOT_KEPT = 'not_kept';

    public function __construct(
        private ChangeHistoryReader $reader,
        private Snapshots $snapshots,
        private FieldAccess $fieldAccess,
        private ChangeHistoryRecorder $recorder,
        private ManagerRegistry $registry,
        private IriConverterInterface $iriConverter,
        private PublishableAttributeReader $publishableAttributeReader,
        private UploadableAttributeReader $uploadableAttributeReader,
        private SubRequestKernel $subRequestKernel,
        private RequestStack $requestStack,
        private TokenStorageInterface $tokenStorage,
        private ?LiveChanges $liveChanges = null,
        private ?HiddenContentChecker $hiddenContentChecker = null,
        private ?ComponentFields $componentFields = null,
        private ?PublishableComponents $publishableComponents = null,
        private ?ContentIriResolver $iriResolver = null,
    ) {
    }

    public function preview(string $id): Response
    {
        $plan = $this->plan($id);
        if ($plan instanceof Response) {
            return $plan;
        }

        return self::private(new JsonResponse(['changes' => (object) $plan['changes'], 'result' => $plan['result']] + self::filesNotice($plan)));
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
            $this->assertAssistantMayWrite($plan['resource'], $write, $plan['isDate']);
            $this->assertLiveChangesAllowed($plan['resource'], $plan['target'], $write, $plan['isDate']);
        }

        $response = null;
        try {
            $this->recorder->recordRestore($plan['resource'], (string) $entry['resource'], ['id' => (string) $entry['id'], 'createdAt' => (string) $entry['createdAt']], $this->snapshots->label($plan['target'], $write), function () use ($plan, $write, &$response): bool {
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

            return self::conflict(self::REASON_CHANGED, self::RACE, null === $resource ? null : $this->current($resource, $plan['isOrder'], $plan['isDate'], array_keys($write)));
        }
        if ($response instanceof Response && !$response->isSuccessful()) {
            return self::private($response);
        }

        return self::private(new JsonResponse([
            'result' => $plan['result'],
            'entry' => $this->reader->latest((string) $entry['resource'], ToolRequest::isReadByTool($this->requestStack->getCurrentRequest())),
            'resource' => null === $response ? null : json_decode((string) $response->getContent(), false),
        ] + self::filesNotice($plan)));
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
            return self::conflict(self::REASON_GONE, self::GONE, null);
        }
        $resourceId = $this->snapshots->id($resource);
        if (\is_string($entry['resourceId'] ?? null) && strtolower($entry['resourceId']) !== $resourceId) {
            return self::conflict(self::REASON_ADDRESS_REUSED, self::OTHER_ITEM, null);
        }
        $class = $this->className($resource);
        $target = $this->draftOf($resource) ?? $resource;
        $after = (array) ($entry['after'] ?? []);
        $dateField = $this->dateField($resource);
        $isOrder = $resource instanceof ComponentGroup && \array_key_exists(ChangeHistoryRecorder::POSITIONS, $after);
        $isDate = !$isOrder && ChangeHistoryRecorder::SCHEDULE === $entry['kind'] && null !== $dateField;
        $restored = match (true) {
            $isOrder => [ChangeHistoryRecorder::POSITIONS => $after[ChangeHistoryRecorder::POSITIONS]],
            $isDate => [$dateField => $after[$dateField] ?? null] + ($resource instanceof Route ? array_intersect_key($after, ['liveUntil' => true]) : []),
            default => $this->restoredState((string) $entry['resource'], $resourceId, (int) $entry['sequence'], (string) $entry['id'], $class, [ChangeHistoryRecorder::POSITIONS, $resource instanceof Route ? null : $dateField]),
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
     * @param class-string      $class
     * @param list<string|null> $excluded
     *
     * @return array<string, mixed>
     */
    private function restoredState(string $iri, ?string $resourceId, int $sequence, string $id, string $class, array $excluded): array
    {
        $excluded = array_filter($excluded, \is_string(...));
        $state = $this->reader->versionAt($iri, $resourceId, $sequence, $id, array_values(array_diff($this->snapshots->properties($class), $excluded)));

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

    private function isAssistant(): bool
    {
        return $this->tokenStorage->getToken() instanceof AssistantToken
            || ToolGate::ENDPOINT_ROUTE === $this->requestStack->getMainRequest()?->attributes->get('_route');
    }

    /**
     * @param array<string, mixed> $write
     */
    private function assertAssistantMayWrite(object $resource, array $write, bool $isDate): void
    {
        if (!$this->isAssistant()) {
            return;
        }
        if ($resource instanceof AbstractComponent) {
            $fields = $isDate ? [] : array_keys($write);
            $refused = null === $this->componentFields ? $fields : $this->componentFields->refused($resource::class, $fields);
            if ([] !== $refused) {
                throw new AccessDeniedHttpException(\sprintf('An assistant cannot write %s, so it cannot restore this version.', implode(', ', $refused)));
            }
            if ($resource instanceof Collection && \is_string($write['resourceIri'] ?? null) && null !== $this->iriResolver) {
                self::refuse(fn () => $this->iriResolver->assertListsContent($write['resourceIri']));
            }
        }
        $publishableComponents = $this->publishableComponents;
        if (null === $publishableComponents || !$publishableComponents->isPublishable($resource)) {
            return;
        }
        self::refuse(static fn () => $publishableComponents->assertWritesDrafts($resource));
        if (!$isDate) {
            self::refuse(static fn () => $publishableComponents->assertNotScheduled($resource));
        }
    }

    private static function refuse(\Closure $check): void
    {
        try {
            $check();
        } catch (ToolRefusedException $exception) {
            throw new AccessDeniedHttpException($exception->getMessage(), $exception);
        }
    }

    /**
     * @param array<string, mixed> $write
     */
    private function assertLiveChangesAllowed(object $resource, object $target, array $write, bool $isDate): void
    {
        if (!$this->isAssistant() || (null !== $this->liveChanges && $this->liveChanges->isAllowed())) {
            return;
        }
        if (!$isDate && !$this->isLive($resource) && !$this->restoresVisibleState($resource, $write) && !$this->takesComponentOutOfPlace($target, $write) && !$this->leavesLayoutOnNoPage($target, $write)) {
            return;
        }

        throw new AccessDeniedHttpException('Restoring this version would change what visitors see. This needs the permission to make live changes, which the admin turns on for this assistant in the CMS.');
    }

    /**
     * @param array<string, mixed> $write
     */
    private function leavesLayoutOnNoPage(object $target, array $write): bool
    {
        if (!$target instanceof Page || !\array_key_exists('layout', $write) || !$target->layout instanceof Layout || $write['layout'] === $this->iriConverter->getIriFromResource($target->layout)) {
            return false;
        }
        $entityManager = $this->registry->getManagerForClass(Page::class);
        \assert($entityManager instanceof EntityManagerInterface);

        return 0 === (int) $entityManager->createQueryBuilder()
            ->select('COUNT(page.id)')
            ->from(Page::class, 'page')
            ->where('page.layout = :layout')
            ->andWhere('page <> :page')
            ->setParameter('layout', $target->layout)
            ->setParameter('page', $target)
            ->getQuery()
            ->getSingleScalarResult();
    }

    /**
     * @param array<string, mixed> $write
     */
    private function takesComponentOutOfPlace(object $target, array $write): bool
    {
        $entityManager = $this->registry->getManagerForClass($target::class);
        if (!$entityManager instanceof EntityManagerInterface) {
            return false;
        }
        $metadata = $entityManager->getClassMetadata($target::class);
        foreach (array_keys($write) as $field) {
            if ($metadata->hasAssociation($field) && $metadata->isSingleValuedAssociation($field) && is_a($metadata->getAssociationTargetClass($field), AbstractComponent::class, true) && \is_object($metadata->getFieldValue($target, $field))) {
                return true;
            }
        }

        return false;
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
        $clientId = $this->requestStack->getMainRequest()?->headers->get(LastWriteResolver::HEADER);
        if (null !== $clientId) {
            $server['HTTP_X_CWA_CLIENT_ID'] = $clientId;
        }
        if (null !== $version) {
            $server['HTTP_IF_MATCH'] = '"' . $version . '"';
        }

        $request = Request::create($uri, Request::METHOD_PATCH, [], [], [], $server, json_encode((object) $body, \JSON_THROW_ON_ERROR | \JSON_PRESERVE_ZERO_FRACTION));
        $current = $this->requestStack->getCurrentRequest();
        if (!ToolRequest::isReadByTool($current)) {
            return $this->subRequestKernel->handle($request);
        }
        ToolRequest::mark($this->requestStack->getMainRequest(), $request);
        $response = $this->subRequestKernel->handle($request);
        $refusedListing = ToolRequest::getRefusedListing($request);
        if (null !== $current && null !== $refusedListing) {
            ToolRequest::refuseListing($current, $refusedListing);
        }

        return $response;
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
