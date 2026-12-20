<?php

/*
 * This file is part of the CWA API Bundle
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Cwa\ApiBundle\Tests\Helper\Publishable;

use Cwa\ApiBundle\AttributeReader\PublishableAttributeReader;
use Cwa\ApiBundle\Entity\Core\ComponentGroup;
use Cwa\ApiBundle\Entity\Core\ComponentPosition;
use Cwa\ApiBundle\Entity\Core\Layout;
use Cwa\ApiBundle\Exception\PublishPermissionRequiredException;
use Cwa\ApiBundle\Helper\Publishable\DraftWriteGuard;
use Cwa\ApiBundle\Helper\Publishable\PublishableStatusChecker;
use Cwa\ApiBundle\Tests\Functional\TestBundle\Entity\DummyComponent;
use Cwa\ApiBundle\Tests\Functional\TestBundle\Entity\DummyPublishableComponent;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;

final class DraftWriteGuardTest extends TestCase
{
    use PublishableDatabaseTrait;

    private const string PUBLISH = "is_granted('ROLE_CMS_ADMIN')";

    protected function setUp(): void
    {
        $this->setUpPublishableDatabase();
    }

    private function guard(bool $mayPublish = false): DraftWriteGuard
    {
        $authorizationChecker = $this->createStub(AuthorizationCheckerInterface::class);
        $authorizationChecker->method('isGranted')->willReturnCallback(static fn (mixed $attribute): bool => $mayPublish || self::PUBLISH !== (string) $attribute);

        return new DraftWriteGuard(new PublishableStatusChecker($this->registry, new PublishableAttributeReader($this->registry), $authorizationChecker, "is_granted('ROLE_CMS_EDITOR')", self::PUBLISH), $this->registry);
    }

    private static function assertRefused(string $message, \Closure $check): void
    {
        try {
            $check();
        } catch (PublishPermissionRequiredException $exception) {
            self::assertSame([$message, DraftWriteGuard::REASONS[$message], 403], [$exception->getMessage(), $exception->reason, $exception->getStatusCode()]);

            return;
        }
        self::fail('The write was not refused.');
    }

    public function test_every_refusal_has_its_own_reason(): void
    {
        self::assertSame([
            DraftWriteGuard::PUBLISH_REQUIRED => 'publish_permission_live_change',
            DraftWriteGuard::PUBLICATION_DATE => 'publish_permission_publish',
            DraftWriteGuard::PUBLISHED_WRITE => 'publish_permission_published_version',
            DraftWriteGuard::DELETE_PUBLISHED => 'publish_permission_delete',
            DraftWriteGuard::NEW_DRAFT_ONLY => 'publish_permission_new_draft_only',
            DraftWriteGuard::EMPTY_GROUP_ONLY => 'publish_permission_empty_group',
            DraftWriteGuard::OTHER_POSITION => 'publish_permission_other_position',
            DraftWriteGuard::OTHER_GROUP => 'publish_permission_other_group',
            DraftWriteGuard::SCHEDULED => 'publish_permission_scheduled',
        ], DraftWriteGuard::REASONS);
    }

    private function published(?\DateTime $publishedAt = null): DummyPublishableComponent
    {
        $component = new DummyPublishableComponent();
        $component->setPublishedAt($publishedAt ?? new \DateTime('2020-01-01 10:00:00'));
        $this->entityManager->persist($component);
        $this->entityManager->flush();

        return $component;
    }

    private function draftOf(DummyPublishableComponent $published): DummyPublishableComponent
    {
        $draft = new DummyPublishableComponent();
        $draft->setPublishedResource($published);
        $this->entityManager->persist($draft);
        $this->entityManager->flush();

        return $draft;
    }

    private static function positionHolding(?object $component, ?string $pageDataProperty = null): ComponentPosition
    {
        $position = new ComponentPosition();
        $position->component = $component;
        $position->pageDataProperty = $pageDataProperty;

        return $position;
    }

    public function test_an_account_that_may_publish_may_change_the_publication_date(): void
    {
        $this->guard(true)->assertMayChangePublicationDate(DummyPublishableComponent::class, $this->published(), null);
        $this->expectNotToPerformAssertions();
    }

    public function test_a_drafts_only_account_may_not_publish_a_new_component(): void
    {
        self::assertRefused(DraftWriteGuard::PUBLICATION_DATE, fn () => $this->guard()->assertMayChangePublicationDate(DummyPublishableComponent::class, null, '2020-01-01T10:00:00+00:00'));
    }

    public function test_a_drafts_only_account_may_not_unpublish(): void
    {
        self::assertRefused(DraftWriteGuard::PUBLICATION_DATE, fn () => $this->guard()->assertMayChangePublicationDate(DummyPublishableComponent::class, $this->published(), null));
    }

    public function test_a_drafts_only_account_may_not_reschedule(): void
    {
        self::assertRefused(DraftWriteGuard::PUBLICATION_DATE, fn () => $this->guard()->assertMayChangePublicationDate(DummyPublishableComponent::class, $this->published(), '2020-01-01T10:00:01+00:00'));
    }

    public function test_a_drafts_only_account_may_not_send_a_date_that_does_not_parse_or_is_not_a_string(): void
    {
        self::assertRefused(DraftWriteGuard::PUBLICATION_DATE, fn () => $this->guard()->assertMayChangePublicationDate(DummyPublishableComponent::class, $this->published(), 'not a date'));
        self::assertRefused(DraftWriteGuard::PUBLICATION_DATE, fn () => $this->guard()->assertMayChangePublicationDate(DummyPublishableComponent::class, $this->published(), 1577872800));
    }

    public function test_a_drafts_only_account_may_send_the_publication_date_unchanged(): void
    {
        $guard = $this->guard();
        $guard->assertMayChangePublicationDate(DummyPublishableComponent::class, $this->published(), '2020-01-01T10:00:00+00:00');
        $guard->assertMayChangePublicationDate(DummyPublishableComponent::class, new DummyPublishableComponent(), null);
        $guard->assertMayChangePublicationDate(DummyPublishableComponent::class, null, null);
        $this->expectNotToPerformAssertions();
    }

    public function test_a_drafts_only_account_may_not_write_to_the_published_version(): void
    {
        $request = Request::create('/component/dummy_publishable_components/1?published=true', 'PATCH');

        self::assertRefused(DraftWriteGuard::PUBLISHED_WRITE, fn () => $this->guard()->assertMayWrite($this->published(), 'PATCH', $request));
        $this->guard(true)->assertMayWrite($this->published(), 'PATCH', $request);
    }

    public function test_a_drafts_only_account_may_not_delete_published_or_scheduled_content(): void
    {
        self::assertRefused(DraftWriteGuard::DELETE_PUBLISHED, fn () => $this->guard()->assertMayWrite($this->published(), 'DELETE', null));
        self::assertRefused(DraftWriteGuard::DELETE_PUBLISHED, fn () => $this->guard()->assertMayWrite($this->published(new \DateTime('+1 day')), 'DELETE', null));
    }

    public function test_a_drafts_only_account_may_delete_a_draft(): void
    {
        $published = $this->published();
        $guard = $this->guard();
        $guard->assertMayWrite($this->draftOf($published), 'DELETE', Request::create('/', 'DELETE'));
        $guard->assertMayWrite(new DummyPublishableComponent(), 'DELETE', null);
        $this->guard(true)->assertMayWrite($published, 'DELETE', null);
        $this->expectNotToPerformAssertions();
    }

    public function test_a_drafts_only_account_may_place_a_new_draft_it_writes(): void
    {
        $component = new DummyPublishableComponent();
        $component->addComponentPosition(new ComponentPosition());

        $this->guard()->assertMayWrite($component, 'POST', Request::create('/', 'POST'));
        $this->expectNotToPerformAssertions();
    }

    public function test_a_drafts_only_account_may_not_place_the_draft_of_a_published_component_again(): void
    {
        $draft = $this->draftOf($this->published());
        $draft->addComponentPosition(new ComponentPosition());

        self::assertRefused(DraftWriteGuard::NEW_DRAFT_ONLY, fn () => $this->guard()->assertMayWrite($draft, 'PATCH', null));
        $this->guard(true)->assertMayWrite($draft, 'PATCH', null);
    }

    public function test_a_drafts_only_account_may_edit_the_draft_of_a_published_component_where_it_already_is(): void
    {
        $draft = $this->draftOf($this->published());
        $position = new ComponentPosition();
        $this->entityManager->persist($position);
        $draft->addComponentPosition($position);

        $this->guard()->assertMayWrite($draft, 'PATCH', null);
        $this->expectNotToPerformAssertions();
    }

    private function storedPosition(?DummyPublishableComponent $component): ComponentPosition
    {
        $position = new ComponentPosition();
        $position->component = $component;
        $position->componentGroup = $this->storedGroup();
        $position->setSortValue(0);
        $position->setCreatedAt(new \DateTimeImmutable());
        $position->setModifiedAt(new \DateTime());
        $this->entityManager->persist($position);
        $this->entityManager->flush();

        return $position;
    }

    private function storedGroup(DummyPublishableComponent ...$owners): ComponentGroup
    {
        $group = new ComponentGroup();
        $group->reference = bin2hex(random_bytes(4));
        $group->location = 'primary';
        $group->setCreatedAt(new \DateTimeImmutable());
        $group->setModifiedAt(new \DateTime());
        $this->entityManager->persist($group);
        foreach ($owners as $owner) {
            $owner->addComponentGroup($group);
            $group->components->add($owner);
        }
        $this->entityManager->flush();

        return $group;
    }

    public function test_a_drafts_only_account_may_not_put_a_component_in_a_position_another_component_holds(): void
    {
        $other = $this->storedPosition($this->published());
        $empty = $this->storedPosition(null);
        foreach ([new DummyPublishableComponent(), $this->draftOf($this->published())] as $component) {
            foreach ([$other, $empty] as $position) {
                $component->addComponentPosition($position);
                self::assertRefused(DraftWriteGuard::OTHER_POSITION, fn () => $this->guard()->assertMayWrite($component, 'PATCH', null));
                $this->guard(true)->assertMayWrite($component, 'PATCH', null);
                $component->setComponentPositions([]);
            }
        }
    }

    public function test_a_drafts_only_account_may_send_the_positions_a_component_or_its_published_version_holds(): void
    {
        $published = $this->published();
        $draft = $this->draftOf($published);
        $neverPublished = new DummyPublishableComponent();
        $this->entityManager->persist($neverPublished);
        $this->entityManager->flush();

        $draft->addComponentPosition($this->storedPosition($published));
        $this->guard()->assertMayWrite($draft, 'PATCH', null);
        $neverPublished->addComponentPosition($this->storedPosition($neverPublished));
        $this->guard()->assertMayWrite($neverPublished, 'PATCH', null);
        $this->expectNotToPerformAssertions();
    }

    public function test_a_drafts_only_account_may_not_give_a_component_a_group_it_does_not_own(): void
    {
        $published = $this->published();
        foreach ([new DummyPublishableComponent(), $this->draftOf($published), $published] as $component) {
            $component->addComponentGroup($this->storedGroup($this->published()));
            self::assertRefused(DraftWriteGuard::OTHER_GROUP, fn () => $this->guard()->assertMayWrite($component, 'PATCH', null));
            $this->guard(true)->assertMayWrite($component, 'PATCH', null);
        }
    }

    public function test_a_drafts_only_account_may_send_the_groups_a_component_or_its_published_version_owns_and_new_ones(): void
    {
        $published = $this->published();
        $draft = $this->draftOf($published);
        $draft->addComponentGroup($this->storedGroup($published));
        $draft->addComponentGroup($this->storedGroup($draft));
        $new = new ComponentGroup();
        $this->entityManager->persist($new);
        $draft->addComponentGroup($new);
        $draft->addComponentGroup(new ComponentGroup());

        $this->guard()->assertMayWrite($draft, 'PATCH', null);
        $this->expectNotToPerformAssertions();
    }

    public function test_a_drafts_only_account_may_not_edit_content_scheduled_to_be_published(): void
    {
        $scheduled = $this->published(new \DateTime('+1 day'));
        $scheduledDraft = $this->draftOf($this->published());
        $scheduledDraft->setPublishedAt(new \DateTime('+1 day'));
        foreach ([$scheduled, $scheduledDraft] as $component) {
            foreach (['PATCH', 'PUT', 'POST'] as $method) {
                self::assertRefused(DraftWriteGuard::SCHEDULED, fn () => $this->guard()->assertMayWrite($component, $method, null));
                $this->guard(true)->assertMayWrite($component, $method, null);
            }
        }
        self::assertRefused(DraftWriteGuard::DELETE_PUBLISHED, fn () => $this->guard()->assertMayWrite($scheduled, 'DELETE', null));
    }

    public function test_a_drafts_only_account_may_edit_a_published_component_or_a_draft(): void
    {
        $published = $this->published();
        $draft = $this->draftOf($published);
        $guard = $this->guard();
        foreach (['PATCH', 'PUT'] as $method) {
            $guard->assertMayWrite($published, $method, null);
            $guard->assertMayWrite($draft, $method, null);
        }
        $this->expectNotToPerformAssertions();
    }

    public function test_a_drafts_only_account_may_add_a_position_holding_a_new_draft(): void
    {
        $this->guard()->assertMayWrite(self::positionHolding(new DummyPublishableComponent()), 'POST', null);
        $this->expectNotToPerformAssertions();
    }

    public function test_a_drafts_only_account_may_not_add_a_position_visitors_would_see(): void
    {
        $published = $this->published();
        foreach ([
            'a published component' => self::positionHolding($published),
            'the draft of a published component' => self::positionHolding($this->draftOf($published)),
            'a component that is not publishable' => self::positionHolding(new DummyComponent()),
            'a page data property' => self::positionHolding(new DummyPublishableComponent(), 'component'),
            'nothing' => self::positionHolding(null),
            'a scheduled component' => self::positionHolding($this->published(new \DateTime('+1 day'))),
        ] as $position) {
            self::assertRefused(DraftWriteGuard::NEW_DRAFT_ONLY, fn () => $this->guard()->assertMayWrite($position, 'POST', null));
        }
        $this->guard(true)->assertMayWrite(self::positionHolding($published), 'POST', null);
    }

    public function test_a_drafts_only_account_may_add_only_an_empty_group(): void
    {
        $group = new ComponentGroup();
        $this->guard()->assertMayWrite($group, 'POST', null);

        $group->addComponentPosition(new ComponentPosition());
        self::assertRefused(DraftWriteGuard::EMPTY_GROUP_ONLY, fn () => $this->guard()->assertMayWrite($group, 'POST', null));
        $this->guard(true)->assertMayWrite($group, 'POST', null);
    }

    public function test_only_creating_a_position_or_group_is_checked_here(): void
    {
        $group = new ComponentGroup();
        $group->addComponentPosition(new ComponentPosition());
        $guard = $this->guard();

        $guard->assertMayWrite(self::positionHolding(null), 'PATCH', null);
        $guard->assertMayWrite($group, 'PUT', null);
        $guard->assertMayWrite(new Layout(), 'POST', null);
        $this->expectNotToPerformAssertions();
    }
}
