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

use ApiPlatform\Metadata\ApiProperty;
use ApiPlatform\Metadata\Exception\ItemNotFoundException;
use ApiPlatform\Metadata\IriConverterInterface;
use ApiPlatform\Metadata\Property\Factory\PropertyMetadataFactoryInterface;
use ApiPlatform\Metadata\Resource\Factory\ResourceMetadataCollectionFactoryInterface;
use ApiPlatform\Metadata\Resource\Factory\ResourceNameCollectionFactoryInterface;
use Cwa\ApiBundle\AttributeReader\PublishableAttributeReader;
use Cwa\ApiBundle\AttributeReader\UploadableAttributeReader;
use Cwa\ApiBundle\DataProvider\PageDataProvider;
use Cwa\ApiBundle\Entity\Component\Collection;
use Cwa\ApiBundle\Entity\Core\ComponentGroup;
use Cwa\ApiBundle\Entity\Core\ComponentPosition;
use Cwa\ApiBundle\Entity\Core\Layout;
use Cwa\ApiBundle\Entity\Core\Page;
use Cwa\ApiBundle\Entity\Core\Route;
use Cwa\ApiBundle\Event\ChangeHistoryRestoreEvent;
use Cwa\ApiBundle\Exception\ResourceVersionConflictException;
use Cwa\ApiBundle\Helper\ApiResourceRouteFinder;
use Cwa\ApiBundle\Helper\ChangeHistory\ChangeHistoryReader;
use Cwa\ApiBundle\Helper\ChangeHistory\ChangeHistoryRecorder;
use Cwa\ApiBundle\Helper\ChangeHistory\ChangeHistoryRestore;
use Cwa\ApiBundle\Helper\ChangeHistory\FieldAccess;
use Cwa\ApiBundle\Helper\ChangeHistory\RequestedDeletions;
use Cwa\ApiBundle\Helper\ChangeHistory\Snapshots;
use Cwa\ApiBundle\Helper\ComponentUsage\ComponentPlacements;
use Cwa\ApiBundle\Helper\ComponentUsage\ComponentRelations;
use Cwa\ApiBundle\Helper\Publishable\PublishableStatusChecker;
use Cwa\ApiBundle\Helper\Realtime\LastWriteResolver;
use Cwa\ApiBundle\Helper\SubRequest\SubRequestKernel;
use Cwa\ApiBundle\Mcp\AssistantContext;
use Cwa\ApiBundle\Mcp\AssistantRestoreGuard;
use Cwa\ApiBundle\Mcp\ComponentFields;
use Cwa\ApiBundle\Mcp\ContentIriResolver;
use Cwa\ApiBundle\Mcp\HiddenContentChecker;
use Cwa\ApiBundle\Mcp\LiveChanges;
use Cwa\ApiBundle\Mcp\PublishableComponents;
use Cwa\ApiBundle\Mcp\SignIn\Security\AssistantToken;
use Cwa\ApiBundle\Mcp\ToolGate;
use Cwa\ApiBundle\Mcp\ToolRequest;
use Cwa\ApiBundle\Mcp\ToolSubRequestKernel;
use Cwa\ApiBundle\Metadata\Factory\PageDataMetadataFactoryInterface;
use Cwa\ApiBundle\Metadata\Provider\PageDataMetadataProvider;
use Cwa\ApiBundle\Repository\Core\AbstractPageDataRepository;
use Cwa\ApiBundle\Repository\Core\RouteRepository;
use Cwa\ApiBundle\Tests\Functional\TestBundle\Doctrine\QueryCountingMiddleware;
use Cwa\ApiBundle\Tests\Functional\TestBundle\Entity\DummyHtmlContent;
use Cwa\ApiBundle\Tests\Functional\TestBundle\Entity\DummyImageComponent;
use Cwa\ApiBundle\Tests\Functional\TestBundle\Entity\DummyNavigationLink;
use Cwa\ApiBundle\Tests\Functional\TestBundle\Entity\DummyPublishableComponent;
use Cwa\ApiBundle\Tests\Functional\TestBundle\Entity\User;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\Routing\Exception\ResourceNotFoundException;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Routing\RouterInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorage;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Symfony\Component\Security\Core\User\InMemoryUser;

final class ChangeHistoryRestoreTest extends TestCase
{
    use ChangeHistoryDatabaseTrait;

    private const array CONSOLE = ['userId' => null, 'username' => null, 'agentId' => null, 'agentName' => null];

    /** @var list<Request> */
    private array $sent = [];
    private TokenStorage $tokenStorage;
    private bool $isConflict = false;
    private ?Response $refusal = null;
    private ?string $refusedListing = null;

    protected function setUp(): void
    {
        $this->setUpChangeHistoryDatabase();
        $this->tokenStorage = new TokenStorage();
    }

    public function test_restoring_a_version_sends_the_fields_that_differ_and_is_recorded_as_a_restore_of_it(): void
    {
        $component = $this->component('<p>Second</p>');
        $iri = '/dummyhtmlcontent/' . $component->getId();
        $first = $this->entry($iri, ChangeHistoryRecorder::UPDATE, ['html' => null, 'uiComponent' => null], ['html' => '<p>First</p>', 'uiComponent' => null]);
        $this->entry($iri, ChangeHistoryRecorder::UPDATE, ['html' => '<p>First</p>'], ['html' => '<p>Second</p>']);
        $this->entityManager->clear();

        $response = $this->restore()->restore($first);

        self::assertSame([200, 'no-store, private'], [$response->getStatusCode(), $response->headers->get('Cache-Control')]);
        self::assertCount(1, $this->sent);
        self::assertSame(['PATCH', $iri, 'application/merge-patch+json', 'application/ld+json', '{"html":"<p>First<\/p>"}', '"' . $component->getResourceVersion() . '"'], [$this->sent[0]->getMethod(), $this->sent[0]->getPathInfo(), $this->sent[0]->headers->get('Content-Type'), $this->sent[0]->headers->get('Accept'), $this->sent[0]->getContent(), $this->sent[0]->headers->get('If-Match')]);
        $body = json_decode((string) $response->getContent(), true);
        self::assertEquals(['live', 'restore', ['id' => $first, 'createdAt' => '2026-12-01T12:00:00+00:00', 'version' => 'after'], $iri, ['@id' => $iri]], [$body['result'], $body['entry']['kind'], $body['entry']['restoredFrom'], $body['entry']['resource'], $body['resource']]);
        self::assertSame(['update', 'update', 'restore'], array_column($this->rows(), 'kind'));
    }

    /**
     * @return iterable<string, array{array<string, string>, ?string}>
     */
    public static function clientIds(): iterable
    {
        yield 'a client id' => [['HTTP_X_CWA_CLIENT_ID' => '0b9f7a3e-2c4d-4e5f-8a6b-7c8d9e0f1a2b'], '0b9f7a3e-2c4d-4e5f-8a6b-7c8d9e0f1a2b'];
        yield 'no client id' => [[], null];
    }

    /**
     * @param array<string, string> $server
     */
    #[DataProvider('clientIds')]
    public function test_the_restore_write_carries_the_client_id_of_the_request_that_asked_for_it(array $server, ?string $clientId): void
    {
        $component = $this->component('<p>Second</p>');
        $iri = '/dummyhtmlcontent/' . $component->getId();
        $first = $this->entry($iri, ChangeHistoryRecorder::UPDATE, ['html' => null], ['html' => '<p>First</p>']);
        $this->entry($iri, ChangeHistoryRecorder::UPDATE, ['html' => '<p>First</p>'], ['html' => '<p>Second</p>']);
        $this->entityManager->clear();
        $requestStack = new RequestStack();
        $requestStack->push(new Request(server: $server));

        self::assertSame(200, $this->restore(requestStack: $requestStack)->restore($first)->getStatusCode());
        self::assertSame($clientId, $this->sent[0]->headers->get(LastWriteResolver::HEADER));
    }

