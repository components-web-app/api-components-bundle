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

final readonly class ChangeHistoryUndo
{
    public const string CHANGED = 'The content has changed since this change, so it cannot be undone. Compare it with the current state.';

    public function __construct(
        private ChangeHistoryReader $reader,
        private Snapshots $snapshots,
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

    public function undo(string $id): Response
    {
        $entry = $this->reader->find($id, true) ?? throw new NotFoundHttpException('There is no such change.');
        if ([] !== $entry['withheld']) {
            throw new AccessDeniedHttpException('This change includes a field you cannot see or change, so you cannot undo it.');
        }
        if (!\in_array($entry['kind'], ChangeHistoryReader::UNDOABLE, true)) {
            throw new UnprocessableEntityHttpException(\sprintf('A %s cannot be undone.', $entry['kind']));
        }
        if (Snapshots::hasOmitted($entry['before'])) {
            throw new UnprocessableEntityHttpException('A field of this change was too large to keep, so it cannot be undone.');
        }
        $resource = $this->resource($entry['resource']);
        if (null === $resource) {
            return self::conflict(self::CHANGED, null);
        }
        $after = (array) ($entry['after'] ?? []);
        $before = (array) ($entry['before'] ?? []);
        $this->assertAssistantMayWrite($resource, [...array_keys($before), ...array_keys($after)]);
        $target = $this->draftOf($resource) ?? $resource;
        $current = ChangeHistoryRecorder::REORDER === $entry['kind'] && $resource instanceof ComponentGroup ? [ChangeHistoryRecorder::POSITIONS => $this->order($resource)] : $this->snapshots->of($target, null, array_keys($after));
        if ($this->publishableAttributeReader->isConfigured($resource)) {
            if (\in_array($entry['kind'], [ChangeHistoryRecorder::PUBLISH, ChangeHistoryRecorder::SCHEDULE], true) && $target !== $resource) {
                return self::conflict('This component already has a draft. Publish or discard it before undoing this change.', $current);
            }
            if ($this->isScheduled($target)) {
                return self::conflict('This component is scheduled to be published, so a change to it cannot be undone until it is published.', $current);
            }
        }
        if (!Snapshots::same($current, $after)) {
            return self::conflict(self::CHANGED, $current);
        }
        $this->assertLiveChangesAllowed($resource, $before);

        try {
            return $this->recorder->recordSeparately(fn (): Response => ChangeHistoryRecorder::REORDER === $entry['kind']
                ? $this->send($entry['resource'] . '/order', [ChangeHistoryRecorder::POSITIONS => $before[ChangeHistoryRecorder::POSITIONS] ?? []], null)
                : $this->send($this->iriConverter->getIriFromResource($target), array_filter($before, static fn (mixed $value, string $field): bool => !Snapshots::same($value, $after[$field] ?? null), \ARRAY_FILTER_USE_BOTH), $this->version($target)));
        } catch (ResourceVersionConflictException) {
            $this->resetManagers();
            $resource = $this->resource($entry['resource']);

            return self::conflict(self::CHANGED, null === $resource ? null : $this->snapshots->of($this->draftOf($resource) ?? $resource, null, array_keys($after)));
        }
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

    private function version(object $resource): ?int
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
        $refused = null === $this->componentFields ? $fields : $this->componentFields->refused($resource::class, array_values(array_unique($fields)));
        if ([] !== $refused) {
            throw new AccessDeniedHttpException(\sprintf('An assistant cannot write %s, so it cannot undo this change.', implode(', ', $refused)));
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
     * @param array<string, mixed>|null $current
     */
    private static function conflict(string $detail, ?array $current): JsonResponse
    {
        return new JsonResponse(['title' => 'An error occurred', 'status' => 409, 'detail' => $detail, 'current' => $current], 409, ['Content-Type' => 'application/problem+json']);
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

    private function isScheduled(object $resource): bool
    {
        $date = PropertyAccess::createPropertyAccessor()->getValue($resource, $this->publishableAttributeReader->getConfiguration($resource)->fieldName);

        return $date instanceof \DateTimeInterface && $date > new \DateTimeImmutable();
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
     * @param array<string, mixed> $before
     */
    private function assertLiveChangesAllowed(object $resource, array $before): void
    {
        if (!$this->tokenStorage->getToken() instanceof AssistantToken || null === $this->liveChanges || $this->liveChanges->isAllowed()) {
            return;
        }
        if (!$this->isLive($resource) && !$this->restoresVisibleState($resource, $before)) {
            return;
        }

        throw new AccessDeniedHttpException('Undoing this change would change what visitors see. This needs the permission to make live changes, which the admin turns on for this assistant in the CMS.');
    }

    /**
     * @param array<string, mixed> $before
     */
    private function restoresVisibleState(object $resource, array $before): bool
    {
        if ($resource instanceof AbstractPage) {
            return $this->restoresVisiblePage($before);
        }
        if (!$resource instanceof ComponentPosition || !\is_string($before['componentGroup'] ?? null)) {
            return false;
        }
        $group = $this->resource($before['componentGroup']);

        return !$group instanceof ComponentGroup || null === $this->hiddenContentChecker || !$this->hiddenContentChecker->isGroupHidden($group);
    }

    /**
     * @param array<string, mixed> $before
     */
    private function restoresVisiblePage(array $before): bool
    {
        if (\array_key_exists('parentPage', $before) || \array_key_exists('parentPageData', $before) || true === ($before['isReachableWithoutRoute'] ?? null)) {
            return true;
        }
        if (!\is_string($before['route'] ?? null)) {
            return false;
        }
        $route = $this->resource($before['route']);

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
        $response = $this->subRequestKernel->handle(Request::create($uri, Request::METHOD_PATCH, [], [], [], $server, json_encode((object) $body, \JSON_THROW_ON_ERROR | \JSON_PRESERVE_ZERO_FRACTION)));
        $response->headers->set('Cache-Control', 'private, no-store');

        return $response;
    }
}
