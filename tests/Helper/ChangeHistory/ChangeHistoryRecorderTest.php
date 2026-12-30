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

use Cwa\ApiBundle\Entity\Core\ComponentGroup;
use Cwa\ApiBundle\Entity\Core\ComponentPosition;
use Cwa\ApiBundle\Entity\Core\Layout;
use Cwa\ApiBundle\Entity\Core\Page;
use Cwa\ApiBundle\Entity\Core\Route;
use Cwa\ApiBundle\EventListener\Console\FixtureLoadListener;
use Cwa\ApiBundle\Helper\ChangeHistory\ChangeHistoryRecorder;
use Cwa\ApiBundle\Helper\ChangeHistory\ContributorsClaim;
use Cwa\ApiBundle\Helper\ChangeHistory\RequestedDeletions;
use Cwa\ApiBundle\Helper\ChangeHistory\Snapshots;
use Cwa\ApiBundle\Mcp\SignIn\Security\AssistantToken;
use Cwa\ApiBundle\Tests\Functional\TestBundle\Entity\DummyHtmlContent;
use Cwa\ApiBundle\Tests\Functional\TestBundle\Entity\DummyImageComponent;
use Cwa\ApiBundle\Tests\Functional\TestBundle\Entity\DummyPublishableComponent;
use Cwa\ApiBundle\Tests\Functional\TestBundle\Entity\DummyUploadableAndPublishable;
use Cwa\ApiBundle\Tests\Functional\TestBundle\Entity\User;
use Doctrine\ORM\Event\OnFlushEventArgs;
use Doctrine\ORM\Events;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Event\ConsoleCommandEvent;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\NullOutput;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorage;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;

final class ChangeHistoryRecorderTest extends TestCase
{
    use ChangeHistoryDatabaseTrait;

    private ChangeHistoryRecorder $recorder;
    private TokenStorage $tokenStorage;
    private RequestStack $requestStack;
    private RequestedDeletions $requestedDeletions;
    private FixtureLoadListener $fixtureLoad;

    protected function setUp(): void
    {
        $this->setUpChangeHistoryDatabase();
        $this->tokenStorage = new TokenStorage();
        $this->requestStack = new RequestStack();
        $this->requestedDeletions = new RequestedDeletions();
        $this->fixtureLoad = new FixtureLoadListener();
        $this->recorder = new ChangeHistoryRecorder($this->snapshots(), $this->writer(), $this->publishableAttributeReader, $this->tokenStorage, $this->requestStack, $this->requestedDeletions, $this->uploadableFileManager(), $this->fixtureLoad);
        $this->entityManager->getEventManager()->addEventListener([Events::onFlush, Events::postFlush], $this->recorder);
    }

    public function test_a_new_page_is_one_entry_with_its_route_folded_in_and_no_before(): void
    {
        $layout = $this->layout();
        $this->clearEntries();
        $page = new Page();
        $page->reference = 'about';
        $page->isTemplate = false;
        $page->setTitle('About');
        $page->layout = $layout;
        $page->uiComponent = 'CwaPagePrimary';
        $route = new Route();
        $route->setPath('/about')->setName('about')->setPage($page);
        $this->persist($page, $route);

        self::assertCount(1, $this->entries());
        [$entry] = $this->entries();
        self::assertSame(['/page/' . $page->getId(), Page::class, 'create', 'About', null], [$entry['resource_iri'], $entry['resource_class'], $entry['kind'], $entry['label'], $entry['before_data']]);
        self::assertSame(['About', '/layout/' . $layout->getId()], [json_decode($entry['after_data'], true)['title'], json_decode($entry['after_data'], true)['layout']]);
    }