    public function test_the_preview_answers_what_would_change_and_writes_nothing(): void
    {
        $component = $this->component('<p>Second</p>');
        $iri = '/dummyhtmlcontent/' . $component->getId();
        $first = $this->entry($iri, ChangeHistoryRecorder::UPDATE, ['html' => null, 'uiComponent' => null], ['html' => '<p>First</p>', 'uiComponent' => null]);
        $this->entityManager->clear();

        $response = $this->restore()->preview($first);

        self::assertSame([200, 'no-store, private'], [$response->getStatusCode(), $response->headers->get('Cache-Control')]);
        self::assertSame(['changes' => ['html' => ['now' => '<p>Second</p>', 'restored' => '<p>First</p>']], 'result' => 'live'], json_decode((string) $response->getContent(), true));
        self::assertSame([], $this->sent);
        self::assertCount(1, $this->rows());
        self::assertSame('{"changes":{},"result":"live"}', $this->restore()->preview($this->entry($iri, ChangeHistoryRecorder::UPDATE, [], ['html' => '<p>Second</p>']))->getContent());
    }

    public function test_the_preview_and_the_restore_of_a_resource_with_upload_fields_say_its_earlier_files_are_not_kept(): void
    {
        $component = new DummyImageComponent();
        $component->caption = 'Second';
        $this->entityManager->persist($component);
        $this->entityManager->flush();
        $iri = '/dummyimagecomponent/' . $component->getId();
        $first = $this->entry($iri, ChangeHistoryRecorder::UPDATE, ['caption' => null], ['caption' => 'First'], class: DummyImageComponent::class);
        $unchanged = $this->entry($iri, ChangeHistoryRecorder::UPDATE, ['caption' => 'First'], ['caption' => 'Second'], class: DummyImageComponent::class);
        $this->entityManager->clear();
        $files = ['restorable' => false, 'reason' => 'not_kept', 'fields' => ['file']];

        self::assertSame(['changes' => ['caption' => ['now' => 'Second', 'restored' => 'First']], 'result' => 'live', 'files' => $files], json_decode((string) $this->restore()->preview($first)->getContent(), true));
        self::assertSame('{"changes":{},"result":"live","files":{"restorable":false,"reason":"not_kept","fields":["file"]}}', $this->restore()->preview($unchanged)->getContent());
        $body = json_decode((string) $this->restore()->restore($first)->getContent(), true);
        self::assertSame(['result', 'entry', 'resource', 'files'], array_keys($body));
        self::assertSame(['live', ['@id' => $iri], $files], [$body['result'], $body['resource'], $body['files']]);
        self::assertSame('{"caption":"First"}', $this->sent[0]->getContent());
    }

    public function test_a_version_with_another_file_lists_it_as_not_kept_and_never_sends_it(): void
    {
        $component = new DummyImageComponent();
        $component->caption = 'Second';
        $component->setFilename('images/second.png');
        $this->entityManager->persist($component);
        $this->entityManager->flush();
        $iri = '/dummyimagecomponent/' . $component->getId();
        $first = $this->entry($iri, ChangeHistoryRecorder::UPDATE, ['caption' => null, 'file' => null], ['caption' => 'First', 'file' => 'images/first.png'], class: DummyImageComponent::class);
        $sameFile = $this->entry($iri, ChangeHistoryRecorder::UPDATE, ['caption' => 'First', 'file' => 'images/first.png'], ['caption' => 'Third', 'file' => 'images/second.png'], class: DummyImageComponent::class);
        $this->entityManager->clear();

        self::assertSame([
            'caption' => ['now' => 'Second', 'restored' => 'First'],
            'file' => ['now' => 'images/second.png', 'restored' => null, 'restorable' => false, 'reason' => 'not_kept'],
        ], json_decode((string) $this->restore()->preview($first)->getContent(), true)['changes']);
        self::assertSame(['caption' => ['now' => 'Second', 'restored' => 'Third']], json_decode((string) $this->restore()->preview($sameFile)->getContent(), true)['changes']);
        self::assertSame(200, $this->restore()->restore($first)->getStatusCode());
        self::assertSame('{"caption":"First"}', $this->sent[0]->getContent());
    }

    public function test_the_restore_of_a_resource_with_no_upload_fields_has_no_file_notice(): void
    {
        $component = $this->component('<p>Second</p>');
        $iri = '/dummyhtmlcontent/' . $component->getId();
        $first = $this->entry($iri, ChangeHistoryRecorder::UPDATE, ['html' => null], ['html' => '<p>First</p>']);
        $this->entityManager->clear();

        self::assertSame(['result', 'entry', 'resource'], array_keys(json_decode((string) $this->restore()->restore($first)->getContent(), true)));
    }

    public function test_the_version_is_the_state_after_its_entry_with_fields_changed_since_taken_from_the_next_change(): void
    {
        $component = $this->component('<p>Third</p>');
        $component->uiComponent = 'Wide';
        $this->entityManager->flush();
        $iri = '/dummyhtmlcontent/' . $component->getId();
        $this->entry($iri, ChangeHistoryRecorder::CREATE, null, ['html' => '<p>First</p>']);
        $second = $this->entry($iri, ChangeHistoryRecorder::UPDATE, ['html' => '<p>First</p>'], ['html' => '<p>Second</p>']);
        $this->entry($iri, ChangeHistoryRecorder::UPDATE, ['uiComponent' => 'Old'], ['uiComponent' => 'Wide']);
        $this->entry($iri, ChangeHistoryRecorder::UPDATE, ['html' => '<p>Second</p>'], ['html' => '<p>Third</p>']);
        $this->entityManager->clear();

        self::assertSame(['html' => ['now' => '<p>Third</p>', 'restored' => '<p>Second</p>'], 'uiComponent' => ['now' => 'Wide', 'restored' => 'Old']], json_decode((string) $this->restore()->preview($second)->getContent(), true)['changes']);
        self::assertSame(200, $this->restore()->restore($second)->getStatusCode());
        self::assertSame('{"html":"<p>Second<\/p>","uiComponent":"Old"}', $this->sent[0]->getContent());
    }

    public function test_the_version_before_a_change_is_its_own_before_then_what_earlier_changes_left_then_what_later_ones_found(): void
    {
        $component = $this->component('<p>New</p>');
        $component->uiComponent = 'C';
        $this->entityManager->flush();
        $iri = '/dummyhtmlcontent/' . $component->getId();
        $this->entry($iri, ChangeHistoryRecorder::UPDATE, [], ['html' => '<p>Older</p>', 'uiComponent' => 'A']);
        $second = $this->entry($iri, ChangeHistoryRecorder::UPDATE, ['html' => '<p>Old</p>'], ['html' => '<p>New</p>']);
        $this->entry($iri, ChangeHistoryRecorder::UPDATE, ['uiComponent' => 'B'], ['uiComponent' => 'C']);
        $this->entityManager->clear();

        self::assertSame(['changes' => ['html' => ['now' => '<p>New</p>', 'restored' => '<p>Old</p>'], 'uiComponent' => ['now' => 'C', 'restored' => 'A']], 'result' => 'live'], json_decode((string) $this->restore()->preview($second, true)->getContent(), true));
        $response = $this->restore()->restore($second, true);

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('{"html":"<p>Old<\\/p>","uiComponent":"A"}', $this->sent[0]->getContent());
        self::assertEquals(['id' => $second, 'createdAt' => '2026-12-01T12:00:00+00:00', 'version' => 'before'], json_decode((string) $response->getContent(), true)['entry']['restoredFrom']);
    }

