<?php

/*
 * This file is part of the CWA API Bundle
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Cwa\ApiBundle\Mcp\State;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use Cwa\ApiBundle\Entity\Component\Collection;
use Cwa\ApiBundle\Entity\Core\AbstractComponent;
use Cwa\ApiBundle\Entity\Core\AbstractPageData;
use Cwa\ApiBundle\Entity\Core\ComponentGroup;
use Cwa\ApiBundle\Entity\Core\Layout;
use Cwa\ApiBundle\Entity\Core\Page;
use Cwa\ApiBundle\Mcp\ApiResource\AddComponent;
use Cwa\ApiBundle\Mcp\ApiResource\CreateComponentGroup;
use Cwa\ApiBundle\Mcp\ApiResource\CreatePage;
use Cwa\ApiBundle\Mcp\ApiResource\CreatePageData;
use Cwa\ApiBundle\Mcp\ApiResource\UpdateComponent;
use Cwa\ApiBundle\Mcp\ApiResource\UpdatePage;
use Cwa\ApiBundle\Mcp\ComponentFields;
use Cwa\ApiBundle\Mcp\ContentApi;
use Cwa\ApiBundle\Mcp\ContentIriResolver;
use Cwa\ApiBundle\Mcp\FileCopies;
use Cwa\ApiBundle\Mcp\HiddenContentChecker;
use Cwa\ApiBundle\Mcp\InputCleaner;
use Cwa\ApiBundle\Mcp\LiveChanges;
use Cwa\ApiBundle\Mcp\PageDataComponents;
use Cwa\ApiBundle\Mcp\PageDataTypes;
use Cwa\ApiBundle\Mcp\PublishableComponents;
use Cwa\ApiBundle\Mcp\SiteLinks;
use Cwa\ApiBundle\Mcp\ToolRefusedException;
use Cwa\ApiBundle\Mcp\ToolResponse;
use Cwa\ApiBundle\Mcp\ToolRunner;
use Mcp\Schema\Result\CallToolResult;
use Symfony\Component\HttpFoundation\Response;

/**
 * @implements ProcessorInterface<object, CallToolResult>
 */