    public function test_a_label_never_comes_from_a_field_whose_security_can_hide_it_and_each_entry_names_its_row(): void
    {
        $events = $this->entityManager->getEventManager();
        $events->removeEventListener([Events::onFlush, Events::postFlush], $this->recorder);
        $events->addEventListener([Events::onFlush, Events::postFlush], new ChangeHistoryRecorder(new Snapshots($this->registry, $this->iriConverter(), $this->recordedFields([], ['name' => 'security'])), $this->writer(), $this->publishableAttributeReader, $this->tokenStorage, $this->requestStack, $this->requestedDeletions, $this->uploadableFileManager(), $this->fixtureLoad));
        $route = new Route();
        $route->setPath('/about')->setName('secret-name');
        $this->persist($route);

        [$entry] = $this->entries();
        self::assertSame(['/about', (string) $route->getId()], [$entry['label'], $entry['resource_id']]);
    }

    public function test_an_edit_records_only_the_changed_fields_before_and_after(): void
    {
        $component = new DummyHtmlContent();
        $this->persist($component);
        $this->clearEntries();
        $component->html = '<p>New</p>';
        $this->entityManager->flush();

        self::assertSame([['update', 'New', '{"html":null}', '{"html":"<p>New<\/p>"}']], $this->summary());
    }

    public function test_an_edit_that_also_replaces_the_positions_records_the_changed_fields(): void
    {
        $component = new DummyHtmlContent();
        $this->persist($component);
        $this->clearEntries();
        $component->html = '<p>New</p>';
        $component->setComponentPositions([]);
        $this->entityManager->flush();

        self::assertSame([['update', 'New', '{"html":null}', '{"html":"<p>New<\/p>"}']], $this->summary());
    }

    public function test_a_write_that_changes_no_recorded_field_is_not_recorded(): void
    {
        $component = new DummyPublishableComponent();
        $this->persist($component);
        $this->clearEntries();
        $this->entityManager->getConnection()->executeStatement('UPDATE _acb_dummy_publishable_component SET reference = ?', ['x']);
        $this->entityManager->flush();

        self::assertSame([], $this->summary());
    }

    public function test_publishing_and_scheduling_are_their_own_kinds(): void
    {
        $published = new DummyPublishableComponent();
        $scheduled = new DummyPublishableComponent();
        $this->persist($published, $scheduled);
        $this->clearEntries();
        $published->setPublishedAt(new \DateTime('-1 minute'));
        $scheduled->setPublishedAt(new \DateTime('+1 day'));
        $this->entityManager->flush();

        self::assertSame(['publish', 'schedule'], array_column($this->entries(), 'kind'));
        self::assertSame(['[]', '{"publishedAt":null}'], array_column($this->entries(), 'before_data'));
        self::assertSame(['[]', json_encode(['publishedAt' => \DateTimeImmutable::createFromMutable($scheduled->getPublishedAt())->setTimezone(new \DateTimeZone('UTC'))->format(\DATE_ATOM)])], array_column($this->entries(), 'after_data'));
    }

    public function test_a_route_made_live_is_a_publish_scheduled_is_a_schedule_and_hidden_is_an_update(): void
    {
        $routes = [];
        foreach (['/live', '/scheduled', '/hidden'] as $path) {
            $routes[] = $route = new Route();
            $route->setPath($path)->setName(ltrim($path, '/'))->setLiveAt(null);
        }
        $routes[2]->setLiveAt(new \DateTimeImmutable('-1 day'));
        $this->persist(...$routes);
        $this->clearEntries();
        $routes[0]->setLiveAt(new \DateTimeImmutable('-1 minute'));
        $routes[1]->setLiveAt(new \DateTimeImmutable('+1 day'));
        $routes[2]->setLiveAt(null);
        $this->entityManager->flush();

        self::assertSame(['publish', 'schedule', 'update'], array_column($this->entries(), 'kind'));
        self::assertSame(['live', 'scheduled', 'hidden'], array_column($this->entries(), 'label'));
        self::assertSame([[null, true], [null, true], [true, null]], array_map(static fn (array $entry): array => [json_decode($entry['before_data'], true)['liveAt'] ? true : null, json_decode($entry['after_data'], true)['liveAt'] ? true : null], $this->entries()));
    }