    public function test_content_with_no_first_entry_that_was_edited_and_published_can_be_put_back_as_it_was_before_the_edit(): void
    {
        $component = $this->component('<p>New</p>');
        $iri = '/dummyhtmlcontent/' . $component->getId();
        $edit = $this->entry($iri, ChangeHistoryRecorder::UPDATE, ['html' => '<p>Old</p>'], ['html' => '<p>New</p>']);
        $publish = $this->entry($iri, ChangeHistoryRecorder::PUBLISH, ['html' => '<p>Old</p>'], ['html' => '<p>New</p>']);
        $this->entityManager->clear();

        foreach ([$edit, $publish] as $id) {
            self::assertSame('{"changes":{},"result":"live"}', $this->restore()->preview($id)->getContent());
            self::assertSame(['html' => ['now' => '<p>New</p>', 'restored' => '<p>Old</p>']], json_decode((string) $this->restore()->preview($id, true)->getContent(), true)['changes']);
        }
    }

    public function test_a_create_has_no_version_before_it(): void
    {
        $component = $this->component('<p>New</p>');
        $id = $this->entry('/dummyhtmlcontent/' . $component->getId(), ChangeHistoryRecorder::CREATE, null, ['html' => '<p>New</p>']);

        self::assertSame('{"changes":{},"result":"live"}', $this->restore()->preview($id)->getContent());
        foreach ([fn () => $this->restore()->preview($id, true), fn () => $this->restore()->restore($id, true)] as $call) {
            try {
                $call();
                self::fail('The state before a create was restored.');
            } catch (UnprocessableEntityHttpException $exception) {
                self::assertSame('A create has no version before it.', $exception->getMessage());
            }
        }
        self::assertSame([], $this->sent);
    }

    public function test_restoring_the_entry_below_a_restore_takes_the_restore_back(): void
    {
        $component = $this->component('<p>First</p>');
        $iri = '/dummyhtmlcontent/' . $component->getId();
        $this->entry($iri, ChangeHistoryRecorder::UPDATE, ['html' => null], ['html' => '<p>First</p>']);
        $second = $this->entry($iri, ChangeHistoryRecorder::UPDATE, ['html' => '<p>First</p>'], ['html' => '<p>Second</p>']);
        $this->entry($iri, ChangeHistoryRecorder::RESTORE, ['html' => '<p>Second</p>'], ['html' => '<p>First</p>']);
        $this->entityManager->clear();

        self::assertSame(['html' => ['now' => '<p>First</p>', 'restored' => '<p>Second</p>']], json_decode((string) $this->restore()->preview($second)->getContent(), true)['changes']);
    }

    public function test_a_field_kept_only_as_a_digest_or_no_longer_recorded_is_shown_and_never_written(): void
    {
        $component = $this->component('<p>Now</p>');
        $iri = '/dummyhtmlcontent/' . $component->getId();
        $omitted = [Snapshots::OMITTED => ['bytes' => 300000, 'sha256' => 'x']];
        $id = $this->entry($iri, ChangeHistoryRecorder::UPDATE, [], ['html' => $omitted, 'removedField' => 'x', 'uiComponent' => 'Wide']);
        $this->entityManager->clear();

        self::assertSame([
            'html' => ['now' => '<p>Now</p>', 'restored' => null, 'restorable' => false, 'reason' => 'omitted'],
            'removedField' => ['now' => null, 'restored' => null, 'restorable' => false, 'reason' => 'removed'],
            'uiComponent' => ['now' => null, 'restored' => 'Wide'],
        ], json_decode((string) $this->restore()->preview($id)->getContent(), true)['changes']);
        self::assertSame(200, $this->restore()->restore($id)->getStatusCode());
        self::assertSame('{"uiComponent":"Wide"}', $this->sent[0]->getContent());
    }

    public function test_a_field_kept_only_as_a_digest_is_left_out_when_it_has_not_changed(): void
    {
        $html = '<p>' . str_repeat('a', Snapshots::MAX_FIELD_BYTES) . '</p>';
        $component = $this->component($html);
        $id = $this->entry('/dummyhtmlcontent/' . $component->getId(), ChangeHistoryRecorder::UPDATE, [], ['html' => Snapshots::value($html)]);
        $this->entityManager->clear();

        self::assertSame('{"changes":{},"result":"live"}', $this->restore()->preview($id)->getContent());
    }

    public function test_a_field_whose_security_denies_the_caller_is_left_out_of_the_preview_and_the_restore(): void
    {
        $component = $this->component('<p>Now</p>');
        $id = $this->entry('/dummyhtmlcontent/' . $component->getId(), ChangeHistoryRecorder::UPDATE, [], ['html' => '<p>Then</p>', 'uiComponent' => 'Wide']);
        $secured = ['html' => ['security' => "is_granted('ROLE_READER')", 'securityPostDenormalize' => "is_granted('ROLE_WRITER')"]];
        $this->entityManager->clear();

        self::assertSame(['uiComponent'], array_keys(json_decode((string) $this->restore(fieldAccess: $this->fieldAccess($secured, ['ROLE_READER']))->preview($id)->getContent(), true)['changes']));
        self::assertSame(200, $this->restore(fieldAccess: $this->fieldAccess($secured, ['ROLE_READER']))->restore($id)->getStatusCode());
        self::assertSame('{"uiComponent":"Wide"}', $this->sent[0]->getContent());
        self::assertSame(['html', 'uiComponent'], array_keys(json_decode((string) $this->restore(fieldAccess: $this->fieldAccess($secured, ['ROLE_READER', 'ROLE_WRITER']))->preview($id)->getContent(), true)['changes']));
    }

    public function test_a_component_with_drafts_is_restored_into_its_draft_and_its_live_row_is_untouched(): void
    {
        [$published, $draft] = $this->publishedWithDraft(null);
        $id = $this->entry('/dummypublishablecomponent/' . $published->getId(), ChangeHistoryRecorder::PUBLISH, ['reference' => 'older'], ['reference' => 'first']);
        $alone = new DummyPublishableComponent();
        $alone->reference = 'live';
        $alone->setPublishedAt(new \DateTime('-1 day'));
        $this->entityManager->persist($alone);
        $this->entityManager->flush();
        $aloneVersion = $this->entry('/dummypublishablecomponent/' . $alone->getId(), ChangeHistoryRecorder::UPDATE, [], ['reference' => 'first']);
        $this->entityManager->clear();

        self::assertSame(['changes' => ['reference' => ['now' => 'draft', 'restored' => 'first']], 'result' => 'draft'], json_decode((string) $this->restore()->preview($id)->getContent(), true));
        self::assertSame(200, $this->restore()->restore($id)->getStatusCode());
        self::assertSame(200, $this->restore()->restore($aloneVersion)->getStatusCode());
        self::assertSame([
            ['/dummypublishablecomponent/' . $draft->getId(), '{"reference":"first"}', '"' . $draft->getResourceVersion() . '"'],
            ['/dummypublishablecomponent/' . $alone->getId(), '{"reference":"first"}', '"' . $alone->getResourceVersion() . '"'],
        ], array_map(static fn (Request $request): array => [$request->getPathInfo(), $request->getContent(), $request->headers->get('If-Match')], $this->sent));
    }

    public function test_a_schedule_puts_back_its_date_alone(): void
    {
        [$published, $draft] = $this->publishedWithDraft(null);
        $date = new \DateTimeImmutable('+2 days')->setTimezone(new \DateTimeZone('UTC'))->format(\DATE_ATOM);
        $id = $this->entry('/dummypublishablecomponent/' . $published->getId(), ChangeHistoryRecorder::SCHEDULE, ['reference' => 'live', 'publishedAt' => null], ['reference' => 'scheduled', 'publishedAt' => $date]);
        $this->entityManager->clear();

        self::assertSame(['changes' => ['publishedAt' => ['now' => null, 'restored' => $date]], 'result' => 'draft'], json_decode((string) $this->restore()->preview($id)->getContent(), true));
        self::assertSame('{"changes":{},"result":"draft"}', $this->restore()->preview($id, true)->getContent());
        self::assertSame(200, $this->restore()->restore($id)->getStatusCode());
        self::assertSame(['/dummypublishablecomponent/' . $draft->getId(), json_encode(['publishedAt' => $date])], [$this->sent[0]->getPathInfo(), $this->sent[0]->getContent()]);
    }

