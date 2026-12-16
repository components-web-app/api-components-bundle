<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Fixture;

use ApiPlatform\Metadata\GetCollection;
use ApiPlatform\Metadata\IriConverterInterface;
use ApiPlatform\Metadata\UrlGeneratorInterface;
use Doctrine\Persistence\ObjectManager;
use Psr\Log\LoggerInterface;
use Silverback\ApiComponentsBundle\Annotation\Publishable;
use Silverback\ApiComponentsBundle\AttributeReader\PublishableAttributeReader;
use Silverback\ApiComponentsBundle\AttributeReader\UploadableAttributeReaderInterface;
use Silverback\ApiComponentsBundle\Entity\Core\AbstractComponent;
use Silverback\ApiComponentsBundle\Entity\Core\AbstractPage;
use Silverback\ApiComponentsBundle\Entity\Core\AbstractPageData;
use Silverback\ApiComponentsBundle\Entity\Core\ComponentGroup;
use Silverback\ApiComponentsBundle\Entity\Core\ComponentPosition;
use Silverback\ApiComponentsBundle\Entity\Core\Layout;
use Silverback\ApiComponentsBundle\Entity\Core\Page;
use Silverback\ApiComponentsBundle\Entity\Core\Route;
use Silverback\ApiComponentsBundle\EventListener\Console\ConsoleOutputListener;
use Silverback\ApiComponentsBundle\Fixture\Asset\FixtureAssetLoader;
use Silverback\ApiComponentsBundle\Fixture\Builder\ComponentBuilder;
use Silverback\ApiComponentsBundle\Fixture\Builder\GroupBuilder;
use Silverback\ApiComponentsBundle\Fixture\Builder\IriLink;
use Silverback\ApiComponentsBundle\Fixture\Builder\LayoutBuilder;
use Silverback\ApiComponentsBundle\Fixture\Builder\PageBuilder;
use Silverback\ApiComponentsBundle\Fixture\Builder\PageDataBuilder;
use Silverback\ApiComponentsBundle\Fixture\Load\ExistingContentResolver;
use Silverback\ApiComponentsBundle\Fixture\Load\FixtureLoadLog;
use Silverback\ApiComponentsBundle\Fixture\Load\FixtureLoadPhase;
use Silverback\ApiComponentsBundle\Fixture\Load\FixtureRouteWriter;
use Silverback\ApiComponentsBundle\Fixture\Load\PageDataSpec;
use Silverback\ApiComponentsBundle\Fixture\Load\PageSpec;
use Silverback\ApiComponentsBundle\Fixture\Load\RedirectSpec;
use Silverback\ApiComponentsBundle\Helper\Route\RouteGeneratorInterface;
use Silverback\ApiComponentsBundle\Helper\Timestamped\TimestampedDataPersister;
use Silverback\ApiComponentsBundle\Helper\Uploadable\UploadableFileManager;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\PropertyAccess\Exception\AccessException;
use Symfony\Component\PropertyAccess\Exception\InvalidTypeException;
use Symfony\Component\PropertyAccess\Exception\NoSuchPropertyException;
use Symfony\Component\PropertyAccess\PropertyAccess;
use Symfony\Component\PropertyAccess\PropertyAccessorInterface;
use Symfony\Contracts\Service\ResetInterface;

final class CwaFixtureBuilder implements ResetInterface
{
    private const string CREATED = CwaFixtureSummary::CREATED;
    private const string SKIPPED = CwaFixtureSummary::SKIPPED;

    private ?ObjectManager $manager = null;
    private ?AbstractPage $parentContext = null;
    private ?string $assetManifest = null;
    private FixtureLoadLog $log;
    private ExistingContentResolver $content;
    private FixtureRouteWriter $routes;

    /** @var array<string, LayoutBuilder> */
    private array $layoutBuilders = [];

    /** @var array<string, PageSpec> */
    private array $pageSpecs = [];

    /** @var list<PageDataSpec> */
    private array $pageDataSpecs = [];

    /** @var array<int, \Closure> */
    private array $afterRoutesCallbacks = [];

    /** @var array<int, ComponentBuilder> keyed by spl_object_id of the AbstractComponent */
    private array $componentBuilders = [];

    /** @var array<int, ComponentGroup> keyed by spl_object_id of the GroupBuilder */
    private array $componentGroupMap = [];

    /** @var array<string, ComponentGroup> keyed by full reference, for groups with a location reference */
    private array $namedComponentGroups = [];

    /** @var array<int, true> */
    private array $evaluatedNestedIds = [];

    /** @var array<int, true> */
    private array $firedCallbackIds = [];

