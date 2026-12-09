<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Tests\ChangeHistory;

use ApiPlatform\Metadata\Exception\ItemNotFoundException;
use ApiPlatform\Metadata\IriConverterInterface;
use PHPUnit\Framework\TestCase;
use Silverback\ApiComponentsBundle\ChangeHistory\ChangeHistoryReader;
use Silverback\ApiComponentsBundle\ChangeHistory\ChangeHistoryRecorder;
use Silverback\ApiComponentsBundle\ChangeHistory\ChangeHistoryUndo;
use Silverback\ApiComponentsBundle\ChangeHistory\FieldAccess;
use Silverback\ApiComponentsBundle\ChangeHistory\RequestedDeletions;
use Silverback\ApiComponentsBundle\ChangeHistory\Snapshots;
use Silverback\ApiComponentsBundle\Entity\Core\ComponentGroup;
use Silverback\ApiComponentsBundle\Entity\Core\ComponentPosition;
use Silverback\ApiComponentsBundle\Helper\Publishable\PublishableStatusChecker;
use Silverback\ApiComponentsBundle\Helper\SubRequest\SubRequestKernel;
use Silverback\ApiComponentsBundle\Mcp\LiveChanges;
use Silverback\ApiComponentsBundle\Mcp\SignIn\Security\AssistantToken;
use Silverback\ApiComponentsBundle\Tests\Functional\TestBundle\Entity\DummyHtmlContent;
use Silverback\ApiComponentsBundle\Tests\Functional\TestBundle\Entity\DummyPublishableComponent;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorage;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Symfony\Component\Security\Core\User\InMemoryUser;

final class ChangeHistoryUndoTest extends TestCase
{
    use ChangeHistoryDatabaseTrait;

    private const array CONSOLE = ['userId' => null, 'username' => null, 'agentId' => null, 'agentName' => null];

    /** @var list<Request> */
    private array $sent = [];
    private TokenStorage $tokenStorage;

    protected function setUp(): void
    {
        $this->setUpChangeHistoryDatabase();
        $this->tokenStorage = new TokenStorage();
    }

    public function test_undoing_an_edit_sends_the_fields_it_changed_back_as_a_merge_patch(): void
    {
        $component = $this->component('<p>After</p>');
        $id = $this->entry('/dummyhtmlcontent/' . $component->getId(), ChangeHistoryRecorder::UPDATE, ['html' => '<p>Before</p>', 'uiComponent' => null], ['html' => '<p>After</p>', 'uiComponent' => null]);

        $response = $this->undo()->undo($id);

        self::assertSame([200, 'no-store, private'], [$response->getStatusCode(), $response->headers->get('Cache-Control')]);
        self::assertCount(1, $this->sent);
        self::assertSame(['PATCH', '/dummyhtmlcontent/' . $component->getId(), 'application/merge-patch+json', 'application/ld+json', '{"html":"<p>Before<\/p>"}'], [$this->sent[0]->getMethod(), $this->sent[0]->getPathInfo(), $this->sent[0]->headers->get('Content-Type'), $this->sent[0]->headers->get('Accept'), $this->sent[0]->getContent()]);
    }

    public function test_a_change_holding_a_field_whose_security_denies_the_caller_is_refused_before_anything_is_read_or_sent(): void
    {
        $component = $this->component('<p>After</p>');
        $id = $this->entry('/dummyhtmlcontent/' . $component->getId(), ChangeHistoryRecorder::UPDATE, ['html' => '<p>Before</p>'], ['html' => '<p>After</p>']);
        $secured = ['html' => ['security' => "is_granted('ROLE_READER')", 'securityPostDenormalize' => "is_granted('ROLE_WRITER')"]];

        try {
            $this->undo(null, $this->fieldAccess($secured, ['ROLE_READER']))->undo($id);
            self::fail('The undo was not refused.');
        } catch (AccessDeniedHttpException $exception) {
            self::assertSame('This change includes a field you cannot see or change, so you cannot undo it.', $exception->getMessage());
        }
        self::assertSame([], $this->sent);
        self::assertSame(200, $this->undo(null, $this->fieldAccess($secured, ['ROLE_READER', 'ROLE_WRITER']))->undo($id)->getStatusCode());
        self::assertCount(1, $this->sent);
    }

