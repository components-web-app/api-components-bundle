<?php

/*
 * This file is part of the CWA API Bundle
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Cwa\ApiBundle\Mcp;

use Cwa\ApiBundle\AttributeReader\RoutePrefixAttributeReader;
use Cwa\ApiBundle\Entity\Core\AbstractComponent;
use Cwa\ApiBundle\Entity\Core\AbstractPageData;
use Cwa\ApiBundle\Entity\Core\Page;
use Cwa\ApiBundle\Repository\Core\AbstractPageDataRepository;
use Cwa\ApiBundle\Repository\Core\PageRepository;

final readonly class PageDataTypes
{
    public function __construct(
        private ContentIriResolver $iriResolver,
        private ComponentFields $componentFields,
        private PublishableComponents $publishableComponents,
        private RoutePrefixAttributeReader $routePrefixReader,
        private PageRepository $pageRepository,
        private AbstractPageDataRepository $pageDataRepository,
    ) {
    }

    /**
     * @return array{types: list<array<string, mixed>>, componentTypes: array<string, array<string, mixed>>}
     */
    public function describe(): array
    {
        $this->publishableComponents->assertMayEditDrafts();
        $types = [];
        $componentTypes = [];
        foreach ($this->iriResolver->types(AbstractPageData::class) as $type => $class) {
            $components = $this->acceptedTypes($class);
            $latest = $this->pageDataRepository->findLatestReferenceTo($class);
            $types[] = [
                'type' => $type,
                'routePrefix' => $this->routePrefixReader->isConfigured($class) ? $this->routePrefixReader->getConfiguration($class)->prefix : null,
                'templates' => array_map(fn (Page $template): array => ['@id' => $this->iriResolver->iri($template), 'reference' => $template->reference, 'title' => $template->getTitle()], $this->pageRepository->findTemplatesOf($class)),
                'fields' => (object) ($this->componentFields->types($class) ?? []),
                'components' => (object) array_map(array_keys(...), $components),
                'example' => null === $latest ? null : $this->iriResolver->iri($latest),
            ];
            $componentTypes += array_merge(...array_values($components));
        }
        ksort($componentTypes);

        return ['types' => $types, 'componentTypes' => array_map($this->describeComponent(...), $componentTypes)];
    }

    /**
     * @param class-string<AbstractPageData> $class
     */
    public function template(string $class, string $type, ?string $iri): string
    {
        if (null !== $iri) {
            if (!$this->iriResolver->resource($iri, Page::class)->isTemplate) {
                throw new ToolRefusedException(\sprintf('template: %s is not a template. list_page_data_types lists the templates of each type.', $iri));
            }

            return $iri;
        }
        $this->publishableComponents->assertMayEditDrafts();
        $templates = $this->pageRepository->findTemplatesOf($class);
        if ([] === $templates) {
            throw new ToolRefusedException(\sprintf('template: no template is known for %s. Send the @id of one; list_pages with isTemplate lists them.', $type));
        }
        if (1 < \count($templates)) {
            throw new ToolRefusedException(\sprintf('template: %s has several templates, so send the @id of one: %s.', $type, implode(', ', array_map(fn (Page $template): string => \sprintf('%s (%s)', $this->iriResolver->iri($template), $template->reference), $templates))));
        }

        return $this->iriResolver->iri($templates[0]);
    }

    /**
     * @param class-string<AbstractPageData>  $class
     * @param class-string<AbstractComponent> $componentClass
     */
    public function assertAccepts(string $class, string $property, string $componentClass, string $componentType): void
    {
        $accepted = $this->acceptedTypes($class);
        if (!isset($accepted[$property])) {
            throw new ToolRefusedException(\sprintf('"%s" is not a component property of %s. %s', $property, (new \ReflectionClass($class))->getShortName(), [] === $accepted ? 'It has no component properties.' : \sprintf('Its component properties are: %s.', $this->componentProperties($class))));
        }
        if (!\in_array($componentClass, $accepted[$property], true)) {
            throw new ToolRefusedException(\sprintf('%s does not accept %s. It accepts %s.', $property, $componentType, implode(', ', array_keys($accepted[$property]))));
        }
    }

    /**
     * @param class-string<AbstractPageData> $class
     */
    public function componentProperties(string $class): string
    {
        $properties = [];
        foreach ($this->acceptedTypes($class) as $property => $types) {
            $properties[] = \sprintf('%s (%s)', $property, implode(' or ', array_keys($types)));
        }

        return implode(', ', $properties);
    }

    /**
     * @param class-string<AbstractPageData> $class
     *
     * @return array<string, array<string, class-string<AbstractComponent>>>
     */
    private function acceptedTypes(string $class): array
    {
        $types = $this->iriResolver->types(AbstractComponent::class);

        return array_map(static fn (string $target): array => array_filter($types, static fn (string $componentClass): bool => is_a($componentClass, $target, true)), $this->componentFields->componentProperties($class));
    }

    /**
     * @param class-string<AbstractComponent> $class
     *
     * @return array{drafts: bool, fields: object, uploadFields: list<string>}
     */
    private function describeComponent(string $class): array
    {
        return [
            'drafts' => $this->publishableComponents->isPublishable($class),
            'fields' => (object) ($this->componentFields->types($class) ?? []),
            'uploadFields' => $this->componentFields->uploadFields($class),
        ];
    }
}