    /** @var array<int, int> keyed by spl_object_id of the ComponentBuilder or PageDataBuilder */
    private array $appliedRouteLinks = [];

    /** @var array<int, int> */
    private array $appliedIriLinks = [];

    private bool $hasPendingLinks = false;

    private bool $flushing = false;

    /** @var array<int, object> */
    private array $pendingPersists = [];

    private readonly PropertyAccessorInterface $propertyAccessor;

    public function __construct(
        private readonly TimestampedDataPersister $timestampedPersister,
        private readonly RouteGeneratorInterface $routeGenerator,
        private readonly IriConverterInterface $iriConverter,
        private readonly ?UploadableFileManager $uploadableFileManager = null,
        private readonly ?UploadableAttributeReaderInterface $uploadableAttributeReader = null,
        private readonly ?LoggerInterface $logger = null,
        private readonly ?ConsoleOutputListener $consoleOutput = null,
        private readonly ?PublishableAttributeReader $publishableAttributeReader = null,
        private readonly ?FixtureAssetLoader $assetLoader = null,
    ) {
        $this->propertyAccessor = PropertyAccess::createPropertyAccessor();
        $this->startLoad();
    }

    public function withManager(ObjectManager $manager): static
    {
        $this->reset();
        $this->manager = $manager;
        $this->startLoad();

        return $this;
    }

    public function withAssetManifest(string $path): static
    {
        $this->assetManifest = $path;

        return $this;
    }

    public function asset(string $hash, ?string $name = null): UploadedFile
    {
        if (null === $this->assetLoader) {
            throw new \LogicException('asset() needs the fixture asset loader. Pass it to the CwaFixtureBuilder.');
        }
        if (null === $this->assetManifest) {
            throw new \LogicException('asset() is only available while an AbstractCwaScaffold loads, which tells the builder where its asset manifest is.');
        }

        return $this->assetLoader->load($this->assetManifest, $hash, $name);
    }

    public function reset(): void
    {
        $this->manager = null;
        $this->parentContext = null;
        $this->assetManifest = null;
        $this->assetLoader?->reset();
        $this->layoutBuilders = [];
        $this->pageSpecs = [];
        $this->pageDataSpecs = [];
        $this->afterRoutesCallbacks = [];
        $this->appliedRouteLinks = [];
        $this->appliedIriLinks = [];
        $this->componentBuilders = [];
        $this->componentGroupMap = [];
        $this->namedComponentGroups = [];
        $this->evaluatedNestedIds = [];
        $this->firedCallbackIds = [];
        $this->hasPendingLinks = false;
        $this->flushing = false;
        $this->pendingPersists = [];
        $this->startLoad();
    }

    public function getSummary(): CwaFixtureSummary
    {
        return $this->log->summary;
    }

    public function reportSummary(): void
    {
        $message = (string) $this->log->summary;
        $this->log->info($message);
        $this->consoleOutput?->getOutput()?->writeln(\sprintf('  <comment>></comment> <info>%s</info>', $message));
    }

    public function layout(string $ref, string $uiComponent, ?array $uiClassNames = null): LayoutBuilder
    {
        if (!isset($this->layoutBuilders[$ref])) {
            $layout = new Layout();
            $layout->reference = $ref;
            $layout->uiComponent = '' !== $uiComponent ? 'CwaLayout' . $uiComponent : null;
            $layout->uiClassNames = $uiClassNames;
            $this->layoutBuilders[$ref] = new LayoutBuilder($layout);
        }

        return $this->layoutBuilders[$ref];
    }

    public function page(
        string $ref,
        string $uiComponent,
        string $layout,
        ?string $route = null,
        ?string $routeName = null,
        bool $isTemplate = false,
        ?\Closure $configure = null,
        ?array $uiClassNames = null,
    ): PageBuilder {
        if (!isset($this->pageSpecs[$ref])) {
            $page = new Page();
            $page->reference = $ref;
            $page->uiComponent = '' !== $uiComponent ? 'CwaPage' . $uiComponent : null;
            $page->uiClassNames = $uiClassNames;
            $page->isTemplate = $isTemplate;
            if ($this->parentContext instanceof AbstractPageData) {
                $page->setParentPageData($this->parentContext);
            } elseif ($this->parentContext instanceof Page) {
                $page->setParentPage($this->parentContext);
            }
            $builder = new PageBuilder($page);
            if (null !== $configure) {
                $configure($builder);
            }
            $spec = new PageSpec($builder, $layout, $route, $routeName, $isTemplate);
            $this->pageSpecs[$ref] = $spec;
            $this->routes->addSpec($spec);
        }

        return $this->pageSpecs[$ref]->builder;
    }