    public function test_undoing_a_reorder_sends_the_order_before_it(): void
    {
        $group = new ComponentGroup();
        $group->reference = 'main';
        $group->location = 'main';
        $group->setCreatedAt(new \DateTimeImmutable())->setModifiedAt(new \DateTime());
        $positions = [];
        foreach ([0, 1] as $sortValue) {
            $position = new ComponentPosition();
            $position->componentGroup = $group;
            $position->sortValue = $sortValue;
            $position->setCreatedAt(new \DateTimeImmutable())->setModifiedAt(new \DateTime());
            $group->addComponentPosition($position);
            $this->entityManager->persist($position);
            $positions[] = $position;
        }
        $this->entityManager->persist($group);
        $this->entityManager->flush();
        $order = array_map(static fn (ComponentPosition $position): string => '/componentposition/' . $position->getId(), $positions);
        $id = $this->entry('/componentgroup/' . $group->getId(), ChangeHistoryRecorder::REORDER, [ChangeHistoryRecorder::POSITIONS => array_reverse($order)], [ChangeHistoryRecorder::POSITIONS => $order]);
        $this->entityManager->clear();

        self::assertSame(200, $this->undo()->undo($id)->getStatusCode());
        self::assertSame(['/componentgroup/' . $group->getId() . '/order', json_encode(['componentPositions' => array_reverse($order)])], [$this->sent[0]->getPathInfo(), $this->sent[0]->getContent()]);
    }

    public function test_a_change_that_no_longer_matches_the_content_is_refused_with_the_current_state(): void
    {
        $component = $this->component('<p>Since</p>');
        $id = $this->entry('/dummyhtmlcontent/' . $component->getId(), ChangeHistoryRecorder::UPDATE, ['html' => null], ['html' => '<p>After</p>']);

        $response = $this->undo()->undo($id);

        self::assertSame([409, 'application/problem+json'], [$response->getStatusCode(), $response->headers->get('Content-Type')]);
        self::assertSame(['title' => 'An error occurred', 'status' => 409, 'detail' => ChangeHistoryUndo::CHANGED, 'current' => ['html' => '<p>Since</p>']], json_decode((string) $response->getContent(), true));
        self::assertSame([], $this->sent);
    }

    public function test_a_change_to_a_resource_that_is_gone_is_refused(): void
    {
        $id = $this->entry('/dummyhtmlcontent/00000000-0000-4000-8000-000000000000', ChangeHistoryRecorder::UPDATE, ['html' => null], ['html' => 'x']);
        $other = $this->entry('/unknown/1', ChangeHistoryRecorder::UPDATE, ['html' => null], ['html' => 'x']);

        self::assertSame([409, null], [$this->undo()->undo($id)->getStatusCode(), json_decode((string) $this->undo()->undo($id)->getContent(), true)['current']]);
        self::assertSame(409, $this->undo()->undo($other)->getStatusCode());
    }

    public function test_a_change_that_cannot_be_undone_is_refused(): void
    {
        $create = $this->entry('/dummyhtmlcontent/1', ChangeHistoryRecorder::CREATE, null, []);
        $omitted = $this->entry('/dummyhtmlcontent/1', ChangeHistoryRecorder::UPDATE, ['html' => [Snapshots::OMITTED => ['bytes' => 1, 'sha256' => 'x']]], ['html' => null]);

        foreach ([[$create, 'A create cannot be undone.'], [$omitted, 'A field of this change was too large to keep, so it cannot be undone.']] as [$id, $message]) {
            try {
                $this->undo()->undo($id);
                self::fail('The undo ran.');
            } catch (UnprocessableEntityHttpException $exception) {
                self::assertSame($message, $exception->getMessage());
            }
        }
        $this->expectException(NotFoundHttpException::class);
        $this->undo()->undo('00000000-0000-4000-8000-000000000000');
    }

