<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Mcp;

use Ramsey\Uuid\Uuid;
use Silverback\ApiComponentsBundle\Entity\Component\Collection;
use Silverback\ApiComponentsBundle\Entity\Core\AbstractComponent;
use Silverback\ApiComponentsBundle\Entity\Core\AbstractPageData;
use Silverback\ApiComponentsBundle\Entity\Core\ComponentGroup;
use Silverback\ApiComponentsBundle\Entity\Core\Layout;
use Silverback\ApiComponentsBundle\Entity\Core\Page;
use Silverback\ApiComponentsBundle\Entity\Core\Route;
use Silverback\ApiComponentsBundle\Mcp\ApiResource\AddComponent;
use Silverback\ApiComponentsBundle\Mcp\ApiResource\CreateComponentGroup;
use Silverback\ApiComponentsBundle\Mcp\ApiResource\CreatePage;
use Silverback\ApiComponentsBundle\Mcp\ApiResource\GetResource;
use Silverback\ApiComponentsBundle\Mcp\ApiResource\ListChanges;
use Silverback\ApiComponentsBundle\Mcp\ApiResource\ListPages;
use Silverback\ApiComponentsBundle\Mcp\ApiResource\ListRoutes;
use Silverback\ApiComponentsBundle\Mcp\ApiResource\MoveComponent;
use Silverback\ApiComponentsBundle\Mcp\ApiResource\PublishComponent;
use Silverback\ApiComponentsBundle\Mcp\ApiResource\ReorderComponentGroup;
use Silverback\ApiComponentsBundle\Mcp\ApiResource\RestoreVersion;
use Silverback\ApiComponentsBundle\Mcp\ApiResource\SetRouteLiveAt;
use Silverback\ApiComponentsBundle\Mcp\ApiResource\SetRouteLiveUntil;
use Silverback\ApiComponentsBundle\Mcp\ApiResource\UpdateComponent;
use Silverback\ApiComponentsBundle\Serializer\Normalizer\PublishableNormalizer;
use Symfony\Component\HttpFoundation\Response;