    public function pageData(
        AbstractPageData $pageData,
        ?string $template = null,
        ?string $route = null,
        ?string $routeName = null,
        ?\Closure $configure = null,
    ): PageDataBuilder {
        if ($this->parentContext instanceof Page) {
            $pageData->setParentPage($this->parentContext);
        } elseif ($this->parentContext instanceof AbstractPageData) {
            $pageData->setParentPageData($this->parentContext);
        }

        $builder = new PageDataBuilder($pageData);
        if (null !== $configure) {
            $configure($builder);
        }
        $spec = new PageDataSpec($builder, $template, $route, $routeName);
        $this->pageDataSpecs[] = $spec;
        $this->routes->addSpec($spec);

        return $builder;
    }

    public function persist(object $entity): static
    {
        if (!$this->flushing) {
            $this->pendingPersists[spl_object_id($entity)] = $entity;

            return $this;
        }
        if ($this->content->reachesSkipped($entity)) {
            $this->content->markSkipped($entity);
            $this->log->note(self::SKIPPED, $entity instanceof AbstractComponent ? CwaFixtureSummary::COMPONENT : CwaFixtureSummary::ENTITY, $entity::class, 'linked to skipped content');

            return $this;
        }
        $this->persistWithAssociations($entity);

        return $this;
    }

    public function component(AbstractComponent $component): ComponentBuilder
    {
        $oid = spl_object_id($component);
        if (!isset($this->componentBuilders[$oid])) {
            $this->componentBuilders[$oid] = new ComponentBuilder($component, $this->linkDraft(...));
        }

        return $this->componentBuilders[$oid];
    }

    /**
     * @template T of object
     *
     * @param T $resource
     *
     * @return T
     */
    public function publish(object $resource, ?\DateTimeInterface $at = null): object
    {
        $fieldName = $this->publishableConfiguration($resource, 'be published')->fieldName;
        $type = $this->manager?->getClassMetadata($resource::class)->getTypeOfField($fieldName);
        $at ??= new \DateTimeImmutable();
        $date = str_contains((string) $type, '_immutable') ? \DateTimeImmutable::createFromInterface($at) : \DateTime::createFromInterface($at);
        $this->propertyAccessor->setValue($resource, $fieldName, $date);

        return $resource;
    }

    public function afterRoutes(\Closure $callback): static
    {
        $this->afterRoutesCallbacks[] = $callback;

        return $this;
    }

    public function redirect(string $path, string|PageBuilder|PageDataBuilder $to, ?string $name = null): static
    {
        $this->routes->addRedirect(new RedirectSpec($path, $to, $name));

        return $this;
    }

    public function getRoute(string $routeName): Route
    {
        return $this->routes->find($routeName) ?? throw new \LogicException(\sprintf('Named route "%s" not found. Did you call flush() before getRoute()?', $routeName));
    }

    public function flush(): void
    {
        $this->flushing = true;
        try {
            foreach (FixtureLoadPhase::cases() as $phase) {
                if ($this->runPhase($phase)) {
                    $this->manager->flush();
                }
            }
        } finally {
            $this->flushing = false;
        }
    }

    private function startLoad(): void
    {
        $this->log = new FixtureLoadLog($this->logger);
        $this->content = new ExistingContentResolver(
            $this->manager,
            $this->log,
            $this->routeGenerator,
            fn (object $component): array => ($this->componentBuilders[spl_object_id($component)] ?? null)?->getGroupBuilders() ?? [],
        );
        $this->routes = new FixtureRouteWriter($this->manager, $this->content, $this->log, $this->routeGenerator, $this->timestampedPersister);
    }

    private function runPhase(FixtureLoadPhase $phase): bool
    {
        return match ($phase) {
            FixtureLoadPhase::PersistDeclaredContent => $this->persistDeclaredContent(),
            FixtureLoadPhase::RunNestedClosures => $this->runNestedClosures(),
            FixtureLoadPhase::WriteRoutes => $this->routes->write(),
            FixtureLoadPhase::LinkRoutesAndRunCallbacks => $this->linkRoutesAndRunCallbacks(),
            FixtureLoadPhase::PlaceComponents => $this->placeComponents(),
        };
    }

    private function linkDraft(AbstractComponent $published, AbstractComponent $draft): void
    {
        $this->propertyAccessor->setValue($draft, $this->publishableConfiguration($published, 'have a draft')->associationName, $published);
    }