    public function test_a_publish_cannot_be_undone_while_the_component_has_a_draft_and_no_change_while_it_is_scheduled(): void
    {
        [$published, $draft] = $this->publishedWithDraft(null);
        $iri = '/dummypublishablecomponent/' . $published->getId();
        $publish = $this->entry($iri, ChangeHistoryRecorder::PUBLISH, ['reference' => 'old'], ['reference' => 'draft']);
        $this->entityManager->clear();

        $response = $this->undo()->undo($publish);
        self::assertSame([409, 'This component already has a draft. Publish or discard it before undoing this change.'], [$response->getStatusCode(), json_decode((string) $response->getContent(), true)['detail']]);

        $this->entityManager->createQuery(\sprintf('UPDATE %s c SET c.publishedAt = :at WHERE c.id = :id', DummyPublishableComponent::class))->setParameter('at', new \DateTime('+1 day'))->setParameter('id', $draft->getId())->execute();
        $this->entityManager->clear();
        $update = $this->entry($iri, ChangeHistoryRecorder::UPDATE, ['reference' => 'old'], ['reference' => 'draft']);
        $response = $this->undo()->undo($update);
        self::assertSame([409, 'This component is scheduled to be published, so a change to it cannot be undone until it is published.'], [$response->getStatusCode(), json_decode((string) $response->getContent(), true)['detail']]);
        self::assertSame([], $this->sent);
    }

    public function test_an_edit_to_a_component_with_a_draft_is_compared_with_the_draft_and_sent_to_the_published_iri(): void
    {
        [$published] = $this->publishedWithDraft(null);
        $iri = '/dummypublishablecomponent/' . $published->getId();
        $id = $this->entry($iri, ChangeHistoryRecorder::UPDATE, ['reference' => 'live'], ['reference' => 'draft']);
        $this->entityManager->clear();

        self::assertSame(200, $this->undo()->undo($id)->getStatusCode());
        self::assertSame([$iri, '{"reference":"live"}'], [$this->sent[0]->getPathInfo(), $this->sent[0]->getContent()]);
    }

    public function test_an_assistant_without_the_live_permission_cannot_undo_a_live_change_but_can_undo_one_into_a_draft(): void
    {
        $component = $this->component('<p>After</p>');
        $live = $this->entry('/dummyhtmlcontent/' . $component->getId(), ChangeHistoryRecorder::UPDATE, ['html' => null], ['html' => '<p>After</p>']);
        [$published] = $this->publishedWithDraft(null);
        $draft = $this->entry('/dummypublishablecomponent/' . $published->getId(), ChangeHistoryRecorder::UPDATE, ['reference' => 'live'], ['reference' => 'draft']);
        $this->entityManager->clear();
        $this->tokenStorage->setToken(new AssistantToken(new InMemoryUser('admin', null, ['ROLE_CMS_ADMIN']), 'mcp', ['ROLE_CMS_ADMIN']));

        try {
            $this->undo(new LiveChanges($this->tokenStorage, $this->publishableStatusChecker(), true))->undo($live);
            self::fail('The live undo ran.');
        } catch (AccessDeniedHttpException $exception) {
            self::assertStringContainsString('This needs the permission to make live changes', $exception->getMessage());
        }
        self::assertSame(200, $this->undo(new LiveChanges($this->tokenStorage, $this->publishableStatusChecker(), true))->undo($draft)->getStatusCode());
        $this->tokenStorage->getToken()->setAttribute(AssistantToken::LIVE_CHANGES, true);
        self::assertSame(200, $this->undo(new LiveChanges($this->tokenStorage, $this->publishableStatusChecker(), true))->undo($live)->getStatusCode());
        self::assertCount(2, $this->sent);
    }

