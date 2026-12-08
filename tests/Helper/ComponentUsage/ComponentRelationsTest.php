<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Tests\Helper\ComponentUsage;

use PHPUnit\Framework\Attributes\DataProvider;
use Silverback\ApiComponentsBundle\Entity\Core\AbstractComponent;
use Silverback\ApiComponentsBundle\Entity\Core\ComponentInterface;
use Silverback\ApiComponentsBundle\Tests\Functional\TestBundle\Entity\DummyComponent;
use Silverback\ApiComponentsBundle\Tests\Functional\TestBundle\Entity\DummyComponentWithInheritedRelations;
use Silverback\ApiComponentsBundle\Tests\Functional\TestBundle\Entity\DummyComponentWithRelated;
use Silverback\ApiComponentsBundle\Tests\Functional\TestBundle\Entity\DummyComponentWithRelations;
use Silverback\ApiComponentsBundle\Tests\Functional\TestBundle\Entity\DummyPublishableComponent;
use Silverback\ApiComponentsBundle\Tests\Functional\TestBundle\Entity\DummyPublishableCustomComponent;
use Silverback\ApiComponentsBundle\Tests\Helper\OrphanedResource\OrphanedResourceDatabaseTestCase;

class ComponentRelationsTest extends OrphanedResourceDatabaseTestCase
{
    public function test_every_relation_between_components_is_found_from_the_component_declaring_it(): void
    {
        $image = $this->persist(new DummyComponent());
        $link = $this->persist(new DummyComponentWithRelated());
        $link->related = $image;
        $dish = $this->persist(new DummyComponentWithRelations());
        $dish->photo = $image;
        $dish->photos->add($link);
        $side = $this->persist(new DummyComponentWithRelations());
        $side->main = $dish;

        self::assertSame($this->sorted([
            [$link, null, $image],
            [$dish, null, $image],
            [$dish, null, $link],
            [$side, null, $dish],
            [$dish, null, $side],
        ]), $this->findAll());
    }

    public function test_an_inherited_relation_is_found_once_and_the_subclass_s_own_relation_too(): void
    {
        $photo = $this->persist(new DummyComponent());
        $garnish = $this->persist(new DummyComponent());
        $dish = $this->persist(new DummyComponentWithInheritedRelations());
        $dish->photo = $photo;
        $dish->garnish = $garnish;

        self::assertSame($this->sorted([[$dish, null, $photo], [$dish, null, $garnish]]), $this->findAll());
    }

    public function test_a_draft_s_link_to_its_published_component_is_not_a_relation(): void
    {
        $this->draftOf($this->persist(new DummyComponentWithRelations()));
        $this->persist((new DummyPublishableCustomComponent())->setCustomPublishedResource($this->persist(new DummyPublishableCustomComponent())));

        self::assertSame([], $this->findAll());
    }

    public function test_a_draft_holding_a_component_is_found_with_its_published_component(): void
    {
        $published = $this->persist(new DummyComponentWithInheritedRelations());
        $draft = $this->draftOf($published);
        $draft->photo = $this->persist(new DummyComponent());
        $draft->garnish = $this->persist(new DummyComponent());

        self::assertSame($this->sorted([[$draft, $published, $draft->photo], [$draft, $published, $draft->garnish]]), $this->findAll());
    }

    public function test_a_held_draft_counts_as_its_published_component(): void
    {
        $published = $this->persist(new DummyPublishableComponent());
        $draft = $this->persist((new DummyPublishableComponent())->setPublishedResource($published));
        $dish = $this->persist(new DummyComponentWithRelations());
        $dish->photos->add($draft);

        self::assertSame($this->sorted([[$dish, null, $published]]), $this->findAll());
        self::assertSame([[$this->id($published), DummyComponentWithRelations::class, $this->id($dish), 'photos']], $this->findUsesOf($published));
    }