    public function test_a_route_version_puts_back_its_live_date_with_its_other_fields_but_a_component_version_never_does(): void
    {
        $route = $this->route(new \DateTimeImmutable('-1 day'));
        $routeVersion = $this->entry($route, ChangeHistoryRecorder::UPDATE, [], ['name' => 'older', 'liveAt' => null]);
        [$published] = $this->publishedWithDraft(null);
        $iri = '/dummypublishablecomponent/' . $published->getId();
        $componentVersion = $this->entry($iri, ChangeHistoryRecorder::UPDATE, [], ['reference' => 'first']);
        $this->entry($iri, ChangeHistoryRecorder::SCHEDULE, ['publishedAt' => null], ['publishedAt' => '2030-01-01T00:00:00+00:00']);
        $this->entityManager->clear();

        self::assertSame(['liveAt', 'name'], array_keys(json_decode((string) $this->restore()->preview($routeVersion)->getContent(), true)['changes']));
        self::assertSame(['reference'], array_keys(json_decode((string) $this->restore()->preview($componentVersion)->getContent(), true)['changes']));
    }

    public function test_a_reorder_puts_back_its_order_and_is_written_live(): void
    {
        $group = $this->group(null);
        $positions = [];
        foreach ([0, 1] as $sortValue) {
            $positions[] = $position = new ComponentPosition();
            $position->componentGroup = $group;
            $position->sortValue = $sortValue;
            $position->setCreatedAt(new \DateTimeImmutable())->setModifiedAt(new \DateTime());
            $group->addComponentPosition($position);
            $this->entityManager->persist($position);
        }
        $this->entityManager->flush();
        $order = array_map(static fn (ComponentPosition $position): string => '/componentposition/' . $position->getId(), $positions);
        $id = $this->entry('/componentgroup/' . $group->getId(), ChangeHistoryRecorder::REORDER, [ChangeHistoryRecorder::POSITIONS => $order], [ChangeHistoryRecorder::POSITIONS => array_reverse($order)]);
        $this->entityManager->clear();

        self::assertSame(['changes' => [ChangeHistoryRecorder::POSITIONS => ['now' => $order, 'restored' => array_reverse($order)]], 'result' => 'live'], json_decode((string) $this->restore()->preview($id)->getContent(), true));
        self::assertSame('{"changes":{},"result":"live"}', $this->restore()->preview($id, true)->getContent());
        self::assertSame(200, $this->restore()->restore($id)->getStatusCode());
        self::assertSame(['/componentgroup/' . $group->getId() . '/order', json_encode(['componentPositions' => array_reverse($order)])], [$this->sent[0]->getPathInfo(), $this->sent[0]->getContent()]);
    }

    public function test_a_move_back_to_a_group_that_is_gone_is_a_conflict(): void
    {
        $link = new DummyNavigationLink();
        $this->entityManager->persist($link);
        $position = $this->position($this->group(null), $link);
        $iri = '/componentposition/' . $position->getId();
        $other = $this->group(null);
        $moved = $this->entry($iri, ChangeHistoryRecorder::MOVE, [], ['componentGroup' => '/componentgroup/' . $other->getId()]);
        $gone = $this->entry($iri, ChangeHistoryRecorder::MOVE, [], ['componentGroup' => '/componentgroup/00000000-0000-4000-8000-000000000000']);
        $this->entityManager->clear();

        foreach ([$this->restore()->preview($gone), $this->restore()->restore($gone)] as $response) {
            self::assertSame([409, 'application/problem+json'], [$response->getStatusCode(), $response->headers->get('Content-Type')]);
            self::assertSame(['group_gone', ChangeHistoryRestore::PLACE_GONE], [json_decode((string) $response->getContent(), true)['reason'] ?? null, json_decode((string) $response->getContent(), true)['detail']]);
        }
        self::assertSame([], $this->sent);
        self::assertSame(200, $this->restore()->restore($moved)->getStatusCode());
        self::assertSame([$iri, json_encode(['componentGroup' => '/componentgroup/' . $other->getId()])], [$this->sent[0]->getPathInfo(), $this->sent[0]->getContent()]);
    }

    public function test_nothing_in_the_bin_is_restored_from_the_history(): void
    {
        $link = new DummyNavigationLink();
        $this->entityManager->persist($link);
        $position = $this->position($group = $this->group(null), $link);
        $entry = $this->entry('/componentposition/' . $position->getId(), ChangeHistoryRecorder::MOVE, [], ['componentGroup' => '/componentgroup/' . $group->getId()]);
        $position->bin(new \DateTimeImmutable());
        $this->entityManager->flush();
        $this->entityManager->clear();

        foreach ([$this->restore()->preview($entry), $this->restore()->restore($entry)] as $response) {
            $body = json_decode((string) $response->getContent(), true);
            self::assertSame([409, 'binned', ChangeHistoryRestore::IN_BIN, null], [$response->getStatusCode(), $body['reason'], $body['detail'], $body['current']]);
        }
        self::assertSame([], $this->sent);
    }

    public function test_a_version_of_a_resource_that_is_gone_is_a_conflict_and_a_delete_or_an_unknown_entry_has_no_version(): void
    {
        $gone = $this->entry('/dummyhtmlcontent/00000000-0000-4000-8000-000000000000', ChangeHistoryRecorder::UPDATE, [], ['html' => 'x']);
        $unknown = $this->entry('/unknown/1', ChangeHistoryRecorder::UPDATE, [], ['html' => 'x']);
        $delete = $this->entry('/dummyhtmlcontent/1', ChangeHistoryRecorder::DELETE, null, null);

        foreach ([$gone, $unknown] as $id) {
            foreach ([$this->restore()->restore($id), $this->restore()->preview($id)] as $response) {
                self::assertSame([409, 'gone', ChangeHistoryRestore::GONE, null], [$response->getStatusCode(), json_decode((string) $response->getContent(), true)['reason'] ?? null, json_decode((string) $response->getContent(), true)['detail'], json_decode((string) $response->getContent(), true)['current']]);
            }
        }
        try {
            $this->restore()->preview($delete);
            self::fail('A delete was previewed.');
        } catch (UnprocessableEntityHttpException $exception) {
            self::assertSame('A delete has no version to restore.', $exception->getMessage());
        }
        $this->expectException(NotFoundHttpException::class);
        $this->restore()->restore('00000000-0000-4000-8000-000000000000');
    }

    public function test_a_restore_that_loses_a_race_is_a_conflict_with_the_current_state_and_records_nothing(): void
    {
        $component = $this->component('<p>Now</p>');
        $id = $this->entry('/dummyhtmlcontent/' . $component->getId(), ChangeHistoryRecorder::UPDATE, [], ['html' => '<p>Then</p>']);
        $this->entityManager->clear();
        $this->isConflict = true;

        $response = $this->restore()->restore($id);

        self::assertSame([409, 'changed', ChangeHistoryRestore::RACE, ['html' => '<p>Now</p>']], [$response->getStatusCode(), json_decode((string) $response->getContent(), true)['reason'] ?? null, json_decode((string) $response->getContent(), true)['detail'], json_decode((string) $response->getContent(), true)['current']]);
        self::assertCount(1, $this->rows());
    }

    public function test_a_refused_write_is_answered_as_it_was_and_records_nothing(): void
    {
        $component = $this->component('<p>Now</p>');
        $id = $this->entry('/dummyhtmlcontent/' . $component->getId(), ChangeHistoryRecorder::UPDATE, [], ['html' => '<p>Then</p>']);
        $this->entityManager->clear();
        $this->refusal = new Response('{"status":422}', 422);

        $response = $this->restore()->restore($id);

        self::assertSame([422, '{"status":422}', 'no-store, private'], [$response->getStatusCode(), $response->getContent(), $response->headers->get('Cache-Control')]);
        self::assertCount(1, $this->rows());
    }