    public function test_a_route_whose_live_until_brings_it_back_is_a_publish_and_any_other_live_until_change_or_a_live_at_on_an_ended_route_is_an_update(): void
    {
        $routes = [];
        foreach (['/ended' => null, '/back' => '-1 hour', '/extended' => '-1 hour', '/ending' => null, '/still-ended' => '-1 hour', '/scheduled' => null] as $path => $liveUntil) {
            $routes[] = $route = new Route();
            $route->setPath($path)->setName(ltrim($path, '/'))->setLiveAt(new \DateTimeImmutable('-1 day'))->setLiveUntil(null === $liveUntil ? null : new \DateTimeImmutable($liveUntil));
        }
        $this->persist(...$routes);
        $this->clearEntries();
        $routes[0]->setLiveUntil(new \DateTimeImmutable('-1 minute'));
        $routes[1]->setLiveUntil(null);
        $routes[2]->setLiveUntil(new \DateTimeImmutable('+1 day'));
        $routes[3]->setLiveUntil(new \DateTimeImmutable('+1 day'));
        $routes[4]->setLiveAt(new \DateTimeImmutable('-2 days'));
        $routes[5]->setLiveAt(new \DateTimeImmutable('+1 day'))->setLiveUntil(new \DateTimeImmutable('+2 days'));
        $this->entityManager->flush();

        self::assertSame([
            ['ended', 'update'],
            ['back', 'publish'],
            ['extended', 'publish'],
            ['ending', 'update'],
            ['still-ended', 'update'],
            ['scheduled', 'schedule'],
        ], array_map(static fn (array $entry): array => [$entry['label'], $entry['kind']], $this->entries()));
        self::assertSame([['liveUntil'], ['liveUntil'], ['liveUntil'], ['liveUntil'], ['liveAt'], ['liveAt', 'liveUntil']], array_map(static fn (array $entry): array => array_keys(json_decode($entry['after_data'], true)), $this->entries()));
    }

    public function test_a_new_draft_of_a_published_component_is_an_edit_of_the_published_component(): void
    {
        $published = new DummyPublishableComponent();
        $published->reference = 'live';
        $published->setPublishedAt(new \DateTime('-1 day'));
        $this->persist($published);
        $this->clearEntries();
        $draft = new DummyPublishableComponent();
        $draft->reference = 'draft';
        $draft->setPublishedResource($published);
        $this->persist($draft);

        self::assertSame([['update', 'live', '{"reference":"live"}', '{"reference":"draft"}']], $this->summary('/dummypublishablecomponent/' . $published->getId()));
    }

    public function test_a_new_draft_starts_its_own_entry_and_edits_to_it_merge_into_that_entry(): void
    {
        $published = new DummyPublishableComponent();
        $published->reference = 'live';
        $published->setPublishedAt(new \DateTime('-1 day'));
        $this->persist($published);
        $this->clearEntries();
        $first = new DummyPublishableComponent();
        $first->reference = 'one';
        $first->setPublishedResource($published);
        $this->persist($first);
        $first->reference = 'two';
        $this->entityManager->flush();
        $this->entityManager->createQuery(\sprintf('DELETE FROM %s c WHERE c.id = :id', DummyPublishableComponent::class))->setParameter('id', $first->getId())->execute();
        $this->entityManager->clear();
        $published = $this->entityManager->find(DummyPublishableComponent::class, $published->getId());
        $second = new DummyPublishableComponent();
        $second->reference = 'three';
        $second->setPublishedResource($published);
        $this->persist($second);
        $second->reference = 'four';
        $this->entityManager->flush();

        self::assertSame([['{"reference":"two"}', 2], ['{"reference":"four"}', 2]], array_map(static fn (array $row): array => [$row['after_data'], (int) $row['change_count']], $this->entries('/dummypublishablecomponent/' . $published->getId())));
    }