    private function publishableConfiguration(object $resource, string $action): Publishable
    {
        if (null === $this->publishableAttributeReader || !$this->publishableAttributeReader->isConfigured($resource)) {
            throw new \LogicException(\sprintf('%s is not publishable, so it cannot %s.', $resource::class, $action));
        }

        return $this->publishableAttributeReader->getConfiguration($resource);
    }

    private function persistDeclaredContent(): bool
    {
        $entityCountBefore = $this->content->persistedCount();
        $groupCountBefore = \count($this->componentGroupMap) + \count($this->namedComponentGroups);

        foreach ($this->layoutBuilders as $ref => $layoutBuilder) {
            $layout = $layoutBuilder->getLayout();
            $this->content->decideLayout($layoutBuilder, (string) $ref);
            if ($this->content->isCreated($layoutBuilder)) {
                $this->persistWithAssociations($layout);
            }
            foreach ($layoutBuilder->getGroupBuilders() as $groupBuilder) {
                $this->createAndLinkComponentGroup($groupBuilder, $this->content->resolve($layout));
            }
        }

        foreach ($this->pageSpecs as $ref => $spec) {
            $this->processPage((string) $ref, $spec);
        }

        foreach ($this->pageDataSpecs as $spec) {
            $this->processPageData($spec);
        }

        if (!$this->hasNestedClosures()) {
            $this->processComponentBuilders();
        }

        foreach ($this->pendingPersists as $oid => $entity) {
            unset($this->pendingPersists[$oid]);
            $this->persist($entity);
        }

        $hadNew = $this->content->persistedCount() > $entityCountBefore
            || \count($this->componentGroupMap) + \count($this->namedComponentGroups) > $groupCountBefore
            || $this->hasPendingLinks;
        $this->hasPendingLinks = false;

        return $hadNew;
    }

    private function runNestedClosures(): bool
    {
        $entityCountBefore = $this->content->persistedCount();
        $processedPageDataCount = \count($this->pageDataSpecs);
        $processedPageRefs = array_flip(array_keys($this->pageSpecs));
        $hasNew = false;

        while ($this->runNestedPass()) {
            foreach (array_diff_key($this->pageSpecs, $processedPageRefs) as $ref => $spec) {
                $processedPageRefs[$ref] = true;
                $this->processPage((string) $ref, $spec);
                $hasNew = true;
            }

            foreach (\array_slice($this->pageDataSpecs, $processedPageDataCount) as $spec) {
                ++$processedPageDataCount;
                $this->processPageData($spec);
                $hasNew = true;
            }
        }

        if ($this->processComponentBuilders()) {
            $hasNew = true;
        }

        $hasNew = $hasNew || $this->content->persistedCount() > $entityCountBefore || $this->hasPendingLinks;
        $this->hasPendingLinks = false;

        return $hasNew;
    }

    private function runNestedPass(): bool
    {
        $ran = false;
        foreach ($this->pageDataSpecs as $spec) {
            $ran = $this->runNestedOf($spec) || $ran;
        }
        foreach ($this->pageSpecs as $spec) {
            $ran = $this->runNestedOf($spec) || $ran;
        }

        return $ran;
    }

    private function runNestedOf(PageSpec|PageDataSpec $spec): bool
    {
        $closures = $spec->builder->getNestedClosures();
        if ([] === $closures) {
            return false;
        }
        $oid = spl_object_id($spec->builder);
        if (isset($this->evaluatedNestedIds[$oid])) {
            return false;
        }
        $this->evaluatedNestedIds[$oid] = true;
        if ($spec instanceof PageSpec) {
            $this->runNested($closures, $this->content->resolve($spec->builder->getPage()));

            return true;
        }
        if (self::SKIPPED === $this->content->decisionOf($spec->builder)) {
            return false;
        }
        $beforePageRefs = array_keys($this->pageSpecs);
        $this->runNested($closures, $this->content->resolve($spec->builder->getPageData()));
        $spec->builder->setChildPageRefs(array_values(array_diff(array_keys($this->pageSpecs), $beforePageRefs)));

        return true;
    }

    /**
     * @param list<\Closure> $closures
     */
    private function runNested(array $closures, object $parent): void
    {
        $this->parentContext = $parent;
        try {
            foreach ($closures as $closure) {
                $closure($this);
            }
        } finally {
            $this->parentContext = null;
        }
    }

    private function hasNestedClosures(): bool
    {
        foreach ([...$this->pageSpecs, ...$this->pageDataSpecs] as $spec) {
            if ([] !== $spec->builder->getNestedClosures()) {
                return true;
            }
        }

        return false;
    }

