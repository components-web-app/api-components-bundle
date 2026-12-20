<?php

/*
 * This file is part of the CWA API Bundle
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Cwa\ApiBundle\Tests\Metadata\Factory;

use ApiPlatform\Metadata\IriConverterInterface;
use Cwa\ApiBundle\AttributeReader\PublishableAttributeReader;
use Cwa\ApiBundle\DataProvider\PageDataProvider;
use Cwa\ApiBundle\Entity\Core\AbstractComponent;
use Cwa\ApiBundle\Entity\Core\ComponentGroup;
use Cwa\ApiBundle\Entity\Core\ComponentPosition;
use Cwa\ApiBundle\Entity\Core\Page;
use Cwa\ApiBundle\Helper\ComponentUsage\ComponentRelations;
use Cwa\ApiBundle\Helper\ComponentUsage\ComponentUsageLocator;
use Cwa\ApiBundle\Metadata\Factory\ComponentUsageMetadataFactory;
use Cwa\ApiBundle\Metadata\PageDataComponentMetadata;
use Cwa\ApiBundle\Repository\Core\ComponentPositionRepository;
use Cwa\ApiBundle\Tests\Functional\TestBundle\Entity\DummyComponent;
use Cwa\ApiBundle\Tests\Functional\TestBundle\Entity\DummyComponentWithRelations;
use Cwa\ApiBundle\Tests\Functional\TestBundle\Entity\PageDataWithComponent;
use Cwa\ApiBundle\Tests\Helper\Publishable\PublishableDatabaseTrait;
use Doctrine\Common\Collections\ArrayCollection;
use PHPUnit\Framework\TestCase;

final class ComponentUsageMetadataFactoryTest extends TestCase
{
    use PublishableDatabaseTrait;

    protected function setUp(): void
    {
        $this->setUpPublishableDatabase();
    }

    public function test_a_component_that_is_not_publishable_counts_its_own_positions(): void
    {
        $component = new DummyComponent();
        $this->entityManager->persist($component);
        $this->place($component, 2);

        $usage = $this->factory()->create($component);

        self::assertSame(2, $usage->getPositionCount());
        self::assertSame(0, $usage->getPageDataCount());
        self::assertSame(2, $usage->getTotal());
    }

    public function test_a_binned_position_counts_for_a_delete_and_is_not_shown_as_a_use(): void
    {
        $component = new DummyComponent();
        $this->entityManager->persist($component);
        $this->place($component, 2);
        $this->entityManager->getRepository(ComponentPosition::class)->findAll()[0]->bin(new \DateTimeImmutable());
        $this->entityManager->flush();

        self::assertSame(2, $this->factory()->create($component)->getPositionCount());
        $usage = $this->factory()->createWithLocations($component);
        self::assertSame([1, 1], [$usage->getPositionCount(), \count($usage->getLocations() ?? [])]);
    }

    public function test_a_draft_that_is_not_active_counts_the_positions_of_its_published_component(): void
    {
        [$published, $draft] = $this->persistPublishedWithDraft(new \DateTime('-1 day'), null);
        $this->place($published, 1);

        self::assertSame(1, $this->factory()->create($draft)->getPositionCount());
        self::assertSame(1, $this->factory()->create($published)->getPositionCount());
    }

    public function test_a_component_whose_publication_date_has_passed_counts_its_own_positions_even_while_it_still_holds_a_published_component(): void
    {
        [$published, $due] = $this->persistPublishedWithDraft(new \DateTime('-2 days'), new \DateTime('-1 day'));
        $this->place($published, 1);

        self::assertSame(0, $this->factory()->create($due)->getPositionCount());
    }

    public function test_a_component_whose_publication_date_is_in_the_future_counts_the_positions_of_its_published_component(): void
    {
        [$published, $scheduled] = $this->persistPublishedWithDraft(new \DateTime('-1 day'), new \DateTime('+1 day'));
        $this->place($published, 1);

        self::assertSame(1, $this->factory()->create($scheduled)->getPositionCount());
    }

    public function test_each_page_data_property_holding_the_component_is_counted(): void
    {
        $component = new DummyComponent();
        $holding = new PageDataWithComponent();
        $holding->component = $component;
        $other = new PageDataWithComponent();
        $other->component = new DummyComponent();
        $pageDataProvider = $this->createStub(PageDataProvider::class);
        $pageDataProvider->method('findPageDataComponentMetadata')->willReturn([
            new PageDataComponentMetadata([$holding, $other], new ArrayCollection(['component', 'publishableComponent'])),
            new PageDataComponentMetadata([$holding], new ArrayCollection(['component'])),
        ]);
        $this->entityManager->persist($component);
        $this->entityManager->flush();

        $usage = $this->factory($pageDataProvider)->create($component);

        self::assertSame(0, $usage->getPositionCount());
        self::assertSame(2, $usage->getPageDataCount());
    }

    public function test_each_component_holding_the_component_is_counted_and_located(): void
    {
        $component = new DummyComponent();
        $this->entityManager->persist($component);
        $this->place($component, 1);
        foreach ([1, 2] as $ignored) {
            $holder = new DummyComponentWithRelations();
            $holder->photo = $component;
            $this->entityManager->persist($holder);
        }
        $this->entityManager->flush();

        $counts = $this->factory()->create($component);
        $located = $this->factory()->createWithLocations($component);

        self::assertSame([1, 0, 2, 3], [$counts->getPositionCount(), $counts->getPageDataCount(), $counts->getComponentCount(), $counts->getTotal()]);
        self::assertSame([1, 0, 2, 3], [$located->getPositionCount(), $located->getPageDataCount(), $located->getComponentCount(), $located->getTotal()]);
        self::assertCount(3, $located->getLocations() ?? []);
    }

    public function test_the_counts_alone_carry_no_locations(): void
    {
        $component = new DummyComponent();
        $this->entityManager->persist($component);
        $this->place($component, 1);

        self::assertNull($this->factory()->create($component)->getLocations());
    }

    public function test_the_locations_list_one_entry_per_counted_position_and_page_data_property(): void
    {
        $component = new DummyComponent();
        $page = new Page();
        $page->reference = 'template';
        $page->isTemplate = true;
        $page->setTitle('Template');
        $page->setCreatedAt(new \DateTimeImmutable())->setModifiedAt(new \DateTime());
        $page->addComponentGroup($group = $this->group());
        $holding = new PageDataWithComponent();
        $holding->page = $page;
        $holding->setTitle('Holding');
        $holding->component = $component;
        $holding->setCreatedAt(new \DateTimeImmutable())->setModifiedAt(new \DateTime());
        $this->entityManager->persist($component);
        $this->entityManager->persist($page);
        $this->entityManager->persist($holding);
        $position = $this->position($group, $component, 0);
        $pageDataProvider = $this->createStub(PageDataProvider::class);
        $pageDataProvider->method('findPageDataComponentMetadata')->willReturn([
            new PageDataComponentMetadata([$holding], new ArrayCollection(['component'])),
        ]);
        $this->entityManager->flush();

        $usage = $this->factory($pageDataProvider)->createWithLocations($component);

        $holdingOn = ['iri' => self::iri($holding), 'title' => 'Holding', 'routePath' => null];
        self::assertSame(1, $usage->getPositionCount());
        self::assertSame(1, $usage->getPageDataCount());
        self::assertSame([
            [
                'componentPosition' => self::iri($position),
                'pageDataProperty' => null,
                'pageData' => null,
                'component' => null,
                'property' => null,
                'layout' => null,
                'renderedOn' => [$holdingOn, ['iri' => self::iri($page), 'title' => 'Template', 'routePath' => null]],
                'renderedOnCount' => 2,
            ],
            [
                'componentPosition' => null,
                'pageDataProperty' => null,
                'pageData' => self::iri($holding),
                'component' => null,
                'property' => 'component',
                'layout' => null,
                'renderedOn' => [$holdingOn],
                'renderedOnCount' => 1,
            ],
        ], $usage->getLocations());
    }

    public function test_the_locations_of_a_draft_are_those_of_its_published_component(): void
    {
        [$published, $draft] = $this->persistPublishedWithDraft(new \DateTime('-1 day'), null);
        $this->place($published, 1);

        $locations = $this->factory()->createWithLocations($draft)->getLocations() ?? [];

        self::assertCount(1, $locations);
        self::assertSame(1, $this->factory()->createWithLocations($draft)->getPositionCount());
    }

    private static function iri(object $resource): string
    {
        return \sprintf('/%s/%s', $resource::class, $resource->getId());
    }

    private function group(): ComponentGroup
    {
        $group = new ComponentGroup();
        $group->reference = 'group-' . bin2hex(random_bytes(4));
        $group->location = 'group';
        $group->setCreatedAt(new \DateTimeImmutable())->setModifiedAt(new \DateTime());
        $this->entityManager->persist($group);

        return $group;
    }

    private function position(ComponentGroup $group, AbstractComponent $component, int $sortValue): ComponentPosition
    {
        $position = new ComponentPosition();
        $position->componentGroup = $group;
        $position->component = $component;
        $position->sortValue = $sortValue;
        $position->setCreatedAt(new \DateTimeImmutable())->setModifiedAt(new \DateTime());
        $this->entityManager->persist($position);

        return $position;
    }

    private function place(AbstractComponent $component, int $times): void
    {
        $group = new ComponentGroup();
        $group->reference = 'group';
        $group->location = 'group';
        $group->setCreatedAt(new \DateTimeImmutable())->setModifiedAt(new \DateTime());
        $this->entityManager->persist($group);
        for ($i = 0; $i < $times; ++$i) {
            $position = new ComponentPosition();
            $position->componentGroup = $group;
            $position->component = $component;
            $position->sortValue = $i;
            $position->setCreatedAt(new \DateTimeImmutable())->setModifiedAt(new \DateTime());
            $this->entityManager->persist($position);
        }
        $this->entityManager->flush();
    }

    private function factory(?PageDataProvider $pageDataProvider = null): ComponentUsageMetadataFactory
    {
        if (null === $pageDataProvider) {
            $pageDataProvider = $this->createStub(PageDataProvider::class);
            $pageDataProvider->method('findPageDataComponentMetadata')->willReturn([]);
        }

        $iriConverter = $this->createStub(IriConverterInterface::class);
        $iriConverter->method('getIriFromResource')->willReturnCallback(static fn (object $resource): string => self::iri($resource));

        $componentRelations = new ComponentRelations($this->registry, new PublishableAttributeReader($this->registry));

        return new ComponentUsageMetadataFactory(
            new ComponentPositionRepository($this->registry),
            $pageDataProvider,
            $this->publishableStatusChecker,
            $this->registry,
            new ComponentUsageLocator($this->registry, $componentRelations, $iriConverter),
            $componentRelations,
        );
    }
}
