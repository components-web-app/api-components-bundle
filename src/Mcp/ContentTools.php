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
use Silverback\ApiComponentsBundle\Mcp\ApiResource\ListPages;
use Silverback\ApiComponentsBundle\Mcp\ApiResource\ListRoutes;
use Silverback\ApiComponentsBundle\Mcp\ApiResource\UpdateComponent;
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
    ];

    private const string PUBLIC_GROUP = 'Visitors can see this place, now or on a scheduled date, and a new component group has no draft. An admin has to add it in the CMS.';
    private const string PUBLIC_COMPONENT = 'Visitors can see this place, now or on a scheduled date, and this type of component has no draft. An admin has to make the change in the CMS.';

    public function __construct(
        private InputCleaner $inputCleaner,
        private ContentApi $contentApi,
        private ContentIriResolver $iriResolver,
        private ComponentFields $componentFields,
        private PublishableComponents $publishableComponents,
        private HiddenContentChecker $hiddenContentChecker,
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
        if (!$isHidden) {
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

        if ($this->publishableComponents->isPublishable($class)) {
            $this->publishableComponents->assertWritesDrafts($class);
            $body[$this->publishableComponents->publicationField($class)] = null;
        } elseif (!$this->hiddenContentChecker->isGroupHidden($group)) {
            throw new ToolRefusedException(self::PUBLIC_COMPONENT, 409);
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
        } elseif (!$this->hiddenContentChecker->isComponentHidden($component)) {
            throw new ToolRefusedException(self::PUBLIC_COMPONENT, 409);
        }

        return $this->contentApi->patch($tool->iri, $tool->fields);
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