    public function test_a_written_file_is_recorded_under_its_upload_field_and_a_moved_path_is_not(): void
    {
        $component = new DummyImageComponent();
        $component->setFilename('images/first.png');
        $this->persist($component);
        self::assertSame('images/first.png', json_decode($this->entries()[0]['after_data'], true)['file']);
        $this->clearEntries();

        $component->setFilename('images/copied.png');
        $this->entityManager->flush();
        self::assertSame([], $this->summary());

        $this->writtenUploadFields = [[$component, 'filename']];
        $component->caption = 'Caption';
        $this->entityManager->flush();
        $component->setFilename('images/second.png');
        $this->entityManager->flush();

        self::assertSame([['update', null, ['caption' => null, 'file' => 'images/copied.png'], ['caption' => 'Caption', 'file' => 'images/second.png']]], $this->decodedSummary());
    }

    public function test_a_new_draft_records_a_file_written_to_it_but_not_the_copy_of_the_published_file(): void
    {
        $iris = [];
        foreach ([false, true] as $isWritten) {
            $published = new DummyUploadableAndPublishable();
            $published->setFilename('components/live.png');
            $published->setPublishedAt(new \DateTime('-1 day'));
            $this->persist($published);
            $draft = new DummyUploadableAndPublishable();
            $draft->uiComponent = 'Changed';
            $draft->setFilename('components/draft.png');
            $draft->setPublishedResource($published);
            $this->writtenUploadFields = $isWritten ? [[$draft, 'filename']] : [];
            $this->clearEntries();
            $this->persist($draft);
            $iris[] = $this->decodedSummary('/dummyuploadableandpublishable/' . $published->getId());
        }

        self::assertSame([
            [['update', null, ['uiComponent' => null], ['uiComponent' => 'Changed']]],
            [['update', null, ['uiComponent' => null, 'file' => 'components/live.png'], ['uiComponent' => 'Changed', 'file' => 'components/draft.png']]],
        ], $iris);
    }

    public function test_a_reorder_is_one_entry_on_the_group_and_a_move_is_one_on_the_position(): void
    {
        $group = new ComponentGroup();
        $group->reference = 'main';
        $group->location = 'main';
        $other = new ComponentGroup();
        $other->reference = 'other';
        $other->location = 'other';
        [$first, $second] = [$this->position($group, 0), $this->position($group, 1)];
        $this->persist($group, $other, $first->component, $second->component, $first, $second);
        $this->clearEntries();

        [$first->sortValue, $second->sortValue] = [1, 0];
        $this->entityManager->flush();
        $first->componentGroup = $other;
        $this->entityManager->flush();

        self::assertSame([
            ['reorder', null, '{"componentPositions":["\/componentposition\/' . $first->getId() . '","\/componentposition\/' . $second->getId() . '"]}', '{"componentPositions":["\/componentposition\/' . $second->getId() . '","\/componentposition\/' . $first->getId() . '"]}'],
            ['move', null, '{"componentGroup":"\/componentgroup\/' . $group->getId() . '"}', '{"componentGroup":"\/componentgroup\/' . $other->getId() . '"}'],
        ], $this->summary());
    }

    public function test_going_into_the_bin_and_coming_out_of_it_are_not_moves(): void
    {
        $group = new ComponentGroup();
        $group->reference = $group->location = 'main';
        $position = $this->position($group, 0);
        $this->persist($group, $position->component, $position);
        $this->clearEntries();

        $position->bin(new \DateTimeImmutable());
        $this->entityManager->flush();
        $position->takeOutOfBin($group);
        $this->entityManager->flush();

        [$placed, $binned] = ['{"componentGroup":"\/componentgroup\/' . $group->getId() . '"}', '{"componentGroup":null}'];
        self::assertSame([['bin', null, $placed, $binned], ['unbin', null, $binned, $placed]], $this->summary());
    }