    private function undo(?LiveChanges $liveChanges = null, ?FieldAccess $fieldAccess = null): ChangeHistoryUndo
    {
        $iriConverter = $this->iriConverter();
        $resolving = $this->createStub(IriConverterInterface::class);
        $resolving->method('getIriFromResource')->willReturnCallback($iriConverter->getIriFromResource(...));
        $resolving->method('getResourceFromIri')->willReturnCallback(function (string $iri): object {
            $classes = ['dummyhtmlcontent' => DummyHtmlContent::class, 'dummypublishablecomponent' => DummyPublishableComponent::class, 'componentgroup' => ComponentGroup::class];
            $parts = explode('/', $iri);
            $class = $classes[$parts[1]] ?? throw new ItemNotFoundException();

            return $this->entityManager->getReference($class, \Ramsey\Uuid\Uuid::fromString($parts[2]));
        });
        $kernel = $this->createStub(HttpKernelInterface::class);
        $kernel->method('handle')->willReturnCallback(function (Request $request): Response {
            $this->sent[] = $request;

            return new Response('{}');
        });
        $urlGenerator = $this->createStub(UrlGeneratorInterface::class);
        $urlGenerator->method('generate')->willReturn('/_/change_history_entries/1');
        $snapshots = new Snapshots($this->registry, $resolving, $this->recordedFields());
        $recorder = new ChangeHistoryRecorder($snapshots, $this->writer(), $this->publishableAttributeReader, $this->tokenStorage, new RequestStack(), new RequestedDeletions());

        return new ChangeHistoryUndo(
            new ChangeHistoryReader($this->writer(), $this->registry, $resolving, $urlGenerator, \Silverback\ApiComponentsBundle\Tests\Functional\TestBundle\Entity\User::class, $fieldAccess ?? $this->fieldAccess()),
            $snapshots,
            $recorder,
            $this->registry,
            $resolving,
            $this->publishableAttributeReader,
            new SubRequestKernel($kernel),
            new RequestStack(),
            $this->tokenStorage,
            $liveChanges,
        );
    }

    private function publishableStatusChecker(): PublishableStatusChecker
    {
        $authorizationChecker = $this->createStub(AuthorizationCheckerInterface::class);
        $authorizationChecker->method('isGranted')->willReturn(true);

        return new PublishableStatusChecker($this->registry, $this->publishableAttributeReader, $authorizationChecker, "is_granted('ROLE_CMS_ADMIN')");
    }

    private function component(?string $html): DummyHtmlContent
    {
        $component = new DummyHtmlContent();
        $component->html = $html;
        $this->entityManager->persist($component);
        $this->entityManager->flush();

        return $component;
    }

    /**
     * @return array{DummyPublishableComponent, DummyPublishableComponent}
     */
    private function publishedWithDraft(?\DateTimeInterface $draftPublishedAt): array
    {
        $published = new DummyPublishableComponent();
        $published->reference = 'live';
        $published->setPublishedAt(new \DateTime('-1 day'));
        $draft = new DummyPublishableComponent();
        $draft->reference = 'draft';
        $draft->setPublishedAt(null === $draftPublishedAt ? null : \DateTime::createFromInterface($draftPublishedAt));
        $draft->setPublishedResource($published);
        $this->entityManager->persist($published);
        $this->entityManager->persist($draft);
        $this->entityManager->flush();

        return [$published, $draft];
    }

    /**
     * @param array<string, mixed>|null $before
     * @param array<string, mixed>|null $after
     */
    private function entry(string $iri, string $kind, ?array $before, ?array $after): string
    {
        $this->writer()->write([['resourceIri' => $iri, 'resourceClass' => DummyHtmlContent::class, 'kind' => $kind, 'label' => null, 'before' => $before, 'after' => $after]], self::CONSOLE, false);
        [$connection, $table, $columns] = $this->writer()->table();

        return strtolower((string) $connection->fetchOne(\sprintf('SELECT %s FROM %s ORDER BY %s DESC', $columns['id'], $table, $columns['sequence'])));
    }
}