    public function test_a_listener_refusing_a_restore_stops_it_before_anything_is_sent_or_recorded_and_a_preview_asks_no_listener(): void
    {
        $component = $this->component('<p>Now</p>');
        $id = $this->entry('/dummyhtmlcontent/' . $component->getId(), ChangeHistoryRecorder::UPDATE, [], ['html' => '<p>Then</p>']);
        $this->entityManager->clear();
        $events = [];
        $eventDispatcher = new EventDispatcher();
        $eventDispatcher->addListener(ChangeHistoryRestoreEvent::class, static function (ChangeHistoryRestoreEvent $event) use (&$events): void {
            $events[] = $event;
            throw new AccessDeniedHttpException('Refused.');
        });
        $restore = $this->restore(eventDispatcher: $eventDispatcher);

        self::assertSame(200, $restore->preview($id)->getStatusCode());
        self::assertSame([], $events);
        try {
            $restore->restore($id);
            self::fail('The restore ran.');
        } catch (AccessDeniedHttpException $exception) {
            self::assertSame('Refused.', $exception->getMessage());
        }

        self::assertSame([], $this->sent);
        self::assertCount(1, $this->rows());
        self::assertCount(1, $events);
        self::assertInstanceOf(DummyHtmlContent::class, $events[0]->resource);
        self::assertSame([(string) $component->getId(), ['html' => '<p>Then</p>'], false], [(string) $events[0]->resource->getId(), $events[0]->write, $events[0]->isDate]);
        self::assertSame($events[0]->resource, $events[0]->target);
    }

    public function test_a_restore_with_no_listener_holds_no_caller_to_the_assistant_rules(): void
    {
        $component = $this->component('<p>Now</p>');
        $id = $this->entry('/dummyhtmlcontent/' . $component->getId(), ChangeHistoryRecorder::UPDATE, [], ['html' => '<p>Then</p>']);
        $this->entityManager->clear();
        $this->tokenStorage->setToken(new AssistantToken(new InMemoryUser('admin', null, ['ROLE_CMS_ADMIN']), 'mcp', ['ROLE_CMS_ADMIN']));

        self::assertSame(200, $this->restore(eventDispatcher: new EventDispatcher())->restore($id)->getStatusCode());
        self::assertCount(1, $this->sent);
    }

    public function test_an_assistant_is_held_to_the_publishable_checks(): void
    {
        [$published] = $this->publishedWithDraft(null);
        $id = $this->entry('/dummypublishablecomponent/' . $published->getId(), ChangeHistoryRecorder::UPDATE, [], ['reference' => 'first']);
        $this->entityManager->clear();
        $this->tokenStorage->setToken(new AssistantToken(new InMemoryUser('admin', null, ['ROLE_CMS_ADMIN']), 'mcp', ['ROLE_CMS_ADMIN']));
        $liveChanges = new LiveChanges($this->tokenStorage, $this->publishableStatusChecker(), true);

        try {
            $this->restore($liveChanges, isGranted: false)->restore($id);
            self::fail('The restore ran.');
        } catch (AccessDeniedHttpException $exception) {
            self::assertStringContainsString('You may not edit drafts of this component', $exception->getMessage());
        }
        self::assertSame([], $this->sent);
        self::assertSame(200, $this->restore($liveChanges)->restore($id)->getStatusCode());
    }

    public function test_an_assistant_without_the_live_permission_restores_into_a_draft_but_not_live_content_or_a_date(): void
    {
        $component = $this->component('<p>Now</p>');
        $live = $this->entry('/dummyhtmlcontent/' . $component->getId(), ChangeHistoryRecorder::UPDATE, [], ['html' => '<p>Then</p>']);
        [$published] = $this->publishedWithDraft(null);
        $draft = $this->entry('/dummypublishablecomponent/' . $published->getId(), ChangeHistoryRecorder::UPDATE, [], ['reference' => 'first']);
        $schedule = $this->entry('/dummypublishablecomponent/' . $published->getId(), ChangeHistoryRecorder::SCHEDULE, [], ['publishedAt' => '2030-01-01T00:00:00+00:00']);
        $this->entityManager->clear();
        $this->tokenStorage->setToken(new AssistantToken(new InMemoryUser('admin', null, ['ROLE_CMS_ADMIN']), 'mcp', ['ROLE_CMS_ADMIN']));
        $liveChanges = new LiveChanges($this->tokenStorage, $this->publishableStatusChecker(), true);

        foreach ([$live, $schedule] as $id) {
            try {
                $this->restore($liveChanges)->restore($id);
                self::fail('The live restore ran.');
            } catch (AccessDeniedHttpException $exception) {
                self::assertStringContainsString('This needs the permission to make live changes', $exception->getMessage());
            }
        }
        self::assertSame(200, $this->restore($liveChanges)->restore($draft)->getStatusCode());
        $this->tokenStorage->getToken()->setAttribute(AssistantToken::LIVE_CHANGES, true);
        self::assertSame(200, $this->restore($liveChanges)->restore($live)->getStatusCode());
        self::assertSame(200, $this->restore($liveChanges)->restore($schedule)->getStatusCode());
        self::assertCount(3, $this->sent);
    }

    /**
     * @return iterable<string, array{string, array<string, mixed>, bool}>
     */
    public static function restoredStates(): iterable
    {
        yield 'nothing that changes who sees the page' => ['page', ['title' => 'Before'], true];
        yield 'a parent page' => ['page', ['parentPage' => 'other-page'], false];
        yield 'reachable without a route' => ['page', ['isReachableWithoutRoute' => true], false];
        yield 'not reachable without a route, as now' => ['page', ['isReachableWithoutRoute' => false], true];
        yield 'no route, as now' => ['page', ['route' => null], true];
        yield 'a draft route' => ['page', ['route' => 'draft-route'], true];
        yield 'a live route' => ['page', ['route' => 'live-route'], false];
        yield 'a scheduled route' => ['page', ['route' => 'scheduled-route'], false];
        yield 'a route that is gone' => ['page', ['route' => '/route/00000000-0000-4000-8000-000000000000'], false];
        yield 'a route address that names no resource' => ['page', ['route' => '/unknown/00000000-0000-4000-8000-000000000000'], false];
        yield 'another group visitors cannot see' => ['position', ['componentGroup' => 'other-hidden-group'], true];
        yield 'a group placed nowhere' => ['position', ['componentGroup' => 'unowned-group'], false];
        yield 'no group' => ['position', ['componentGroup' => null], true];
        yield 'a component field called route' => ['link', ['route' => 'live-route'], true];
        yield 'a page field called componentGroup' => ['page', ['componentGroup' => 'unowned-group'], true];
    }

    /**
     * @param array<string, mixed> $version
     */
    #[DataProvider('restoredStates')]
    public function test_an_assistant_without_live_changes_restores_only_into_a_state_visitors_cannot_see(string $resource, array $version, bool $isAllowed): void
    {
        $page = $this->hiddenPage('hidden');
        $hiddenGroup = $this->group($page);
        $link = new DummyNavigationLink();
        $this->entityManager->persist($link);
        $position = $this->position($hiddenGroup, $link);
        $iris = [
            'draft-route' => $this->route(null),
            'live-route' => $this->route(new \DateTimeImmutable('-1 day')),
            'scheduled-route' => $this->route(new \DateTimeImmutable('+1 day')),
            'other-page' => '/page/' . $this->hiddenPage('other')->getId(),
            'other-hidden-group' => '/componentgroup/' . $this->group($page)->getId(),
            'unowned-group' => '/componentgroup/' . $this->group(null)->getId(),
        ];
        $version = array_map(static fn (mixed $value): mixed => \is_string($value) ? $iris[$value] ?? $value : $value, $version);
        $iri = ['page' => '/page/' . $page->getId(), 'position' => '/componentposition/' . $position->getId(), 'link' => '/dummynavigationlink/' . $link->getId()][$resource];
        $id = $this->entry($iri, ChangeHistoryRecorder::UPDATE, [], $version);
        $this->entityManager->clear();
        $this->tokenStorage->setToken(new AssistantToken(new InMemoryUser('admin', null, ['ROLE_CMS_ADMIN']), 'mcp', ['ROLE_CMS_ADMIN']));

        try {
            self::assertSame(200, $this->restore(new LiveChanges($this->tokenStorage, $this->publishableStatusChecker(), true), hiddenContentChecker: $this->hiddenContentChecker())->restore($id)->getStatusCode());
            self::assertTrue($isAllowed, 'The restore ran.');
        } catch (AccessDeniedHttpException $exception) {
            self::assertFalse($isAllowed, $exception->getMessage());
            self::assertStringContainsString('This needs the permission to make live changes', $exception->getMessage());
        }
    }