    public function test_only_a_delete_that_was_asked_for_is_recorded(): void
    {
        [$asked, $cascaded, $requested] = [$this->layout('asked'), $this->layout('cascaded'), $this->layout('requested')];
        $this->clearEntries();
        $this->requestedDeletions->mark($asked);
        $request = Request::create('/layout', 'DELETE');
        $request->attributes->set('data', $requested);
        $this->requestStack->push($request);
        $this->entityManager->remove($asked);
        $this->entityManager->remove($cascaded);
        $this->entityManager->remove($requested);
        $this->entityManager->flush();

        self::assertSame([['delete', 'asked', null, null], ['delete', 'requested', null, null]], $this->summary());
    }

    public function test_the_entry_names_the_user_and_their_assistant(): void
    {
        $user = new User();
        $user->setUsername('editor')->setEmailAddress('editor@example.com')->setPassword('x');
        $user->setCreatedAt(new \DateTimeImmutable())->setModifiedAt(new \DateTime());
        $this->persist($user);
        $token = new AssistantToken($user, 'mcp', ['ROLE_CMS_ADMIN']);
        $token->setAttribute(AssistantToken::CONNECTION, 'connection-1');
        $token->setAttribute(AssistantToken::CLIENT_NAME, 'Claude');
        $this->tokenStorage->setToken($token);

        $this->layout('by-assistant');
        $this->tokenStorage->setToken(new UsernamePasswordToken(new \Symfony\Component\Security\Core\User\InMemoryUser('memory', null), 'main'));
        $this->layout('by-memory-user');

        self::assertSame([
            [strtolower((string) $user->getId()), 'editor', 'connection-1', 'Claude'],
            [null, 'memory', null, null],
        ], array_map(static fn (array $row): array => [null === $row['user_id'] ? null : strtolower($row['user_id']), $row['username'], $row['agent_id'], $row['agent_name']], $this->entries()));
    }

    public function test_the_entry_holds_the_contributors_the_current_request_was_vouched_for(): void
    {
        $user = new User();
        $user->setUsername('bea')->setEmailAddress('bea@example.com')->setPassword('x');
        $user->setCreatedAt(new \DateTimeImmutable())->setModifiedAt(new \DateTime());
        $this->persist($user);
        $this->requestStack->push(Request::create('/layout', 'POST'));
        $this->layout('unvouched');
        $request = Request::create('/layout', 'POST');
        $request->attributes->set(ContributorsClaim::REQUEST_ATTRIBUTE, [['id' => strtolower((string) $user->getId()), 'username' => 'bea']]);
        $this->requestStack->push($request);
        $this->layout('vouched');
        $empty = Request::create('/layout', 'POST');
        $empty->attributes->set(ContributorsClaim::REQUEST_ATTRIBUTE, []);
        $this->requestStack->push($empty);
        $this->layout('empty');

        self::assertSame([['/layout/' . $this->entityManager->getRepository(Layout::class)->findOneBy(['reference' => 'vouched'])?->getId(), 'bea']], array_map(static fn (array $row): array => [(string) $row['resource_iri'], (string) $row['username']], $this->entityManager->getConnection()->fetchAllAssociative('SELECT e.resource_iri, c.username FROM _acb_change_history_contributor c JOIN _acb_change_history_entry e ON e.id = c.entry_id')));
    }

    public function test_an_edit_recorded_separately_never_merges(): void
    {
        $component = new DummyHtmlContent();
        $this->persist($component);
        $this->clearEntries();
        $component->html = '<p>One</p>';
        $this->entityManager->flush();

        $this->recorder->recordSeparately(function () use ($component): void {
            $component->html = '<p>Two</p>';
            $this->entityManager->flush();
        });
        $component->html = '<p>Three</p>';
        $this->entityManager->flush();

        self::assertSame([1, 2], array_map(static fn (array $row): int => (int) $row['change_count'], $this->entries()));
    }