    private function processComponentBuilders(): bool
    {
        $groupCountBefore = \count($this->componentGroupMap);

        foreach ($this->componentBuilders as $componentBuilder) {
            if ([] === $componentBuilder->getGroupBuilders()) {
                continue;
            }
            $component = $componentBuilder->getComponent();
            if ($this->content->reachesSkipped($component)) {
                $this->content->markSkipped($component);
                continue;
            }
            $this->persistWithAssociations($component);
            foreach ($componentBuilder->getGroupBuilders() as $groupBuilder) {
                $this->createAndLinkComponentGroup($groupBuilder, $component);
            }
        }

        return \count($this->componentGroupMap) > $groupCountBefore;
    }

    private function processPage(string $ref, PageSpec $spec): void
    {
        $builder = $spec->builder;
        $page = $builder->getPage();
        $this->content->decidePage($ref, $spec);
        if ($this->content->isCreated($builder)) {
            $layoutBuilder = $this->layoutBuilders[$spec->layoutRef] ?? null;
            if (null !== $layoutBuilder) {
                $page->layout = $this->content->resolve($layoutBuilder->getLayout());
            }
            $this->persistWithAssociations($page);
        }
        foreach ($builder->getGroupBuilders() as $groupBuilder) {
            $this->createAndLinkComponentGroup($groupBuilder, $this->content->resolve($page));
        }
    }

    private function processPageData(PageDataSpec $spec): void
    {
        $builder = $spec->builder;
        $pageData = $builder->getPageData();
        $this->content->decidePageData($spec, null !== $spec->templateRef ? ($this->pageSpecs[$spec->templateRef] ?? null)?->builder : null);
        if (!$this->content->isCreated($builder)) {
            return;
        }
        if (null !== $spec->templateRef && isset($this->pageSpecs[$spec->templateRef])) {
            $pageData->page = $this->content->resolve($this->pageSpecs[$spec->templateRef]->builder->getPage());
        }
        $this->persistWithAssociations($pageData);
    }

    private function createAndLinkComponentGroup(GroupBuilder $groupBuilder, Layout|Page|AbstractComponent $owner): void
    {
        $groupBuilderId = spl_object_id($groupBuilder);
        if (isset($this->componentGroupMap[$groupBuilderId]) || $this->content->isGroupBuilderSkipped($groupBuilder)) {
            return;
        }

        $owner = $this->publishedGroupOwner($owner);
        $ownerIri = $this->iriConverter->getIriFromResource($owner);
        $locationRef = $groupBuilder->getLocationReference() ?? $ownerIri;
        $fullRef = $groupBuilder->getName() . '_' . $locationRef;

        $componentGroup = null !== $groupBuilder->getLocationReference() ? ($this->namedComponentGroups[$fullRef] ?? null) : null;
        if (null === $componentGroup) {
            $existing = $this->content->findOne(ComponentGroup::class, ['reference' => $fullRef]);
            if ($existing instanceof ComponentGroup) {
                $componentGroup = $existing;
                $this->content->markExisting($existing);
                if (null !== $groupBuilder->getLocationReference()) {
                    $this->namedComponentGroups[$fullRef] = $existing;
                }
                $this->log->note(CwaFixtureSummary::KEPT, CwaFixtureSummary::GROUP, $fullRef);
            }
        }

        if (null !== $componentGroup && $this->content->isExisting($componentGroup)) {
            if ($this->linkGroup($componentGroup, $owner)) {
                $this->hasPendingLinks = true;
            }
            $this->content->skipGroupBuilder($groupBuilder);
            $positions = \count($groupBuilder->getComponents()) + \count($groupBuilder->getPageDataPositions());
            if ($positions > 0) {
                $this->log->skippedPositions($positions, $groupBuilder->getName(), $this->describeOwner($owner));
            }

            return;
        }

        if (null === $componentGroup) {
            $componentGroup = new ComponentGroup();
            $componentGroup->location = $ownerIri;
            $componentGroup->reference = $fullRef;
            $componentGroup->maxComponents = $groupBuilder->getMaxComponents();

            foreach ($groupBuilder->getAllowedClasses() as $class) {
                $componentGroup->addAllowedComponent($this->collectionIri($class));
            }
            $allowedComponentUi = [];
            foreach ($groupBuilder->getAllowedComponentUi() as $class => $rule) {
                $allowedComponentUi[$this->collectionIri($class)] = $rule;
            }
            $componentGroup->setAllowedComponentUi($allowedComponentUi);

            $this->timestampedPersister->persistTimestampedFields($componentGroup, true);
            $this->manager->persist($componentGroup);
            $this->log->note(self::CREATED, CwaFixtureSummary::GROUP, $fullRef);

            if (null !== $groupBuilder->getLocationReference()) {
                $this->namedComponentGroups[$fullRef] = $componentGroup;
            }
        }

        $this->linkGroup($componentGroup, $owner);
        $this->componentGroupMap[$groupBuilderId] = $componentGroup;
    }

