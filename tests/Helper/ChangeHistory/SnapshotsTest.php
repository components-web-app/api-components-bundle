<?php

/*
 * This file is part of the CWA API Bundle
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Cwa\ApiBundle\Tests\Helper\ChangeHistory;

use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Exception\InvalidArgumentException;
use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\GetCollection;
use ApiPlatform\Metadata\IriConverterInterface;
use ApiPlatform\Metadata\Patch;
use Cwa\ApiBundle\Entity\Core\ComponentGroup;
use Cwa\ApiBundle\Entity\Core\ComponentPosition;
use Cwa\ApiBundle\Entity\Core\Layout;
use Cwa\ApiBundle\Entity\Core\Page;
use Cwa\ApiBundle\Helper\ChangeHistory\Snapshots;
use Cwa\ApiBundle\Tests\Functional\TestBundle\Entity\DummyHtmlContent;
use Cwa\ApiBundle\Tests\Functional\TestBundle\Entity\DummyImageComponent;
use Cwa\ApiBundle\Tests\Functional\TestBundle\Entity\DummyPublishableComponent;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Ramsey\Uuid\Uuid;
use Symfony\Component\Uid\Ulid;

final class SnapshotsTest extends TestCase
{
    use ChangeHistoryDatabaseTrait;

    protected function setUp(): void
    {
        $this->setUpChangeHistoryDatabase();
    }

    public function test_a_component_records_the_fields_an_admin_reads_and_writes_without_its_bookkeeping(): void
    {
        self::assertSame(['fields' => ['uiComponent', 'uiClassNames', 'html'], 'relations' => [], 'files' => [], 'secured' => []], $this->recordedFields()->of(DummyHtmlContent::class));
        self::assertSame(['fields' => ['uiComponent', 'uiClassNames', 'reference'], 'relations' => [], 'files' => [], 'secured' => []], $this->recordedFields()->of(DummyPublishableComponent::class));
    }

    public function test_a_timestamped_resource_never_records_its_timestamps(): void
    {
        $recorded = $this->recordedFields()->of(Page::class);

        self::assertContains('title', $recorded['fields']);
        self::assertSame([], array_intersect(['createdAt', 'modifiedAt'], $recorded['fields']));
    }

    public function test_a_position_records_its_group_and_component_but_not_its_id_or_the_sort_value_the_server_chooses(): void
    {
        $recorded = $this->recordedFields()->of(ComponentPosition::class);

        self::assertNotContains('id', $recorded['fields']);
        self::assertNotContains('sortValue', $recorded['fields']);
        self::assertSame(['componentGroup', 'component'], array_values(array_intersect(['componentGroup', 'component'], $recorded['relations'])));
    }

    public function test_a_field_with_its_own_security_is_recorded_with_each_of_its_expressions(): void
    {
        $secured = ['html' => ['security' => "is_granted('ROLE_READER')", 'securityPostDenormalize' => "is_granted('ROLE_WRITER')"], 'uiClassNames' => ['securityPostDenormalize' => "is_granted('ROLE_WRITER')"], 'uiComponent' => ['security' => "is_granted('ROLE_READER')", 'securityPostDenormalize' => "is_granted('ROLE_READER')"]];

        self::assertSame(['fields' => ['uiComponent', 'uiClassNames', 'html'], 'relations' => [], 'files' => [], 'secured' => [
            'uiComponent' => ["is_granted('ROLE_READER')"],
            'uiClassNames' => ["is_granted('ROLE_WRITER')"],
            'html' => ["is_granted('ROLE_READER')", "is_granted('ROLE_WRITER')"],
        ]], $this->recordedFields([], $secured)->of(DummyHtmlContent::class));
    }

    public function test_an_upload_field_is_recorded_under_its_own_name_with_its_security_and_never_as_its_storage_field(): void
    {
        $secured = ['file' => ['security' => "is_granted('ROLE_READER')"]];

        self::assertSame(['fields' => ['uiComponent', 'uiClassNames', 'caption'], 'relations' => [], 'files' => ['file' => 'filename'], 'secured' => ['file' => ["is_granted('ROLE_READER')"]]], $this->recordedFields([], $secured)->of(DummyImageComponent::class));
        self::assertSame(['uiComponent', 'uiClassNames', 'caption', 'file'], $this->snapshots()->properties(DummyImageComponent::class));
        self::assertSame(['file' => 'filename'], $this->snapshots()->files(DummyImageComponent::class));
    }

    public function test_the_snapshot_of_an_upload_field_is_its_stored_path_and_no_label_comes_from_it(): void
    {
        $component = new DummyImageComponent();
        $component->setFilename('images/now.png');

        self::assertSame(['uiComponent' => null, 'uiClassNames' => null, 'caption' => null, 'file' => 'images/now.png'], $this->snapshots()->of($component));
        self::assertSame(['file' => 'images/before.png'], $this->snapshots()->of($component, ['file' => 'images/before.png'], ['file']));
        self::assertSame(['caption' => null], $this->snapshots()->of($component, null, ['caption']));
        self::assertNull($this->snapshots()->label($component));
    }

    public function test_only_fields_in_both_the_read_and_the_write_groups_of_an_admin_are_recorded(): void
    {
        $resource = new ApiResource(operations: [
            new GetCollection(normalizationContext: ['groups' => ['Layout:list']]),
            new Get(normalizationContext: ['groups' => ['Layout:read']]),
            new Patch(denormalizationContext: ['groups' => ['Layout:write']]),
        ]);

        self::assertSame(['fields' => ['reference', 'uiComponent', 'uiClassNames'], 'relations' => [], 'files' => [], 'secured' => []], $this->recordedFields([$resource])->of(Layout::class));
        self::assertSame(['fields' => [], 'relations' => [], 'files' => [], 'secured' => []], $this->recordedFields([new ApiResource(operations: [new Get(normalizationContext: ['groups' => ['Other:read']])])])->of(Layout::class));
    }

    public function test_a_class_the_entity_manager_does_not_know_records_nothing(): void
    {
        self::assertSame(['fields' => [], 'relations' => [], 'files' => [], 'secured' => []], $this->recordedFields()->of(\stdClass::class));
    }

    public function test_a_snapshot_holds_the_values_and_the_iris_of_related_resources(): void
    {
        $layout = new Layout();
        $layout->reference = 'main';
        $page = new Page();
        $page->reference = 'home';
        $page->setTitle('Home');
        $page->layout = $layout;
        $page->uiComponent = 'CwaPagePrimary';
        $this->entityManager->persist($layout);

        $snapshot = $this->snapshots()->of($page);

        self::assertSame('Home', $snapshot['title']);
        self::assertSame('/layout/' . $layout->getId(), $snapshot['layout']);
        self::assertSame(['title' => 'Before', 'layout' => null], $this->snapshots()->of($page, ['title' => 'Before', 'layout' => null], ['title', 'layout']));
        self::assertSame([], $this->snapshots()->of(new \stdClass()));
        self::assertContains('layout', $this->snapshots()->properties(Page::class));
    }

    public function test_the_label_of_a_reference_not_loaded_yet_is_read_from_its_row(): void
    {
        $layout = new Layout();
        $layout->reference = 'main';
        $page = new Page();
        $page->reference = 'home';
        $page->setTitle('Home');
        $page->layout = $layout;
        $page->uiComponent = 'CwaPagePrimary';
        $page->isTemplate = false;
        foreach ([$layout, $page] as $entity) {
            $entity->setCreatedAt(new \DateTimeImmutable())->setModifiedAt(new \DateTime());
            $this->entityManager->persist($entity);
        }
        $this->entityManager->flush();
        $this->entityManager->clear();

        $reference = $this->entityManager->getReference(Page::class, $page->getId());

        self::assertSame('Home', $this->snapshots()->label($reference));
    }

    public function test_a_component_with_no_name_is_labelled_with_the_start_of_its_text(): void
    {
        $component = new DummyHtmlContent();
        $component->html = '<h2>Opening hours</h2><p>Every day</p>';

        self::assertSame('Opening hours Every day', $this->snapshots()->label($component));
        self::assertSame('Closed', $this->snapshots()->label($component, ['html' => '<p>Closed</p>']));
        self::assertSame(['html'], $this->snapshots()->labelFields(DummyHtmlContent::class));
        $component->html = '<p></p>';
        self::assertNull($this->snapshots()->label($component));
    }

    public function test_a_name_comes_before_text_and_is_not_shortened_to_an_excerpt(): void
    {
        self::assertSame(str_repeat('n', 255), Snapshots::firstLabel(['title' => ' ', 'name' => str_repeat('n', 300), 'html' => '<p>Text</p>']));
        self::assertSame('Text', Snapshots::firstLabel(['title' => null, 'link' => '/about', 'html' => '<p>Text</p>']));
        self::assertNull(Snapshots::firstLabel([]));
    }

    public function test_a_group_or_a_position_has_no_label_so_the_module_names_it_by_type(): void
    {
        $group = new ComponentGroup();
        $group->reference = 'primary_/_api/_/pages/1';
        $position = new ComponentPosition();
        $position->componentGroup = $group;

        self::assertSame([null, null], [$this->snapshots()->label($group), $this->snapshots()->label($position)]);
    }

    public function test_a_resource_with_no_iri_is_recorded_as_null(): void
    {
        $iriConverter = $this->createStub(IriConverterInterface::class);
        $iriConverter->method('getIriFromResource')->willReturnCallback(static fn (object $resource): ?string => $resource instanceof ComponentGroup ? throw new InvalidArgumentException() : '/.well-known/genid/1');
        $snapshots = new Snapshots($this->registry, $iriConverter, $this->recordedFields());

        self::assertSame([null, null], [$snapshots->iri(new ComponentGroup()), $snapshots->iri(new Layout())]);
    }

    /**
     * @return iterable<string, array{mixed, mixed}>
     */
    public static function values(): iterable
    {
        yield 'a date in UTC' => [new \DateTimeImmutable('2026-12-01 13:00:00', new \DateTimeZone('Europe/Paris')), '2026-12-01T12:00:00+00:00'];
        yield 'a mutable date' => [new \DateTime('2026-12-01 12:00:00', new \DateTimeZone('UTC')), '2026-12-01T12:00:00+00:00'];
        yield 'a uuid' => [Uuid::fromString('6f9a4b8e-2c1d-4e5f-8a9b-0c1d2e3f4a5b'), '6f9a4b8e-2c1d-4e5f-8a9b-0c1d2e3f4a5b'];
        yield 'a ulid' => [Ulid::fromString('01HZY7N1S4M7K3P0Q2R5T8V9WX'), '01HZY7N1S4M7K3P0Q2R5T8V9WX'];
        yield 'an enum' => [SnapshotSuit::Hearts, 'H'];
        yield 'another object' => [new \stdClass(), null];
        yield 'a string at the limit' => [str_repeat('a', Snapshots::MAX_FIELD_BYTES), str_repeat('a', Snapshots::MAX_FIELD_BYTES)];
        yield 'a string over the limit' => [str_repeat('a', Snapshots::MAX_FIELD_BYTES + 1), [Snapshots::OMITTED => ['bytes' => Snapshots::MAX_FIELD_BYTES + 1, 'sha256' => hash('sha256', str_repeat('a', Snapshots::MAX_FIELD_BYTES + 1))]]];
        yield 'a list over the limit' => [[str_repeat('a', Snapshots::MAX_FIELD_BYTES)], [Snapshots::OMITTED => ['bytes' => Snapshots::MAX_FIELD_BYTES + 4, 'sha256' => hash('sha256', '["' . str_repeat('a', Snapshots::MAX_FIELD_BYTES) . '"]')]]];
        yield 'a list' => [['a', 1.0], ['a', 1.0]];
        yield 'null' => [null, null];
    }

    #[DataProvider('values')]
    public function test_a_value_is_kept_as_it_can_be_written_back(mixed $value, mixed $expected): void
    {
        self::assertSame($expected, Snapshots::value($value));
    }

    public function test_values_are_compared_whatever_the_order_of_their_keys(): void
    {
        self::assertTrue(Snapshots::same(['a' => 1, 'b' => ['d' => 1, 'c' => 2]], ['b' => ['c' => 2, 'd' => 1], 'a' => 1]));
        self::assertFalse(Snapshots::same(['a', 'b'], ['b', 'a']));
        self::assertFalse(Snapshots::same(['a' => 1], ['a' => '1']));
        self::assertTrue(Snapshots::same(null, null));
    }

    public function test_only_a_value_that_is_exactly_an_omission_counts_as_one(): void
    {
        $omitted = [Snapshots::OMITTED => ['bytes' => 1, 'sha256' => 'x']];

        self::assertTrue(Snapshots::isOmitted($omitted));
        self::assertFalse(Snapshots::isOmitted($omitted + ['other' => 1]));
        self::assertFalse(Snapshots::isOmitted('@omitted'));
        self::assertTrue(Snapshots::hasOmitted(['a' => 1, 'b' => $omitted]));
        self::assertFalse(Snapshots::hasOmitted(['a' => 1]));
        self::assertFalse(Snapshots::hasOmitted(null));
    }
}