    public function test_the_uses_of_a_component_name_each_holder_by_its_own_class_and_the_property(): void
    {
        $image = $this->persist(new DummyComponent());
        $link = $this->persist(new DummyComponentWithRelated());
        $link->related = $image;
        $dish = $this->persist(new DummyComponentWithRelations());
        $dish->photos->add($image);
        $special = $this->persist(new DummyComponentWithInheritedRelations());
        $special->photo = $image;
        $special->garnish = $image;
        $other = $this->persist(new DummyComponentWithRelations());
        $other->photo = $this->persist(new DummyComponent());

        $expected = [
            [$this->id($image), DummyComponentWithRelated::class, $this->id($link), 'related'],
            [$this->id($image), DummyComponentWithRelations::class, $this->id($dish), 'photos'],
            [$this->id($image), DummyComponentWithInheritedRelations::class, $this->id($special), 'photo'],
            [$this->id($image), DummyComponentWithInheritedRelations::class, $this->id($special), 'garnish'],
        ];
        sort($expected);
        self::assertSame($expected, $this->findUsesOf($image));
    }

    public function test_a_holder_and_its_draft_are_one_use_named_by_the_published_component(): void
    {
        $image = $this->persist(new DummyComponent());
        $published = $this->persist(new DummyComponentWithRelations());
        $published->photo = $image;
        $draft = $this->draftOf($published);
        $draft->photo = $image;

        self::assertSame([[$this->id($image), DummyComponentWithRelations::class, $this->id($published), 'photo']], $this->findUsesOf($image));
    }

    public function test_a_component_held_by_itself_or_by_its_own_draft_is_not_used_by_it(): void
    {
        $published = $this->persist(new DummyComponentWithRelations());
        $published->photos->add($published);
        $this->draftOf($published)->photo = $published;

        self::assertSame([], $this->findUsesOf($published));
    }

    public function test_only_the_relations_that_can_hold_the_component_are_queried(): void
    {
        $component = $this->persist(new DummyComponent());
        $dish = $this->persist(new DummyComponentWithRelations());
        $this->entityManager->flush();

        $this->queryLogger->queries = [];
        $this->componentRelations->findUsesOf($component);
        self::assertCount(4, $this->queryLogger->queries);

        $this->queryLogger->queries = [];
        $this->componentRelations->findUsesOf($dish);
        self::assertCount(5, $this->queryLogger->queries);
    }

    #[DataProvider('componentsWithNoRow')]
    public function test_a_component_with_no_row_has_no_uses_and_runs_no_query(ComponentInterface $component): void
    {
        $this->queryLogger->queries = [];

        self::assertSame([], $this->componentRelations->findUsesOf($component));
        self::assertSame([], $this->queryLogger->queries);
    }

    /**
     * @return iterable<string, array{ComponentInterface}>
     */
    public static function componentsWithNoRow(): iterable
    {
        yield 'a component that is not persisted' => [new DummyComponent()];
        yield 'a component that is not an entity' => [new class implements ComponentInterface {}];
    }

    public function test_the_published_associations_related_to_a_class_are_its_own_its_parents_and_its_subclasses(): void
    {
        self::assertSame([DummyComponentWithRelations::class => 'publishedResource'], $this->componentRelations->publishedAssociations(DummyComponentWithRelations::class));
        self::assertSame([DummyComponentWithRelations::class => 'publishedResource'], $this->componentRelations->publishedAssociations(DummyComponentWithInheritedRelations::class));
        self::assertSame([], $this->componentRelations->publishedAssociations(DummyComponent::class));
        $all = $this->componentRelations->publishedAssociations();
        self::assertSame('customPublishedResource', $all[DummyPublishableCustomComponent::class]);
        self::assertSame('publishedResource', $all[DummyPublishableComponent::class]);
        self::assertArrayNotHasKey(DummyComponentWithInheritedRelations::class, $all);
    }