final readonly class ContentTools
{
    public const array NAMES = [
        ListRoutes::TOOL,
        ListPages::TOOL,
        GetResource::TOOL,
        CreatePage::TOOL,
        CreateComponentGroup::TOOL,
        AddComponent::TOOL,
        UpdateComponent::TOOL,
        PublishComponent::TOOL,
        SetRouteLiveAt::TOOL,
        SetRouteLiveUntil::TOOL,
        MoveComponent::TOOL,
        ReorderComponentGroup::TOOL,
        ListChanges::TOOL,
        RestoreVersion::TOOL,
    ];

    private const string NOW = 'now';
    private const string CHANGES = '/_/change_history_entries';
    private const string PUBLIC_GROUP = 'Visitors can see this place, now or on a scheduled date, and a new component group has no draft. An admin has to add it in the CMS.';
    private const string PUBLIC_PLACE = 'Visitors can see this place, now or on a scheduled date, and a component added to it takes a place visitors see even while it is a draft. An admin has to add it in the CMS.';
    private const string PUBLIC_COMPONENT = 'Visitors can see this place, now or on a scheduled date, and this type of component has no draft. An admin has to make the change in the CMS.';

    public function __construct(
        private InputCleaner $inputCleaner,
        private ContentApi $contentApi,
        private ContentIriResolver $iriResolver,
        private ComponentFields $componentFields,
        private PublishableComponents $publishableComponents,
        private HiddenContentChecker $hiddenContentChecker,
        private LiveChanges $liveChanges,
        private bool $changeHistoryEnabled = false,
    ) {
    }

    public function call(object $tool): ToolResponse
    {
        if (!$tool instanceof CreatePage && !$tool instanceof CreateComponentGroup && !$tool instanceof AddComponent && !$tool instanceof UpdateComponent) {
            return $this->send($tool);
        }

        $input = $this->inputCleaner->clean(get_object_vars($tool));
        $tool = clone $tool;
        foreach ($input->values as $argument => $value) {
            $tool->{$argument} = $value;
        }
        $response = $this->write($tool);

        return [] === $input->changed ? $response : $response->withNote(\sprintf('Markup that is not allowed was removed or rewritten in: %s. Check the saved values.', implode(', ', $input->changed)));
    }

    private function write(object $tool): ToolResponse
    {
        try {
            return $this->send($tool);
        } catch (ToolRefusedException $exception) {
            $target = $tool->iri ?? $tool->group ?? $tool->owner ?? null;
            if (null === $target || null !== $exception->iri || Response::HTTP_NOT_FOUND === $exception->status) {
                throw $exception;
            }

            throw new ToolRefusedException($exception->getMessage(), $exception->status, $target);
        }
    }

    private function send(object $tool): ToolResponse
    {
        return match (true) {
            $tool instanceof ListRoutes => $this->list(Route::class, ['search' => $tool->search, 'page' => $tool->page]),
            $tool instanceof ListPages => $this->list(Page::class, ['search' => $tool->search, 'isTemplate' => null === $tool->isTemplate ? null : (int) $tool->isTemplate, 'page' => $tool->page]),
            $tool instanceof GetResource => $this->getResource($tool),
            $tool instanceof CreatePage => $this->createPage($tool),
            $tool instanceof CreateComponentGroup => $this->createComponentGroup($tool),
            $tool instanceof AddComponent => $this->addComponent($tool),
            $tool instanceof UpdateComponent => $this->updateComponent($tool),
            $tool instanceof PublishComponent => $this->publishComponent($tool),
            $tool instanceof SetRouteLiveAt => $this->setRouteDate($tool->iri, 'liveAt', $tool->liveAt),
            $tool instanceof SetRouteLiveUntil => $this->setRouteDate($tool->iri, 'liveUntil', $tool->liveUntil),
            $tool instanceof MoveComponent => $this->moveComponent($tool),
            $tool instanceof ReorderComponentGroup => $this->reorderComponentGroup($tool),
            $tool instanceof ListChanges => $this->listChanges($tool),
            $tool instanceof RestoreVersion => $this->restoreVersion($tool),
            default => throw new \LogicException(\sprintf('%s is not a content tool.', $tool::class)),
        };
    }

    /**
     * @param class-string                   $class
     * @param array<string, string|int|null> $query
     */
    private function list(string $class, array $query): ToolResponse
    {
        return $this->contentApi->get($this->iriResolver->collection($class), array_filter($query, static fn (string|int|null $value): bool => null !== $value));
    }

    private function getResource(GetResource $tool): ToolResponse
    {
        $this->iriResolver->assertItem($tool->iri);

        return $this->contentApi->get($tool->iri);
    }

    private function createPage(CreatePage $tool): ToolResponse
    {
        $this->iriResolver->assertItem($tool->layout, Layout::class);
        $parent = null === $tool->parent ? null : $this->iriResolver->resource($tool->parent, Page::class, AbstractPageData::class);

        return $this->contentApi->post($this->iriResolver->collection(Page::class), [
            'reference' => $tool->reference,
            'title' => $tool->title,
            'metaDescription' => $tool->metaDescription,
            'layout' => $tool->layout,
            'uiComponent' => $tool->uiComponent,
            'uiClassNames' => $tool->uiClassNames,
            'parentPage' => $parent instanceof Page ? $tool->parent : null,
            'parentPageData' => $parent instanceof AbstractPageData ? $tool->parent : null,
            'isTemplate' => false,
            'isReachableWithoutRoute' => false,
            'route' => ['path' => $tool->path, 'liveAt' => null],
        ]);
    }

    private function createComponentGroup(CreateComponentGroup $tool): ToolResponse
    {
        $owner = $this->iriResolver->resource($tool->owner, Page::class, AbstractComponent::class);
        if ($owner instanceof AbstractComponent) {
            $owner = $this->publishableComponents->publishedVersion($owner) ?? $owner;
        }
        $isHidden = $owner instanceof Page ? $this->hiddenContentChecker->isPageHidden($owner) : $this->hiddenContentChecker->isComponentHidden($owner);
        if (!$isHidden && !$this->liveChanges->isAllowed()) {
            throw new ToolRefusedException(self::PUBLIC_GROUP, 409);
        }
        $location = $this->iriResolver->iri($owner);

        return $this->contentApi->post($this->iriResolver->collection(ComponentGroup::class), [
            'reference' => $tool->name . '_' . $location,
            'location' => $location,
            $owner instanceof Page ? 'pages' : 'components' => [$location],
            'allowedComponents' => $tool->allowedComponents,
            'allowedComponentUi' => $tool->allowedComponentUi,
            'maxComponents' => $tool->maxComponents,
        ]);
    }

    private function addComponent(AddComponent $tool): ToolResponse
    {
        $group = $this->iriResolver->resource($tool->group, ComponentGroup::class);
        $class = $this->iriResolver->componentClass($tool->type);
        $this->assertWritable($class, $tool->fields);
        $body = [...$tool->fields, 'componentPositions' => [['componentGroup' => $this->iriResolver->iri($group)]]];

        $isPublishable = $this->publishableComponents->isPublishable($class);
        if ($isPublishable) {
            $this->publishableComponents->assertWritesDrafts($class);
            $body[$this->publishableComponents->publicationField($class)] = null;
        }
        if (!$this->liveChanges->isAllowed() && !$this->hiddenContentChecker->isGroupHidden($group)) {
            throw new ToolRefusedException($isPublishable ? self::PUBLIC_PLACE : self::PUBLIC_COMPONENT, 409);
        }

        return $this->contentApi->post($this->iriResolver->collection($class), $body);
    }

    private function updateComponent(UpdateComponent $tool): ToolResponse
    {
        $component = $this->iriResolver->resource($tool->iri, AbstractComponent::class);
        $this->assertWritable($component::class, $tool->fields);

        if ($this->publishableComponents->isPublishable($component)) {
            $this->publishableComponents->assertWritesDrafts($component);
            $this->publishableComponents->assertNotScheduled($component);
        } elseif (!$this->liveChanges->isAllowed() && !$this->hiddenContentChecker->isComponentHidden($component)) {
            throw new ToolRefusedException(self::PUBLIC_COMPONENT, 409);
        }

        return $this->contentApi->patch($tool->iri, $tool->fields);
    }

    private function publishComponent(PublishComponent $tool): ToolResponse
    {
        $this->liveChanges->assertAllowed();
        $component = $this->iriResolver->resource($tool->iri, AbstractComponent::class);
        $draft = $this->publishableComponents->draftToPublish($component) ?? throw new ToolRefusedException('This component has no draft to publish.', 409, $tool->iri);

        return $this->contentApi->patch($this->iriResolver->iri($draft), [$this->publishableComponents->publicationField($draft::class) => $tool->at ?? PublishableNormalizer::PUBLISH_NOW]);
    }

    private function setRouteDate(string $iri, string $field, ?string $date): ToolResponse
    {
        $this->liveChanges->assertAllowed();
        $this->iriResolver->assertItem($iri, Route::class);

        return $this->contentApi->patch($iri, [$field => self::NOW === $date ? new \DateTimeImmutable()->format(\DATE_ATOM) : $date]);
    }

    private function moveComponent(MoveComponent $tool): ToolResponse
    {
        $this->liveChanges->assertAllowed();
        $this->iriResolver->assertItem($tool->iri, AbstractComponent::class);

        return $this->contentApi->post($tool->iri . '/move', ['from' => $tool->from, 'to' => $tool->to]);
    }

    private function listChanges(ListChanges $tool): ToolResponse
    {
        $this->assertChangeHistoryEnabled();

        return $this->contentApi->get(self::CHANGES, array_filter(['resource' => $tool->resource, 'mine' => $tool->mine ? 'true' : null, 'kind' => $tool->kind, 'page' => $tool->page], static fn (string|int|null $value): bool => null !== $value));
    }

    private function restoreVersion(RestoreVersion $tool): ToolResponse
    {
        $this->assertChangeHistoryEnabled();
        if (!Uuid::isValid($tool->id)) {
            throw new ToolRefusedException('There is no such change.', Response::HTTP_NOT_FOUND);
        }

        return $this->contentApi->post(self::CHANGES . '/' . $tool->id . '/restore', []);
    }

    private function assertChangeHistoryEnabled(): void
    {
        if (!$this->changeHistoryEnabled) {
            throw new ToolRefusedException('The change history is not turned on for this site.', Response::HTTP_NOT_FOUND);
        }
    }

    private function reorderComponentGroup(ReorderComponentGroup $tool): ToolResponse
    {
        $this->liveChanges->assertAllowed();
        $this->iriResolver->assertItem($tool->group, ComponentGroup::class);

        return $this->contentApi->patch($tool->group . '/order', ['componentPositions' => $tool->componentPositions]);
    }

    /**
     * @param class-string<AbstractComponent> $class
     * @param array<string, mixed>            $fields
     */
    private function assertWritable(string $class, array $fields): void
    {
        $this->componentFields->assertWritable($class, $fields);
        if (is_a($class, Collection::class, true) && \is_string($fields['resourceIri'] ?? null)) {
            $this->iriResolver->assertListsContent($fields['resourceIri']);
        }
    }
}