    /**
     * @return iterable<string, array{?string, bool}>
     */
    public static function scheduledDrafts(): iterable
    {
        yield 'a draft scheduled to be published' => ['+1 day', true];
        yield 'a row never published that is scheduled to go public' => ['+1 day', false];
    }

    #[DataProvider('scheduledDrafts')]
    public function test_an_assistant_never_restores_into_content_scheduled_to_go_public(string $publishedAt, bool $hasPublishedVersion): void
    {
        if ($hasPublishedVersion) {
            [$component] = $this->publishedWithDraft(new \DateTimeImmutable($publishedAt));
        } else {
            $component = new DummyPublishableComponent();
            $component->reference = 'scheduled';
            $component->setPublishedAt(new \DateTime($publishedAt));
            $this->entityManager->persist($component);
            $this->entityManager->flush();
        }
        $id = $this->entry('/dummypublishablecomponent/' . $component->getId(), ChangeHistoryRecorder::UPDATE, [], ['reference' => 'first']);
        $this->entityManager->clear();
        $this->tokenStorage->setToken(new AssistantToken(new InMemoryUser('admin', null, ['ROLE_CMS_ADMIN']), 'mcp', ['ROLE_CMS_ADMIN']));

        try {
            $this->restore(new LiveChanges($this->tokenStorage, $this->publishableStatusChecker(), true))->restore($id);
            self::fail('The restore ran.');
        } catch (AccessDeniedHttpException $exception) {
            self::assertStringContainsString('This component is scheduled to be published', $exception->getMessage());
        }
        self::assertSame([], $this->sent);
        $this->tokenStorage->setToken(new UsernamePasswordToken(new InMemoryUser('admin', null, ['ROLE_CMS_ADMIN']), 'main', ['ROLE_CMS_ADMIN']));
        self::assertSame(200, $this->restore(new LiveChanges($this->tokenStorage, $this->publishableStatusChecker(), true))->restore($id)->getStatusCode());
    }

    public function test_a_call_at_the_mcp_endpoint_is_held_to_the_assistant_rules_without_an_assistant_token(): void
    {
        $component = $this->component('<p>Now</p>');
        $live = $this->entry('/dummyhtmlcontent/' . $component->getId(), ChangeHistoryRecorder::UPDATE, [], ['html' => '<p>Then</p>']);
        [$published] = $this->publishedWithDraft(null);
        $draft = $this->entry('/dummypublishablecomponent/' . $published->getId(), ChangeHistoryRecorder::UPDATE, [], ['reference' => 'first']);
        $this->entityManager->clear();
        $this->tokenStorage->setToken(new UsernamePasswordToken(new InMemoryUser('admin', null, ['ROLE_CMS_ADMIN']), 'main', ['ROLE_CMS_ADMIN']));
        $liveChanges = new LiveChanges($this->tokenStorage, $this->publishableStatusChecker(), true);
        $atEndpoint = new RequestStack();
        $atEndpoint->push(new Request(attributes: ['_route' => ToolGate::ENDPOINT_ROUTE]));

        try {
            $this->restore($liveChanges, requestStack: $atEndpoint)->restore($live);
            self::fail('The live restore ran.');
        } catch (AccessDeniedHttpException $exception) {
            self::assertStringContainsString('This needs the permission to make live changes', $exception->getMessage());
        }
        self::assertSame([], $this->sent);
        self::assertSame(200, $this->restore($liveChanges, requestStack: $atEndpoint)->restore($draft)->getStatusCode());
        self::assertSame(200, $this->restore($liveChanges)->restore($live)->getStatusCode());
        self::assertCount(2, $this->sent);
    }

    public function test_the_write_of_a_restore_a_tool_called_is_read_as_a_tool_and_passes_a_refused_listing_on(): void
    {
        $component = $this->component('<p>Now</p>');
        $id = $this->entry('/dummyhtmlcontent/' . $component->getId(), ChangeHistoryRecorder::UPDATE, [], ['html' => '<p>Then</p>']);
        $this->entityManager->clear();
        $this->refusedListing = '/users';
        $toolCall = new RequestStack();
        $toolCall->push($main = new Request(attributes: ['_route' => ToolGate::ENDPOINT_ROUTE]));
        ToolRequest::mark($main, $action = new Request());
        $toolCall->push($action);
        $this->tokenStorage->setToken(new AssistantToken(new InMemoryUser('admin', null, ['ROLE_CMS_ADMIN']), 'mcp', ['ROLE_CMS_ADMIN']));
        $this->tokenStorage->getToken()->setAttribute(AssistantToken::LIVE_CHANGES, true);

        self::assertSame(200, $this->restore(new LiveChanges($this->tokenStorage, $this->publishableStatusChecker(), true), requestStack: $toolCall)->restore($id)->getStatusCode());
        self::assertTrue(ToolRequest::isReadByTool($this->sent[0]));
        self::assertSame('/users', ToolRequest::getRefusedListing($action));

        $this->tokenStorage->setToken(new UsernamePasswordToken(new InMemoryUser('admin', null, ['ROLE_CMS_ADMIN']), 'main', ['ROLE_CMS_ADMIN']));
        $admin = new RequestStack();
        $admin->push($adminRequest = new Request());
        self::assertSame(200, $this->restore(requestStack: $admin)->restore($id)->getStatusCode());
        self::assertFalse(ToolRequest::isReadByTool($this->sent[1]));
        self::assertNull(ToolRequest::getRefusedListing($adminRequest));
    }

    public function test_an_assistant_never_restores_a_listing_of_anything_but_site_content(): void
    {
        $listing = (new Collection())->setResourceIri('/_/pages');
        $this->entityManager->persist($listing);
        $this->entityManager->flush();
        $id = $this->entry('/collection/' . $listing->getId(), ChangeHistoryRecorder::UPDATE, [], ['resourceIri' => '/users']);
        $this->entityManager->clear();
        $iriResolver = $this->contentIriResolver();
        $this->tokenStorage->setToken(new AssistantToken(new InMemoryUser('admin', null, ['ROLE_CMS_ADMIN']), 'mcp', ['ROLE_CMS_ADMIN']));
        $this->tokenStorage->getToken()->setAttribute(AssistantToken::LIVE_CHANGES, true);
        $liveChanges = new LiveChanges($this->tokenStorage, $this->publishableStatusChecker(), true);

        try {
            $this->restore($liveChanges, iriResolver: $iriResolver)->restore($id);
            self::fail('The restore ran.');
        } catch (AccessDeniedHttpException $exception) {
            self::assertStringContainsString('resourceIri: "/users" does not list site content', $exception->getMessage());
        }
        self::assertSame([], $this->sent);
        $this->tokenStorage->setToken(new UsernamePasswordToken(new InMemoryUser('admin', null, ['ROLE_CMS_ADMIN']), 'main', ['ROLE_CMS_ADMIN']));
        self::assertSame(200, $this->restore($liveChanges, iriResolver: $iriResolver)->restore($id)->getStatusCode());
    }

    /**
     * @return iterable<string, array{?string, bool}>
     */
    public static function positionComponents(): iterable
    {
        yield 'another component in place of the one there now' => ['other', false];
        yield 'a component into a position that is empty now' => [null, true];
    }