    public function test_holders_and_held_components_are_found_for_several_components_with_a_draft_counting_as_its_published_component(): void
    {
        $image = $this->persist(new DummyComponent());
        $published = $this->persist(new DummyPublishableComponent());
        $draft = $this->persist((new DummyPublishableComponent())->setPublishedResource($published));
        $dish = $this->persist(new DummyComponentWithRelations());
        $dish->photos->add($draft);
        $special = $this->persist(new DummyComponentWithInheritedRelations());
        $this->draftOf($special)->photo = $image;
        $this->entityManager->flush();

        self::assertEqualsCanonicalizing(
            [$this->id($dish) => DummyComponentWithRelations::class, $this->id($special) => DummyComponentWithInheritedRelations::class],
            $this->componentRelations->findHolders([$this->id($image) => DummyComponent::class, $this->id($published) => DummyPublishableComponent::class]),
        );
        self::assertEqualsCanonicalizing(
            [$this->id($published) => DummyPublishableComponent::class, $this->id($image) => DummyComponent::class],
            $this->componentRelations->findHeld([$this->id($dish) => DummyComponentWithRelations::class, $this->id($special) => DummyComponentWithInheritedRelations::class]),
        );
        $this->queryLogger->queries = [];
        self::assertSame([], $this->componentRelations->findHeld([$this->id($image) => DummyComponent::class]));
        self::assertSame([], $this->componentRelations->findHolders([]));
        self::assertSame([], $this->queryLogger->queries);
    }

    public function test_the_relation_fields_of_a_component_leave_out_its_draft_associations(): void
    {
        self::assertSame([], $this->componentRelations->fieldsOf(new DummyPublishableComponent()));
        self::assertEqualsCanonicalizing(['photo', 'photos', 'main', 'sides', 'garnish'], $this->componentRelations->fieldsOf(new DummyComponentWithInheritedRelations()));
    }

    public function test_the_holder_subqueries_select_every_holder_and_the_published_component_of_a_draft_holder(): void
    {
        $link = $this->persist(new DummyComponentWithRelated());
        $link->related = $this->persist(new DummyComponent());
        $published = $this->persist(new DummyComponentWithInheritedRelations());
        $draft = $this->draftOf($published);
        $draft->garnish = $this->persist(new DummyComponent());
        $this->persist(new DummyComponentWithRelations());
        $this->entityManager->flush();

        $conditions = array_map(static fn (string $subquery): string => \sprintf('c.id IN (%s)', $subquery), $this->componentRelations->holderSubqueries());
        $rows = $this->entityManager->createQuery(\sprintf('SELECT c.id FROM %s c WHERE %s', AbstractComponent::class, implode(' OR ', $conditions)))->getResult();

        $found = array_map(static fn (array $row): string => (string) $row['id'], $rows);
        $expected = [$this->id($link), $this->id($published), $this->id($draft)];
        sort($found);
        sort($expected);
        self::assertSame($expected, $found);
    }

    /**
     * @template T of DummyComponentWithRelations
     *
     * @param T $published
     *
     * @return T
     */
    private function draftOf(DummyComponentWithRelations $published): DummyComponentWithRelations
    {
        $draft = new ($published::class)();
        $draft->setPublishedResource($published);

        return $this->persist($draft);
    }

    private function id(AbstractComponent $component): string
    {
        return (string) $component->getId();
    }

    /**
     * @param list<array{AbstractComponent, ?AbstractComponent, AbstractComponent}> $relations
     *
     * @return list<array{string, ?string, string}>
     */
    private function sorted(array $relations): array
    {
        $ids = array_map(fn (array $relation): array => [$this->id($relation[0]), null === $relation[1] ? null : $this->id($relation[1]), $this->id($relation[2])], $relations);
        sort($ids);

        return $ids;
    }

    /**
     * @return list<array{string, ?string, string}>
     */
    private function findAll(): array
    {
        $this->entityManager->flush();
        $found = array_map(static fn (array $relation): array => [$relation['holder'], $relation['publishedHolder'], $relation['held']], $this->componentRelations->findAll());
        sort($found);

        return $found;
    }

    /**
     * @return list<array{string, class-string, string, string}>
     */
    private function findUsesOf(AbstractComponent $component): array
    {
        $this->entityManager->flush();
        $this->entityManager->clear();
        $reference = $this->entityManager->getReference($component::class, $component->getId());
        self::assertInstanceOf(AbstractComponent::class, $reference);
        $uses = array_map(static fn (array $use): array => [$use['held'], $use['class'], $use['holder']->toString(), $use['property']], $this->componentRelations->findUsesOf($reference));
        sort($uses);

        return $uses;
    }
}
