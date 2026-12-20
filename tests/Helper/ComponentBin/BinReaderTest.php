<?php

/*
 * This file is part of the CWA API Bundle
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Cwa\ApiBundle\Tests\Helper\ComponentBin;

use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Resource\Factory\ResourceMetadataCollectionFactoryInterface;
use ApiPlatform\Metadata\Resource\ResourceMetadataCollection;
use Cwa\ApiBundle\Entity\Core\AbstractComponent;
use Cwa\ApiBundle\Entity\Core\ComponentGroup;
use Cwa\ApiBundle\Entity\Core\ComponentPosition;
use Cwa\ApiBundle\Entity\Core\Layout;
use Cwa\ApiBundle\Entity\Core\Page;
use Cwa\ApiBundle\Helper\ChangeHistory\ChangeAuthors;
use Cwa\ApiBundle\Helper\ChangeHistory\ChangeHistoryRecorder;
use Cwa\ApiBundle\Helper\ComponentBin\BinReader;
use Cwa\ApiBundle\Helper\ComponentBin\BinRetention;
use Cwa\ApiBundle\Helper\ComponentUsage\ComponentRelations;
use Cwa\ApiBundle\Helper\ComponentUsage\ComponentUsageLocator;
use Cwa\ApiBundle\Repository\Core\ComponentPositionRepository;
use Cwa\ApiBundle\Tests\Functional\TestBundle\Entity\DummyComponent;
use Cwa\ApiBundle\Tests\Functional\TestBundle\Entity\DummyNavigationLink;
use Cwa\ApiBundle\Tests\Functional\TestBundle\Entity\User;
use Cwa\ApiBundle\Tests\Helper\ChangeHistory\ChangeHistoryDatabaseTrait;
use PHPUnit\Framework\TestCase;

final class BinReaderTest extends TestCase
{
    use ChangeHistoryDatabaseTrait;

    protected function setUp(): void
    {
        $this->setUpChangeHistoryDatabase();
    }

    public function test_the_newest_is_first_and_each_item_is_complete(): void
    {
        $group = $this->group();
        $link = new DummyNavigationLink();
        $link->label = 'About';
        $old = $this->binned($group, new DummyComponent(), '2026-11-01 10:00:00');
        $new = $this->binned($group, $link, '2026-11-02 10:00:00');
        $this->placed($group, new DummyComponent());
        $this->record($new, ChangeHistoryRecorder::BIN, 'first');
        $this->record($new, ChangeHistoryRecorder::BIN, 'last');
        $this->record($new, ChangeHistoryRecorder::UPDATE, 'someone else');
        $this->entityManager->clear();

        $list = $this->reader()->list(1);

        self::assertSame(2, $list['totalItems']);
        self::assertSame([
            [
                'position' => self::iri($new),
                'component' => self::iri($link),
                'componentType' => 'DummyNavigationLinkResource',
                'label' => 'About',
                'deletedBy' => ['@id' => null, 'username' => 'last'],
                'deletedAt' => '2026-11-02T10:00:00+00:00',
                'removedAt' => '2026-11-12T10:00:00+00:00',
                'originalPlaceExists' => true,
                'layout' => null,
                'renderedOn' => [],
                'renderedOnCount' => 0,
            ],
            [
                'position' => self::iri($old),
                'component' => self::iri($old->component),
                'componentType' => 'DummyComponentResource',
                'label' => null,
                'deletedBy' => null,
                'deletedAt' => '2026-11-01T10:00:00+00:00',
                'removedAt' => '2026-11-11T10:00:00+00:00',
                'originalPlaceExists' => true,
                'layout' => null,
                'renderedOn' => [],
                'renderedOnCount' => 0,
            ],
        ], $list['entries']);
    }

    public function test_the_old_place_names_the_page_its_group_is_on(): void
    {
        $layout = new Layout();
        $layout->reference = 'main';
        $layout->uiComponent = 'CwaLayoutMain';
        $page = new Page();
        $page->reference = 'menu';
        $page->uiComponent = 'CwaPageMenu';
        $page->isTemplate = false;
        $page->layout = $layout;
        $page->setTitle('Menu');
        foreach ([$layout, $page] as $entity) {
            $this->entityManager->persist($entity->setCreatedAt(new \DateTimeImmutable())->setModifiedAt(new \DateTime()));
        }
        $group = $this->group();
        $group->addPage($page);
        $this->binned($group, new DummyComponent(), '2026-11-02 10:00:00');
        $this->entityManager->clear();

        [$entry] = $this->reader()->list(1)['entries'];

        self::assertSame([null, [['iri' => self::iri($page), 'title' => 'Menu', 'routePath' => null]], 1], [$entry['layout'], $entry['renderedOn'], $entry['renderedOnCount']]);
    }

    public function test_a_missing_component_or_place_is_null_or_false_and_no_label_is_shown_to_who_may_not_read_drafts(): void
    {
        $link = new DummyNavigationLink();
        $link->label = 'About';
        $position = $this->binned($this->group(), $link, '2026-11-02 10:00:00');

        self::assertNull($this->reader([])->list(1)['entries'][0]['label']);
        self::assertNull($this->reader(withAuthors: false)->list(1)['entries'][0]['deletedBy']);

        $connection = $this->entityManager->getConnection();
        $connection->executeStatement('UPDATE _acb_component_position SET component_id = NULL, deleted_from_id = NULL');
        [$entry] = $this->reader()->list(1)['entries'];
        self::assertSame([self::iri($position), null, null, null, false], [$entry['position'], $entry['component'], $entry['componentType'], $entry['label'], $entry['originalPlaceExists']]);
    }

    public function test_a_page_holds_thirty_and_every_item_is_on_one_page_when_the_dates_are_equal(): void
    {
        $group = $this->group();
        for ($i = 0; $i < 31; ++$i) {
            $this->binned($group, new DummyComponent(), '2026-11-02 10:00:00');
        }

        [$first, $second] = [$this->reader()->list(1), $this->reader()->list(2)];

        self::assertSame([31, 31, 30, 1], [$first['totalItems'], $second['totalItems'], \count($first['entries']), \count($second['entries'])]);
        self::assertCount(31, array_unique([...array_column($first['entries'], 'position'), ...array_column($second['entries'], 'position')]));
        self::assertSame([], $this->reader()->list(3)['entries']);
    }

    /**
     * @param list<string> $roles
     */
    private function reader(array $roles = ['ROLE_CMS_ADMIN'], bool $withAuthors = true): BinReader
    {
        $resources = $this->createStub(ResourceMetadataCollectionFactoryInterface::class);
        $resources->method('create')->willReturnCallback(static fn (string $class): ResourceMetadataCollection => new ResourceMetadataCollection($class, [new ApiResource(shortName: new \ReflectionClass($class)->getShortName() . 'Resource')]));

        return new BinReader(
            $this->registry,
            $this->positions(),
            $this->iriConverter(),
            $resources,
            $relations = new ComponentRelations($this->registry, $this->publishableAttributeReader),
            new ComponentUsageLocator($this->registry, $relations, $this->iriConverter()),
            $this->snapshots(),
            $this->statusChecker($roles),
            new BinRetention(10),
            $withAuthors ? new ChangeAuthors($this->repository(), $this->iriConverter(), User::class) : null,
        );
    }

    private function positions(): ComponentPositionRepository
    {
        $repository = $this->entityManager->getRepository(ComponentPosition::class);
        self::assertInstanceOf(ComponentPositionRepository::class, $repository);

        return $repository;
    }

    private function record(ComponentPosition $position, string $kind, string $username): void
    {
        $this->clock->modify('+1 hour');
        $this->writer()->write([['resourceIri' => self::iri($position), 'resourceClass' => ComponentPosition::class, 'kind' => $kind, 'label' => null, 'before' => [], 'after' => []]], ['userId' => null, 'username' => $username, 'agentId' => null, 'agentName' => null], false);
    }

    private function group(): ComponentGroup
    {
        $group = new ComponentGroup();
        $group->reference = $group->location = 'g';
        $this->entityManager->persist($group->setCreatedAt(new \DateTimeImmutable())->setModifiedAt(new \DateTime()));

        return $group;
    }

    private function binned(ComponentGroup $group, AbstractComponent $component, string $at): ComponentPosition
    {
        $position = $this->placed($group, $component);
        $position->bin(new \DateTimeImmutable($at, new \DateTimeZone('UTC')));
        $this->entityManager->flush();

        return $position;
    }

    private function placed(ComponentGroup $group, AbstractComponent $component): ComponentPosition
    {
        $position = new ComponentPosition();
        $position->component = $component;
        $position->componentGroup = $group;
        $position->sortValue = 0;
        $this->entityManager->persist($component);
        $this->entityManager->persist($position->setCreatedAt(new \DateTimeImmutable())->setModifiedAt(new \DateTime()));
        $this->entityManager->flush();

        return $position;
    }

    private static function iri(object $resource): string
    {
        return '/' . strtolower(new \ReflectionClass($resource)->getShortName()) . '/' . $resource->getId();
    }
}