    private function collectionIri(string $class): string
    {
        return (string) $this->iriConverter->getIriFromResource($class, UrlGeneratorInterface::ABS_PATH, (new GetCollection())->withClass($class));
    }

    private function publishedGroupOwner(Layout|Page|AbstractComponent $owner): Layout|Page|AbstractComponent
    {
        if (!$owner instanceof AbstractComponent || null === $this->publishableAttributeReader || !$this->publishableAttributeReader->isConfigured($owner)) {
            return $owner;
        }
        $published = $this->propertyAccessor->getValue($owner, $this->publishableAttributeReader->getConfiguration($owner)->associationName);

        return $published instanceof AbstractComponent ? $published : $owner;
    }

    private function linkGroup(ComponentGroup $componentGroup, Layout|Page|AbstractComponent $owner): bool
    {
        if ($owner->getComponentGroups()->contains($componentGroup)) {
            return false;
        }
        if ($owner instanceof Layout) {
            $owner->getComponentGroups()->add($componentGroup);
            $componentGroup->layouts->add($owner);
        } elseif ($owner instanceof Page) {
            $owner->getComponentGroups()->add($componentGroup);
            $componentGroup->pages->add($owner);
        } else {
            $owner->addComponentGroup($componentGroup);
            $componentGroup->components->add($owner);
        }

        return true;
    }

    private function linkRoutesAndRunCallbacks(): bool
    {
        $this->resolveRouteLinks();
        $hasChanges = false;

        foreach ($this->pageDataSpecs as $spec) {
            $cb = $spec->builder->getOnRoutesCreated();
            if (null === $cb) {
                continue;
            }
            $oid = spl_object_id($spec->builder);
            if (isset($this->firedCallbackIds[$oid])) {
                continue;
            }
            $this->firedCallbackIds[$oid] = true;
            if (self::CREATED !== ($this->content->decisionOf($spec->builder) ?? self::CREATED)) {
                $this->log->debug(\sprintf('onRoutesCreated was not called for the page data `%s`, which was not created.', $spec->builder->getPageData()->getTitle()));
                continue;
            }
            $childBuilders = array_values(array_filter(array_map(
                fn ($ref) => ($this->pageSpecs[$ref] ?? null)?->builder,
                $spec->builder->getChildPageRefs(),
            )));
            $cb($childBuilders);
            $hasChanges = true;
        }

        foreach ($this->afterRoutesCallbacks as $index => $callback) {
            unset($this->afterRoutesCallbacks[$index]);
            $callback($this);
            $hasChanges = true;
        }

        $this->resolveRouteLinks();

        if (!$hasChanges) {
            return false;
        }
        $this->routes->applyRedirectTo();
        $this->hasPendingLinks = false;

        return true;
    }

    private function resolveRouteLinks(): void
    {
        $this->content->syncSkipped();

        foreach ($this->componentBuilders as $componentBuilder) {
            $component = $componentBuilder->getComponent();
            if ($this->content->isSkipped($component)) {
                continue;
            }
            $this->applyRouteLinks($componentBuilder, $component, $componentBuilder->getRouteLinks());
            $this->applyIriLinks($componentBuilder, $component, $componentBuilder->getIriLinks());
        }

        foreach ($this->pageDataSpecs as $spec) {
            if (!$this->content->isCreated($spec->builder)) {
                continue;
            }
            $this->applyRouteLinks($spec->builder, $spec->builder->getPageData(), $spec->builder->getRouteLinks());
            $this->applyIriLinks($spec->builder, $spec->builder->getPageData(), $spec->builder->getIriLinks());
        }
    }

    /**
     * @param list<array{string, string|PageBuilder|PageDataBuilder}> $links
     */
    private function applyRouteLinks(ComponentBuilder|PageDataBuilder $builder, object $target, array $links): void
    {
        $oid = spl_object_id($builder);
        $pending = \array_slice($links, $this->appliedRouteLinks[$oid] ?? 0);
        $this->appliedRouteLinks[$oid] = \count($links);
        foreach ($pending as [$property, $routeTarget]) {
            $route = $this->routes->to($routeTarget, \sprintf('%s::$%s links to', $target::class, $property));
            try {
                $this->propertyAccessor->setValue($target, $property, $route);
            } catch (NoSuchPropertyException|InvalidTypeException $exception) {
                throw new \LogicException(\sprintf('linkRoute(): %s has no writable property "%s" that can hold a Route.', $target::class, $property), 0, $exception);
            }
            if ($this->content->isPersisted($target)) {
                $this->hasPendingLinks = true;
            }
        }
    }