final readonly class ContentToolsProcessor implements ProcessorInterface
{
    private const string PUBLIC_PAGE = 'Visitors can see this page, now or on a scheduled date. An admin has to change it in the CMS.';
    private const string PUBLIC_GROUP = 'Visitors can see this place, now or on a scheduled date, and a new component group has no draft. An admin has to add it in the CMS.';
    private const string PUBLIC_PLACE = 'Visitors can see this place, now or on a scheduled date, and a component added to it takes a place visitors see even while it is a draft. An admin has to add it in the CMS.';
    private const string PUBLIC_COMPONENT = 'Visitors can see this place, now or on a scheduled date, and this type of component has no draft. An admin has to make the change in the CMS.';

    public function __construct(
        private ToolRunner $runner,
        private InputCleaner $inputCleaner,
        private ContentApi $contentApi,
        private ContentIriResolver $iriResolver,
        private ComponentFields $componentFields,
        private PublishableComponents $publishableComponents,
        private HiddenContentChecker $hiddenContentChecker,
        private LiveChanges $liveChanges,
        private FileCopies $fileCopies,
        private PageDataTypes $pageDataTypes,
        private PageDataComponents $pageDataComponents,
        private SiteLinks $siteLinks,
    ) {
    }

    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): CallToolResult
    {
        return $this->runner->run($data, $context, $this->call(...));
    }

    public function call(object $tool): ToolResponse
    {
        if (!$tool instanceof CreatePage && !$tool instanceof CreatePageData && !$tool instanceof CreateComponentGroup && !$tool instanceof AddComponent && !$tool instanceof UpdateComponent && !$tool instanceof UpdatePage) {
            throw new \LogicException(\sprintf('%s is not a content tool.', $tool::class));
        }
        $input = $this->inputCleaner->clean(get_object_vars($tool));
        $tool = clone $tool;
        foreach ($input->values as $argument => $value) {
            $tool->{$argument} = $value;
        }
        $response = $this->write($tool);

        return [] === $input->changed ? $response : $response->withNote(\sprintf('Markup that is not allowed was removed or rewritten in: %s. Check the saved values.', implode(', ', $input->changed)));
    }

    private function write(CreatePage|CreatePageData|CreateComponentGroup|AddComponent|UpdateComponent|UpdatePage $tool): ToolResponse
    {
        try {
            return match (true) {
                $tool instanceof CreatePage => $this->createPage($tool),
                $tool instanceof CreatePageData => $this->createPageData($tool),
                $tool instanceof CreateComponentGroup => $this->createComponentGroup($tool),
                $tool instanceof AddComponent => $this->addComponent($tool),
                $tool instanceof UpdateComponent => $this->updateComponent($tool),
                $tool instanceof UpdatePage => $this->updatePage($tool),
            };
        } catch (ToolRefusedException $exception) {
            $target = match (true) {
                $tool instanceof UpdateComponent, $tool instanceof UpdatePage => $tool->iri,
                $tool instanceof AddComponent => $tool->group ?? $tool->pageData,
                $tool instanceof CreateComponentGroup => $tool->owner,
                $tool instanceof CreatePage, $tool instanceof CreatePageData => null,
            };
            if (null === $target || null !== $exception->iri || Response::HTTP_NOT_FOUND === $exception->status) {
                throw $exception;
            }

            throw new ToolRefusedException($exception->getMessage(), $exception->status, $target);
        }
    }

    private function createPage(CreatePage $tool): ToolResponse
    {
        $this->iriResolver->assertItem($tool->layout, Layout::class);

        $response = $this->contentApi->post($this->iriResolver->collection(Page::class), [
            'reference' => $tool->reference,
            'title' => $tool->title,
            'metaDescription' => $tool->metaDescription,
            'layout' => $tool->layout,
            'uiComponent' => $tool->uiComponent,
            'uiClassNames' => $tool->uiClassNames,
            'isTemplate' => false,
            ...$this->hiddenPlace($tool),
        ]);

        return $this->siteLinks->withLinkToDraft($response, $tool->path);
    }

    private function createPageData(CreatePageData $tool): ToolResponse
    {
        $class = $this->iriResolver->pageDataClass($tool->type);
        $this->componentFields->assertWritable($class, $tool->fields);
        $response = $this->contentApi->post($this->iriResolver->collection($class), [
            ...$tool->fields,
            'title' => $tool->title,
            'metaDescription' => $tool->metaDescription,
            'page' => $this->pageDataTypes->template($class, $tool->type, $tool->template),
            ...$this->hiddenPlace($tool),
        ]);
        $properties = $this->pageDataTypes->componentProperties($class);

        $response = $response->withNote('It is hidden until an admin makes its route live.' . ('' === $properties ? '' : \sprintf(' Its component properties are empty: %s. Fill each one with add_component, pageData and property. Components are drafts, which an admin publishes as well as making the route live.', $properties)));

        return $this->siteLinks->withLinkToDraft($response, $tool->path);
    }

    /**
     * @return array<string, mixed>
     */
    private function hiddenPlace(CreatePage|CreatePageData $tool): array
    {
        $parent = null === $tool->parent ? null : $this->iriResolver->resource($tool->parent, Page::class, AbstractPageData::class);

        return [
            'parentPage' => $parent instanceof Page ? $tool->parent : null,
            'parentPageData' => $parent instanceof AbstractPageData ? $tool->parent : null,
            'isReachableWithoutRoute' => false,
            'route' => ['path' => $tool->path, 'liveAt' => null],
        ];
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
        if ((null === $tool->group) === (null === $tool->pageData) || (null === $tool->pageData) !== (null === $tool->property)) {
            throw new ToolRefusedException('Send either group, or pageData and property.');
        }
        $group = null === $tool->group ? null : $this->iriResolver->resource($tool->group, ComponentGroup::class);
        $class = $this->iriResolver->componentClass($tool->type);
        $this->assertWritable($class, $tool->fields);
        $body = $tool->fields;
        if (null !== $group) {
            $body['componentPositions'] = [['componentGroup' => $this->iriResolver->iri($group)]];
        }

        $isPublishable = $this->publishableComponents->isPublishable($class);
        if ($isPublishable) {
            $this->publishableComponents->assertWritesDrafts($class);
            $body[$this->publishableComponents->publicationField($class)] = null;
        }
        if (null === $group) {
            $this->pageDataComponents->assertPlace($tool->pageData, $tool->property, $class, $tool->type);
        } elseif (!$this->liveChanges->isAllowed() && !$this->hiddenContentChecker->isGroupHidden($group)) {
            throw new ToolRefusedException($isPublishable ? self::PUBLIC_PLACE : self::PUBLIC_COMPONENT, 409);
        }
        $created = $this->contentApi->post($this->iriResolver->collection($class), [...$body, ...$this->fileCopies->dataUris($class, $tool->copyFiles)]);

        return null === $group ? $this->pageDataComponents->link($tool->pageData, $tool->property, $created) : $created;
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

        return $this->contentApi->patch($tool->iri, [...$tool->fields, ...$this->fileCopies->dataUris($component::class, $tool->copyFiles)]);
    }

    private function updatePage(UpdatePage $tool): ToolResponse
    {
        $page = $this->iriResolver->resource($tool->iri, Page::class, AbstractPageData::class);
        if ($page instanceof AbstractPageData) {
            $this->componentFields->assertWritable($page::class, $tool->fields);
        } elseif ([] !== $tool->fields) {
            throw new ToolRefusedException('A page has no fields of its own. Send a title or a metaDescription.');
        }
        $body = [...$tool->fields, ...array_filter(['title' => $tool->title, 'metaDescription' => $tool->metaDescription], static fn (?string $value): bool => null !== $value)];
        if ([] === $body) {
            throw new ToolRefusedException('Send a title, a metaDescription or fields to change.');
        }
        if (!$this->liveChanges->isAllowed() && !$this->hiddenContentChecker->isPageHidden($page)) {
            throw new ToolRefusedException(self::PUBLIC_PAGE, Response::HTTP_CONFLICT);
        }

        return $this->contentApi->patch($tool->iri, $body);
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
