<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Tests\Helper\Publishable;

use PHPUnit\Framework\TestCase;
use Silverback\ApiComponentsBundle\AttributeReader\PublishableAttributeReader;
use Silverback\ApiComponentsBundle\Entity\Core\ComponentGroup;
use Silverback\ApiComponentsBundle\Entity\Core\ComponentPosition;
use Silverback\ApiComponentsBundle\Entity\Core\Layout;
use Silverback\ApiComponentsBundle\Exception\PublishPermissionRequiredException;
use Silverback\ApiComponentsBundle\Helper\Publishable\DraftWriteGuard;
use Silverback\ApiComponentsBundle\Helper\Publishable\PublishableStatusChecker;
use Silverback\ApiComponentsBundle\Tests\Functional\TestBundle\Entity\DummyComponent;
use Silverback\ApiComponentsBundle\Tests\Functional\TestBundle\Entity\DummyPublishableComponent;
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