    /**
     * @param list<IriLink> $links
     */
    private function applyIriLinks(ComponentBuilder|PageDataBuilder $builder, object $target, array $links): void
    {
        $oid = spl_object_id($builder);
        $pending = \array_slice($links, $this->appliedIriLinks[$oid] ?? 0);
        $this->appliedIriLinks[$oid] = \count($links);
        foreach ($pending as $link) {
            $iri = (string) $this->iriConverter->getIriFromResource($this->iriLinkTarget($link, \sprintf('%s::$%s links to', $target::class, $link->describe())));
            try {
                $this->propertyAccessor->setValue($target, $link->property, [] === $link->key ? $iri : $this->withIriAtKey($target, $link, $iri));
            } catch (AccessException|InvalidTypeException $exception) {
                throw new \LogicException(\sprintf('linkIri(): %s has no writable property "%s" that can hold an IRI.', $target::class, $link->property), 0, $exception);
            }
            if ($this->content->isPersisted($target)) {
                $this->hasPendingLinks = true;
            }
        }
    }

    private function iriLinkTarget(IriLink $link, string $referrer): object
    {
        if (IriLink::ROUTE === $link->target) {
            return $this->routes->to($link->name, $referrer);
        }
        if ($link->name instanceof PageBuilder) {
            return $this->content->resolve($link->name->getPage());
        }
        if ($link->name instanceof PageDataBuilder) {
            return $this->content->resolve($link->name->getPageData());
        }

        return match ($link->target) {
            IriLink::PAGE => (isset($this->pageSpecs[$link->name]) ? $this->content->resolve($this->pageSpecs[$link->name]->builder->getPage()) : $this->content->findOne(Page::class, ['reference' => $link->name]))
                ?? throw new \LogicException(\sprintf('%s the page "%s", but no page in this load or the database has that reference.', $referrer, $link->name)),
            IriLink::LAYOUT => (isset($this->layoutBuilders[$link->name]) ? $this->content->resolve($this->layoutBuilders[$link->name]->getLayout()) : $this->content->findOne(Layout::class, ['reference' => $link->name]))
                ?? throw new \LogicException(\sprintf('%s the layout "%s", but no layout in this load or the database has that reference.', $referrer, $link->name)),
            default => $this->pageDataAt($this->routes->namedBy($link->name, $referrer))
                ?? throw new \LogicException(\sprintf('%s the page data at the route "%s", but that route has no page data.', $referrer, $link->name)),
        };
    }

    private function pageDataAt(Route $route): ?AbstractPageData
    {
        if (null !== $route->getPageData()) {
            return $route->getPageData();
        }
        foreach ($this->pageDataSpecs as $spec) {
            $pageData = $this->content->resolve($spec->builder->getPageData());
            if ($pageData->getRoute() === $route) {
                return $pageData;
            }
        }

        return null;
    }

    /**
     * @return array<mixed>
     */
    private function withIriAtKey(object $target, IriLink $link, string $iri): array
    {
        $value = $this->propertyAccessor->getValue($target, $link->property) ?? [];
        $path = $target::class . '::$' . $link->property;
        if (!\is_array($value)) {
            throw new \LogicException(\sprintf('linkIri(): %s is not an array, so it has no key %s.', $path, json_encode($link->key[0])));
        }
        $cursor = &$value;
        $last = \count($link->key) - 1;
        foreach ($link->key as $index => $segment) {
            if ($index === $last) {
                $cursor[$segment] = $iri;
                break;
            }
            $cursor[$segment] ??= [];
            $path .= '[' . json_encode($segment) . ']';
            if (!\is_array($cursor[$segment])) {
                throw new \LogicException(\sprintf('linkIri(): %s is not an array, so it has no key %s.', $path, json_encode($link->key[$index + 1])));
            }
            $cursor = &$cursor[$segment];
        }

        return $value;
    }