    #[DataProvider('positionComponents')]
    public function test_an_assistant_without_live_changes_never_takes_a_component_out_of_its_place(?string $now, bool $isAllowed): void
    {
        $group = $this->group($this->hiddenPage('hidden'));
        $placed = new DummyNavigationLink();
        $restored = new DummyNavigationLink();
        $this->entityManager->persist($placed);
        $this->entityManager->persist($restored);
        $position = $this->position($group, $placed);
        if (null === $now) {
            $position->component = null;
            $this->entityManager->flush();
        }
        $id = $this->entry('/componentposition/' . $position->getId(), ChangeHistoryRecorder::UPDATE, [], ['component' => '/dummynavigationlink/' . $restored->getId()]);
        $this->entityManager->clear();
        $this->tokenStorage->setToken(new AssistantToken(new InMemoryUser('admin', null, ['ROLE_CMS_ADMIN']), 'mcp', ['ROLE_CMS_ADMIN']));
        $liveChanges = new LiveChanges($this->tokenStorage, $this->publishableStatusChecker(), true);

        try {
            self::assertSame(200, $this->restore($liveChanges, hiddenContentChecker: $this->hiddenContentChecker())->restore($id)->getStatusCode());
            self::assertTrue($isAllowed, 'The restore ran.');
        } catch (AccessDeniedHttpException $exception) {
            self::assertFalse($isAllowed, $exception->getMessage());
            self::assertStringContainsString('This needs the permission to make live changes', $exception->getMessage());
            $this->tokenStorage->getToken()->setAttribute(AssistantToken::LIVE_CHANGES, true);
            self::assertSame(200, $this->restore($liveChanges, hiddenContentChecker: $this->hiddenContentChecker())->restore($id)->getStatusCode());
        }
    }

    /**
     * @return iterable<string, array{?bool, bool}>
     */
    public static function pageLayouts(): iterable
    {
        yield 'a layout another page still uses' => [true, true];
        yield 'a layout no other page uses' => [false, false];
        yield 'no layout' => [null, true];
    }

    #[DataProvider('pageLayouts')]
    public function test_an_assistant_without_live_changes_never_leaves_a_layout_on_no_page(?bool $isShared, bool $isAllowed): void
    {
        $page = $this->hiddenPage('hidden');
        $restored = $this->layout('restored');
        if (null !== $isShared) {
            $page->layout = $this->layout('current');
            if ($isShared) {
                $this->hiddenPage('other')->layout = $page->layout;
            }
            $this->entityManager->flush();
        }
        $id = $this->entry('/page/' . $page->getId(), ChangeHistoryRecorder::UPDATE, [], ['layout' => '/layout/' . $restored->getId()]);
        $this->entityManager->clear();
        $this->tokenStorage->setToken(new AssistantToken(new InMemoryUser('admin', null, ['ROLE_CMS_ADMIN']), 'mcp', ['ROLE_CMS_ADMIN']));
        $liveChanges = new LiveChanges($this->tokenStorage, $this->publishableStatusChecker(), true);

        try {
            self::assertSame(200, $this->restore($liveChanges, hiddenContentChecker: $this->hiddenContentChecker())->restore($id)->getStatusCode());
            self::assertTrue($isAllowed, 'The restore ran.');
        } catch (AccessDeniedHttpException $exception) {
            self::assertFalse($isAllowed, $exception->getMessage());
            self::assertStringContainsString('This needs the permission to make live changes', $exception->getMessage());
            $this->tokenStorage->getToken()->setAttribute(AssistantToken::LIVE_CHANGES, true);
            self::assertSame(200, $this->restore($liveChanges, hiddenContentChecker: $this->hiddenContentChecker())->restore($id)->getStatusCode());
        }
    }

    public function test_a_version_of_another_item_that_had_the_same_address_is_never_restored(): void
    {
        $component = $this->component('<p>Now</p>');
        $iri = '/dummyhtmlcontent/' . $component->getId();
        $other = '00000000-0000-4000-8000-000000000001';
        $previous = $this->entry($iri, ChangeHistoryRecorder::UPDATE, [], ['html' => '<p>Another item</p>'], $other);
        $own = $this->entry($iri, ChangeHistoryRecorder::UPDATE, [], [], (string) $component->getId());
        $this->entry($iri, ChangeHistoryRecorder::UPDATE, ['uiComponent' => 'Before'], ['uiComponent' => null], (string) $component->getId());
        $this->entityManager->clear();

        foreach ([$this->restore()->preview($previous), $this->restore()->restore($previous)] as $response) {
            self::assertSame(409, $response->getStatusCode());
            self::assertSame(['reason' => 'address_reused', 'detail' => ChangeHistoryRestore::OTHER_ITEM, 'current' => null], array_intersect_key(json_decode((string) $response->getContent(), true), ['reason' => true, 'detail' => true, 'current' => true]));
        }
        self::assertSame([], $this->sent);

        self::assertSame(200, $this->restore()->restore($own)->getStatusCode());
        self::assertSame('{"uiComponent":"Before"}', $this->sent[0]->getContent());
    }

    public function test_a_restore_reads_versions_in_pages_and_stops_once_every_field_is_known(): void
    {
        $component = $this->component('<p>Now</p>');
        $iri = '/dummyhtmlcontent/' . $component->getId();
        $created = array_fill_keys($this->snapshots()->properties(DummyHtmlContent::class), null);
        $this->entry($iri, ChangeHistoryRecorder::CREATE, null, ['html' => '<p>0</p>'] + $created);
        $first = $this->entry($iri, ChangeHistoryRecorder::UPDATE, ['html' => '<p>0</p>'], ['html' => '<p>1</p>']);
        for ($index = 2; $index <= 2 * ChangeHistoryReader::VERSION_PAGE; ++$index) {
            $this->entry($iri, ChangeHistoryRecorder::UPDATE, ['html' => '<p>' . ($index - 1) . '</p>'], ['html' => '<p>' . $index . '</p>']);
        }
        $this->entityManager->clear();
        QueryCountingMiddleware::reset();

        $response = $this->restore()->preview($first);

        self::assertSame(['now' => '<p>Now</p>', 'restored' => '<p>1</p>'], json_decode((string) $response->getContent(), true)['changes']['html']);
        [, $table] = $this->repository()->table();
        $reads = array_values(array_filter(QueryCountingMiddleware::queriesOnTable($table), static fn (string $sql): bool => str_contains($sql, 'after_data')));
        self::assertCount(1, $reads, implode("\n", $reads));
        self::assertMatchesRegularExpression('/LIMIT ' . ChangeHistoryReader::VERSION_PAGE . '\b/', $reads[0]);
    }

    private function position(ComponentGroup $group, DummyNavigationLink $component): ComponentPosition
    {
        $position = new ComponentPosition();
        $position->setComponentGroup($group);
        $position->setComponent($component);
        $position->sortValue = 0;
        $position->setCreatedAt(new \DateTimeImmutable())->setModifiedAt(new \DateTime());
        $group->addComponentPosition($position);
        $this->entityManager->persist($position);
        $this->entityManager->flush();

        return $position;
    }

    private function hiddenPage(string $reference): Page
    {
        $page = new Page();
        $page->reference = $reference;
        $page->isTemplate = false;
        $page->uiComponent = 'CwaPagePrimary';
        $page->setCreatedAt(new \DateTimeImmutable())->setModifiedAt(new \DateTime());
        $this->entityManager->persist($page);
        $this->entityManager->flush();

        return $page;
    }

    private function layout(string $reference): Layout
    {
        $layout = new Layout();
        $layout->reference = $reference;
        $layout->uiComponent = 'CwaLayoutPrimary';
        $layout->setCreatedAt(new \DateTimeImmutable())->setModifiedAt(new \DateTime());
        $this->entityManager->persist($layout);
        $this->entityManager->flush();

        return $layout;
    }