    public function test_a_restore_is_its_own_entry_naming_the_version_it_restored_and_never_merges(): void
    {
        $component = new DummyHtmlContent();
        $this->persist($component);
        $iri = '/dummyhtmlcontent/' . $component->getId();
        $this->clearEntries();
        $component->html = '<p>One</p>';
        $this->entityManager->flush();
        $version = ['id' => '6f9a4b8e-2c1d-4e5f-8a9b-0c1d2e3f4a5b', 'createdAt' => '2026-12-01T12:00:00+00:00'];

        $this->recorder->recordRestore($component, $iri, $version, null, function () use ($component): void {
            $component->html = '<p>Two</p>';
            $this->entityManager->flush();
        });
        $this->recorder->recordRestore($component, $iri, $version, null, static fn () => null);
        $component->html = '<p>Three</p>';
        $this->entityManager->flush();

        self::assertSame([
            ['update', '{"html":null}', '{"html":"<p>One<\\/p>"}', null, 1],
            ['restore', '{"html":"<p>One<\\/p>"}', '{"html":"<p>Two<\\/p>"}', $version, 1],
            ['restore', '[]', '[]', $version, 1],
            ['update', '{"html":"<p>Two<\\/p>"}', '{"html":"<p>Three<\\/p>"}', null, 1],
        ], array_map(static fn (array $row): array => [$row['kind'], $row['before_data'], $row['after_data'], null === $row['restored_from'] ? null : json_decode($row['restored_from'], true), (int) $row['change_count']], $this->entries($iri)));
        self::assertSame(array_fill(0, 4, (string) $component->getId()), array_column($this->entries($iri), 'resource_id'));
    }

    public function test_nothing_is_recorded_while_fixtures_load_or_for_a_flush_that_failed(): void
    {
        $this->fixtureLoad->onConsoleCommand(new ConsoleCommandEvent(new Command(FixtureLoadListener::COMMAND_NAME), new ArrayInput([]), new NullOutput()));
        $this->layout('fixture');
        $this->fixtureLoad->reset();
        $this->recorder->onFlush(new OnFlushEventArgs($this->entityManager));
        $layout = new Layout();
        $layout->reference = 'failed';
        $this->entityManager->persist($layout);
        $this->recorder->onFlush(new OnFlushEventArgs($this->entityManager));
        $this->recorder->reset();
        $this->entityManager->clear();
        $this->entityManager->flush();

        self::assertSame([], $this->entries());
    }

    private function layout(string $reference = 'main'): Layout
    {
        $layout = new Layout();
        $layout->reference = $reference;
        $this->persist($layout);

        return $layout;
    }

    private function position(ComponentGroup $group, int $sortValue): ComponentPosition
    {
        $position = new ComponentPosition();
        $position->componentGroup = $group;
        $position->component = new DummyHtmlContent();
        $position->sortValue = $sortValue;
        $group->addComponentPosition($position);

        return $position;
    }

    private function persist(object ...$entities): void
    {
        foreach ($entities as $entity) {
            if (method_exists($entity, 'setCreatedAt')) {
                $entity->setCreatedAt(new \DateTimeImmutable())->setModifiedAt(new \DateTime());
            }
            $this->entityManager->persist($entity);
        }
        $this->entityManager->flush();
    }

    private function clearEntries(): void
    {
        $this->entityManager->getConnection()->executeStatement('DELETE FROM _acb_change_history_entry');
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function entries(?string $iri = null): array
    {
        return array_values(array_filter($this->rows(), static fn (array $row): bool => null === $iri || $iri === $row['resource_iri']));
    }

    /**
     * @return list<array{string, ?string, ?string, ?string}>
     */
    private function summary(?string $iri = null): array
    {
        return array_map(static fn (array $row): array => [$row['kind'], $row['label'], $row['before_data'], $row['after_data']], $this->entries($iri));
    }

    /**
     * @return list<array{string, ?string, mixed, mixed}>
     */
    private function decodedSummary(?string $iri = null): array
    {
        return array_map(static fn (array $row): array => [$row[0], $row[1], json_decode((string) $row[2], true), json_decode((string) $row[3], true)], $this->summary($iri));
    }
}