    private function placeComponents(): bool
    {
        $hasPositions = false;

        foreach ($this->layoutBuilders as $layoutBuilder) {
            foreach ($layoutBuilder->getGroupBuilders() as $groupBuilder) {
                if ($this->createPositions($groupBuilder)) {
                    $hasPositions = true;
                }
            }
        }

        foreach ($this->pageSpecs as $spec) {
            foreach ($spec->builder->getGroupBuilders() as $groupBuilder) {
                if ($this->createPositions($groupBuilder)) {
                    $hasPositions = true;
                }
            }
        }

        foreach ($this->componentBuilders as $componentBuilder) {
            foreach ($componentBuilder->getGroupBuilders() as $groupBuilder) {
                if ($this->createPositions($groupBuilder)) {
                    $hasPositions = true;
                }
            }
        }

        foreach ($this->componentBuilders as $componentBuilder) {
            if ([] === $componentBuilder->getGroupBuilders() && $this->persistLoose($componentBuilder->getComponent())) {
                $hasPositions = true;
            }
        }

        foreach ($this->componentBuilders as $componentBuilder) {
            foreach ($componentBuilder->getDrafts() as $draft) {
                if ($this->persistLoose($draft)) {
                    $hasPositions = true;
                }
            }
        }

        $hasNew = $hasPositions || $this->hasPendingLinks;
        $this->hasPendingLinks = false;

        return $hasNew;
    }

    private function persistLoose(AbstractComponent $component): bool
    {
        if ($this->content->isSkipped($component) || $this->content->isSettled($component)) {
            return false;
        }
        if ($this->content->reachesSkipped($component)) {
            $this->content->markSkipped($component);
            $this->log->note(self::SKIPPED, CwaFixtureSummary::COMPONENT, $component::class, 'linked to skipped content');

            return false;
        }
        $this->persistWithAssociations($component);

        return true;
    }

    private function createPositions(GroupBuilder $groupBuilder): bool
    {
        if ($this->content->isGroupBuilderSkipped($groupBuilder)) {
            $this->content->syncSkipped();
            $groupBuilder->getNewComponents();
            $groupBuilder->getNewPageDataPositions();

            return false;
        }

        $componentGroup = $this->componentGroupMap[spl_object_id($groupBuilder)] ?? null;
        if (null === $componentGroup) {
            return false;
        }

        $hasAny = false;

        foreach ($groupBuilder->getNewComponents() as $item) {
            $component = $item['component'];
            if ($this->content->reachesSkipped($component)) {
                $this->content->markSkipped($component);
                $this->log->note(self::SKIPPED, CwaFixtureSummary::COMPONENT, $component::class, 'linked to skipped content');
                continue;
            }
            $position = new ComponentPosition();
            $position->sortValue = $item['sort'];
            $position->component = $component;
            $position->componentGroup = $componentGroup;
            $this->timestampedPersister->persistTimestampedFields($position, true);
            $this->persistWithAssociations($component);
            $this->manager->persist($position);
            $hasAny = true;
        }

        foreach ($groupBuilder->getNewPageDataPositions() as $item) {
            $position = new ComponentPosition();
            $position->sortValue = $item['sort'];
            $position->pageDataProperty = $item['property'];
            $position->pageDataClass = $item['class'];
            $position->componentGroup = $componentGroup;
            $this->timestampedPersister->persistTimestampedFields($position, true);
            $this->manager->persist($position);
            $hasAny = true;
        }

        return $hasAny;
    }

    private function describeOwner(Layout|Page|AbstractComponent $owner): string
    {
        return match (true) {
            $owner instanceof Layout => \sprintf('the layout `%s`', $owner->reference),
            $owner instanceof Page => \sprintf('the page `%s`', $owner->reference),
            default => \sprintf('a %s component', $owner::class),
        };
    }

    private function persistWithAssociations(object $entity): void
    {
        if ($this->content->isPersisted($entity) || $this->content->isExisting($entity)) {
            return;
        }
        $wasManaged = $this->manager->contains($entity);
        if ((!$wasManaged || $this->content->isScheduledForInsert($entity)) && $this->timestampedPersister->isConfigured($entity)) {
            $this->timestampedPersister->persistTimestampedFields($entity, true);
        }
        $this->content->markPersisted($entity);
        $this->manager->persist($entity);
        $this->persistUploadedFile($entity);
        if ($entity instanceof AbstractComponent && !$wasManaged) {
            $this->log->note(self::CREATED, CwaFixtureSummary::COMPONENT, $entity::class);
        }

        foreach ($this->content->owningRelations($entity) as $related) {
            $this->persistWithAssociations($related);
        }
    }

    private function persistUploadedFile(object $entity): void
    {
        if (null === $this->uploadableFileManager
            || null === $this->uploadableAttributeReader
            || !$this->uploadableAttributeReader->isConfigured($entity)) {
            return;
        }

        $this->uploadableFileManager->persistFiles($entity);
    }
}