    private function route(?\DateTimeImmutable $liveAt): string
    {
        $route = (new Route())->setPath('/' . bin2hex(random_bytes(4)));
        $route->setName($route->getPath());
        $route->setLiveAt($liveAt);
        $route->setCreatedAt(new \DateTimeImmutable())->setModifiedAt(new \DateTime());
        $this->entityManager->persist($route);
        $this->entityManager->flush();

        return '/route/' . $route->getId();
    }

    private function group(?Page $page): ComponentGroup
    {
        $group = new ComponentGroup();
        $group->reference = bin2hex(random_bytes(4));
        $group->location = $group->reference;
        $group->setCreatedAt(new \DateTimeImmutable())->setModifiedAt(new \DateTime());
        if (null !== $page) {
            $group->addPage($page);
        }
        $this->entityManager->persist($group);
        $this->entityManager->flush();

        return $group;
    }

    private function hiddenContentChecker(): HiddenContentChecker
    {
        $metadataProvider = $this->createStub(PageDataMetadataProvider::class);
        $metadataProvider->method('createAll')->willReturn([]);
        $componentRelations = new ComponentRelations($this->registry, $this->publishableAttributeReader);
        $pageDataProvider = new PageDataProvider(new RequestStack(), $this->createStub(RouteRepository::class), $this->createStub(IriConverterInterface::class), $metadataProvider, new AbstractPageDataRepository($this->registry), $this->createStub(Security::class));

        return new HiddenContentChecker($this->registry, new ComponentPlacements($this->registry, $componentRelations, $pageDataProvider, new PublishableAttributeReader($this->registry)), $componentRelations, new PublishableComponents($this->statusChecker()));
    }

    private function restore(?LiveChanges $liveChanges = null, ?FieldAccess $fieldAccess = null, bool $isGranted = true, ?HiddenContentChecker $hiddenContentChecker = null, ?RequestStack $requestStack = null, ?ContentIriResolver $iriResolver = null, ?EventDispatcher $eventDispatcher = null): ChangeHistoryRestore
    {
        $iriConverter = $this->iriConverter();
        $resolving = $this->createStub(IriConverterInterface::class);
        $resolving->method('getIriFromResource')->willReturnCallback($iriConverter->getIriFromResource(...));
        $resolving->method('getResourceFromIri')->willReturnCallback(function (string $iri): object {
            $classes = ['dummyhtmlcontent' => DummyHtmlContent::class, 'dummypublishablecomponent' => DummyPublishableComponent::class, 'componentgroup' => ComponentGroup::class, 'page' => Page::class, 'route' => Route::class, 'componentposition' => ComponentPosition::class, 'collection' => Collection::class, 'dummynavigationlink' => DummyNavigationLink::class, 'dummyimagecomponent' => DummyImageComponent::class];
            $parts = explode('/', $iri);
            $class = $classes[$parts[1]] ?? throw new ItemNotFoundException();

            return $this->entityManager->getReference($class, \Ramsey\Uuid\Uuid::fromString($parts[2]));
        });
        $kernel = $this->createStub(HttpKernelInterface::class);
        $kernel->method('handle')->willReturnCallback(function (Request $request): Response {
            $this->sent[] = $request;
            if ($this->isConflict) {
                throw new ResourceVersionConflictException();
            }
            if (null !== $this->refusedListing) {
                ToolRequest::refuseListing($request, $this->refusedListing);
            }

            return $this->refusal ?? new Response(json_encode(['@id' => $request->getPathInfo()]));
        });
        $urlGenerator = $this->createStub(UrlGeneratorInterface::class);
        $urlGenerator->method('generate')->willReturnCallback(static fn (string $name, array $parameters): string => '/_/change_history_entries/' . $parameters['id']);
        $snapshots = new Snapshots($this->registry, $resolving, $this->recordedFields());
        $recorder = new ChangeHistoryRecorder($snapshots, $this->writer(), $this->publishableAttributeReader, $this->tokenStorage, new RequestStack(), new RequestedDeletions(), $this->uploadableFileManager());
        $requestStack ??= new RequestStack();
        if (null === $eventDispatcher) {
            $eventDispatcher = new EventDispatcher();
            $eventDispatcher->addListener(ChangeHistoryRestoreEvent::class, new AssistantRestoreGuard(
                new AssistantContext($requestStack, $this->tokenStorage),
                $this->registry,
                $resolving,
                $this->publishableAttributeReader,
                $liveChanges ?? new LiveChanges($this->tokenStorage, $this->publishableStatusChecker(), false),
                $hiddenContentChecker ?? $this->hiddenContentChecker(),
                new ComponentFields($this->registry, $this->publishableAttributeReader, new UploadableAttributeReader($this->registry, true), $this->propertyMetadataFactory(), $this->createStub(PageDataMetadataFactoryInterface::class)),
                new PublishableComponents($this->statusChecker($isGranted ? ['ROLE_CMS_ADMIN', 'ROLE_USER'] : [])),
                $iriResolver ?? $this->contentIriResolver(),
            ));
        }

        return new ChangeHistoryRestore(
            new ChangeHistoryReader($this->repository(), $this->contributorRepository(), $this->registry, $resolving, $urlGenerator, User::class, $fieldAccess ?? $this->fieldAccess(), $this->statusChecker()),
            $snapshots,
            $fieldAccess ?? $this->fieldAccess(),
            $recorder,
            $this->registry,
            $resolving,
            $this->publishableAttributeReader,
            new UploadableAttributeReader($this->registry, true),
            new SubRequestKernel(new ToolSubRequestKernel($kernel, $requestStack)),
            $requestStack,
            $eventDispatcher,
        );
    }

    private function contentIriResolver(): ContentIriResolver
    {
        $router = $this->createStub(RouterInterface::class);
        $router->method('match')->willReturnCallback(static fn (string $path): array => ['_api_resource_class' => ['/users' => User::class, '/_/pages' => Page::class][$path] ?? throw new ResourceNotFoundException()]);

        return new ContentIriResolver(new ApiResourceRouteFinder($router), $this->createStub(IriConverterInterface::class), $this->createStub(ResourceNameCollectionFactoryInterface::class), $this->createStub(ResourceMetadataCollectionFactoryInterface::class));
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

    public function test_a_restore_is_labelled_with_the_name_it_restores(): void
    {
        $page = $this->hiddenPage('trial');
        $page->setTitle('Trial B');
        $this->entityManager->flush();
        $iri = '/page/' . $page->getId();
        $version = $this->entry($iri, ChangeHistoryRecorder::UPDATE, ['title' => null], ['title' => 'Trial A'], class: Page::class);
        $this->entry($iri, ChangeHistoryRecorder::UPDATE, ['title' => 'Trial A'], ['title' => 'Trial B'], class: Page::class);
        $this->entityManager->clear();

        $body = json_decode((string) $this->restore()->restore($version)->getContent(), true);

        self::assertSame(['restore', 'Trial A'], [$body['entry']['kind'], $body['entry']['label']]);
    }

    /**
     * @param array<string, mixed>|null $before
     * @param array<string, mixed>|null $after
     */
    private function entry(string $iri, string $kind, ?array $before, ?array $after, ?string $resourceId = null, string $class = DummyHtmlContent::class): string
    {
        $this->writer()->write([['resourceIri' => $iri, 'resourceClass' => $class, 'kind' => $kind, 'label' => null, 'before' => $before, 'after' => $after, 'resourceId' => $resourceId]], self::CONSOLE, false);
        [$connection, $table, $columns] = $this->repository()->table();

        return strtolower((string) $connection->fetchOne(\sprintf('SELECT %s FROM %s ORDER BY %s DESC', $columns['id'], $table, $columns['sequence'])));
    }

    private function propertyMetadataFactory(): PropertyMetadataFactoryInterface
    {
        $factory = $this->createStub(PropertyMetadataFactoryInterface::class);
        $factory->method('create')->willReturn(new ApiProperty());

        return $factory;
    }
}
