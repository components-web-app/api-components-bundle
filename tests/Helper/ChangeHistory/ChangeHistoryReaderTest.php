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

use ApiPlatform\Metadata\Exception\InvalidArgumentException;
use ApiPlatform\Metadata\Exception\ItemNotFoundException;
use ApiPlatform\Metadata\IriConverterInterface;
use Cwa\ApiBundle\Helper\ChangeHistory\ChangeHistoryReader;
use Cwa\ApiBundle\Helper\ChangeHistory\ChangeHistoryRecorder;
use Cwa\ApiBundle\Helper\ChangeHistory\FieldAccess;
use Cwa\ApiBundle\Helper\ChangeHistory\Snapshots;
use Cwa\ApiBundle\Mcp\SignIn\Security\AssistantToken;
use Cwa\ApiBundle\Mcp\ToolChangeHistoryReader;
use Cwa\ApiBundle\Mcp\ToolRequest;
use Cwa\ApiBundle\Tests\Functional\TestBundle\Doctrine\QueryCountingMiddleware;
use Cwa\ApiBundle\Tests\Functional\TestBundle\Entity\DummyHtmlContent;
use Cwa\ApiBundle\Tests\Functional\TestBundle\Entity\DummyPublishableWithSecurityGroups;
use Cwa\ApiBundle\Tests\Functional\TestBundle\Entity\User;
use PHPUnit\Framework\TestCase;
use Ramsey\Uuid\Uuid;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorage;

final class ChangeHistoryReaderTest extends TestCase
{
    use ChangeHistoryDatabaseTrait;

    private const array CONSOLE = ['userId' => null, 'username' => null, 'agentId' => null, 'agentName' => null];

    protected function setUp(): void
    {
        $this->setUpChangeHistoryDatabase();
    }

    public function test_an_entry_names_its_resource_user_and_assistant_and_says_whether_it_can_be_restored(): void
    {
        $user = $this->user();
        $this->writer()->write([self::change('/a', ChangeHistoryRecorder::UPDATE, DummyHtmlContent::class, ['x' => 1], ['x' => 2])], ['userId' => (string) $user->getId(), 'username' => 'editor', 'agentId' => 'connection', 'agentName' => 'Claude'], false);

        [$entry] = $this->reader()->list(null, null, null, 1)['entries'];

        self::assertSame([
            '@id' => '/_/change_history_entries/' . $entry['id'],
            'id' => $entry['id'],
            'resource' => '/a',
            'resourceType' => 'DummyHtmlContent',
            'kind' => 'update',
            'label' => 'Label',
            'user' => ['@id' => '/user/' . $user->getId(), 'username' => 'editor'],
            'agent' => ['id' => 'connection', 'name' => 'Claude'],
            'contributors' => [],
            'changeCount' => 1,
            'createdAt' => '2026-12-01T12:00:00+00:00',
            'modifiedAt' => '2026-12-01T12:00:00+00:00',
            'before' => ['x' => 1],
            'after' => ['x' => 2],
            'restoredFrom' => null,
            'canRestore' => true,
        ], $entry);
        self::assertSame($entry, $this->reader()->find($entry['id']));
        self::assertNull($this->reader()->find('00000000-0000-4000-8000-000000000000'));
    }

    public function test_a_change_from_the_console_or_by_a_deleted_user_still_reads(): void
    {
        $this->writer()->write([self::change('/console', ChangeHistoryRecorder::UPDATE, DummyHtmlContent::class, [], [])], self::CONSOLE, false);
        $this->writer()->write([self::change('/named', ChangeHistoryRecorder::UPDATE, DummyHtmlContent::class, [], [])], ['username' => 'gone'] + self::CONSOLE, false);

        self::assertSame([['@id' => null, 'username' => 'gone'], null], array_column($this->reader()->list(null, null, null, 1)['entries'], 'user'));
        self::assertSame(['DummyHtmlContent', 'DummyHtmlContent'], array_column($this->reader()->list(null, null, null, 1)['entries'], 'resourceType'));
    }

    public function test_every_version_but_a_delete_and_a_bin_can_be_restored(): void
    {
        foreach (ChangeHistoryReader::KINDS as $kind) {
            $this->writer()->write([self::change('/' . $kind, $kind, DummyHtmlContent::class, [], [])], self::CONSOLE, false);
        }
        $this->writer()->write([self::change('/large', ChangeHistoryRecorder::UPDATE, DummyHtmlContent::class, ['html' => [Snapshots::OMITTED => ['bytes' => 1, 'sha256' => 'x']]], [])], self::CONSOLE, false);

        $canRestore = array_column($this->reader()->list(null, null, null, 1)['entries'], 'canRestore', 'resource');

        self::assertSame(['/large' => true, '/delete' => false, '/bin' => false, '/restore' => true, '/reorder' => true, '/unbin' => true, '/move' => true, '/schedule' => true, '/publish' => true, '/update' => true, '/create' => true], $canRestore);
    }

    public function test_a_restore_names_the_version_it_restored(): void
    {
        $version = ['id' => '6f9a4b8e-2c1d-4e5f-8a9b-0c1d2e3f4a5b', 'createdAt' => '2026-12-01T11:00:00+00:00'];
        $this->writer()->write([['restoredFrom' => $version] + self::change('/a', ChangeHistoryRecorder::RESTORE, DummyHtmlContent::class, ['x' => 2], ['x' => 1])], self::CONSOLE, false);

        [$entry] = $this->reader()->list(null, null, ChangeHistoryRecorder::RESTORE, 1)['entries'];

        self::assertSame(['restore', $version, true], [$entry['kind'], $entry['restoredFrom'], $entry['canRestore']]);
    }

    public function test_the_list_is_searched_by_label_user_and_assistant_and_limited_by_date_alongside_the_other_filters(): void
    {
        $write = function (string $iri, string $label, array $author, string $kind = ChangeHistoryRecorder::UPDATE): void {
            $this->writer()->write([['label' => $label] + self::change($iri, $kind)], $author + self::CONSOLE, false);
            $this->clock->modify('+1 hour');
        };
        $write('/home', 'Home Page', ['username' => 'editor']);
        $write('/about', 'About', ['username' => 'Writer@Example.com']);
        $write('/contact', 'Contact', ['agentId' => 'connection', 'agentName' => 'Claude Desktop'], ChangeHistoryRecorder::PUBLISH);
        $write('/sale', '100% off_now', []);
        $search = fn (?string $q, ?string $after = null, ?string $before = null, ?string $resource = null, ?string $kind = null): array => array_column($this->reader()->list($resource, null, $kind, 1, q: $q, after: null === $after ? null : new \DateTimeImmutable($after), before: null === $before ? null : new \DateTimeImmutable($before))['entries'], 'resource');

        self::assertSame(['/home'], $search('HOME'));
        self::assertSame(['/about'], $search('writer@example'));
        self::assertSame(['/contact'], $search('claude'));
        self::assertSame(['/sale'], $search('%'));
        self::assertSame(['/sale'], $search('_'));
        self::assertSame([], $search('claude', resource: '/home'));
        self::assertSame(['/home'], $search('page', resource: '/home'));
        self::assertSame(['/contact'], $search('o', kind: ChangeHistoryRecorder::PUBLISH));
        self::assertSame(['/contact', '/about'], $search(null, '2026-12-01T13:00:00+00:00', '2026-12-01T14:00:00+00:00'));
        self::assertSame(['/about'], $search('c', '2026-12-01T14:00:00+01:00', '2026-12-01T13:00:00Z'));
        self::assertSame(3, $this->reader()->list(null, null, null, 1, q: 'o', after: new \DateTimeImmutable('2026-12-01T13:00:00Z'))['totalItems']);
    }

    public function test_the_list_is_filtered_by_resource_kind_and_user_and_paged_newest_first(): void
    {
        $user = $this->user();
        $author = ['userId' => (string) $user->getId(), 'username' => 'editor'] + self::CONSOLE;
        $this->writer()->write(array_map(static fn (int $i): array => self::change('/page', ChangeHistoryRecorder::UPDATE, DummyHtmlContent::class, ['i' => $i], []), range(1, 31)), $author, false);
        $this->writer()->write([self::change('/page', ChangeHistoryRecorder::PUBLISH, DummyHtmlContent::class, [], []), self::change('/other', ChangeHistoryRecorder::UPDATE, DummyHtmlContent::class, [], [])], self::CONSOLE, false);

        $first = $this->reader()->list('/page', null, null, 1);
        $second = $this->reader()->list('/page', null, null, 2);

        self::assertSame([32, 30, ['publish', 'update']], [$first['totalItems'], \count($first['entries']), array_values(array_unique(array_column($first['entries'], 'kind')))]);
        self::assertSame([32, [['i' => 2], ['i' => 1]]], [$second['totalItems'], array_column($second['entries'], 'before')]);
        self::assertSame(1, $this->reader()->list(null, null, ChangeHistoryRecorder::PUBLISH, 1)['totalItems']);
        self::assertSame(31, $this->reader()->list(null, '/user/' . $user->getId(), null, 1)['totalItems']);
        self::assertSame(['totalItems' => 0, 'entries' => []], $this->reader()->list(null, '/missing', null, 1));
        self::assertSame(['totalItems' => 0, 'entries' => []], $this->reader()->list(null, '/not-a-user', null, 1));
    }

    public function test_a_field_whose_own_security_denies_the_reader_is_withheld_and_never_blocks_a_restore(): void
    {
        $this->writer()->write([self::change('/a', ChangeHistoryRecorder::PUBLISH, DummyHtmlContent::class, ['html' => null, 'uiComponent' => null], ['html' => '<p>New</p>', 'uiComponent' => 'Wide'])], self::CONSOLE, false);
        $secured = ['html' => ['security' => "is_granted('ROLE_READER')", 'securityPostDenormalize' => "is_granted('ROLE_WRITER')"]];

        $withheld = $this->reader($this->fieldAccess($secured, ['ROLE_READER']));
        [$entry] = $withheld->list(null, null, null, 1)['entries'];
        $granted = $this->reader($this->fieldAccess($secured, ['ROLE_READER', 'ROLE_WRITER']))->find($entry['id']);

        self::assertSame([['uiComponent' => null], ['uiComponent' => 'Wide'], true], [$entry['before'], $entry['after'], $entry['canRestore']]);
        self::assertSame($entry, $withheld->find($entry['id']));
        self::assertSame([['html' => null, 'uiComponent' => null], ['html' => '<p>New</p>', 'uiComponent' => 'Wide'], ['html']], [($unfiltered = $withheld->find($entry['id'], true))['before'], $unfiltered['after'], $unfiltered['withheld']]);
        self::assertSame([['html' => null, 'uiComponent' => null], true, []], [$granted['before'], $granted['canRestore'], $this->reader($this->fieldAccess($secured, ['ROLE_READER', 'ROLE_WRITER']))->find($entry['id'], true)['withheld']]);
        self::assertArrayNotHasKey('withheld', $granted);
    }

    public function test_a_tool_sees_only_whether_a_change_was_the_callers_own(): void
    {
        $user = $this->user();
        $other = $this->user('other@example.com');
        $mine = ['userId' => (string) $user->getId(), 'username' => 'editor', 'agentId' => 'mine', 'agentName' => 'Claude'];
        $this->writer()->write([self::change('/console', ChangeHistoryRecorder::UPDATE, DummyHtmlContent::class, [], [])], self::CONSOLE, false);
        $this->writer()->write([self::change('/other', ChangeHistoryRecorder::UPDATE, DummyHtmlContent::class, [], [])], ['userId' => (string) $other->getId(), 'username' => 'other@example.com'] + self::CONSOLE, false);
        $this->writer()->write([self::change('/theirs', ChangeHistoryRecorder::UPDATE, DummyHtmlContent::class, [], [])], ['agentId' => 'theirs', 'agentName' => 'Other'] + $mine, false);
        $this->writer()->write([self::change('/mine', ChangeHistoryRecorder::UPDATE, DummyHtmlContent::class, [], [])], $mine, false);
        $tokenStorage = new TokenStorage();
        $token = new AssistantToken($user, 'mcp', ['ROLE_CMS_ADMIN']);
        $token->setAttribute(AssistantToken::CONNECTION, 'mine');
        $tokenStorage->setToken($token);
        $requestStack = new RequestStack();
        $reader = $this->toolReader($requestStack, $tokenStorage);
        $byRest = $reader->list(null, null, null, 1)['entries'];
        $toolRead = static function (array $query = []) use ($requestStack): void {
            while (null !== $requestStack->pop()) {
            }
            $requestStack->push($main = new Request());
            ToolRequest::mark($main, $read = new Request($query));
            $requestStack->push($read);
        };
        $toolRead();

        $byTool = $reader->list(null, '/user/' . $other->getId(), null, 1)['entries'];

        self::assertSame([
            '/mine' => [['self' => true], ['self' => true, 'name' => 'Claude']],
            '/theirs' => [['self' => true], ['self' => false, 'name' => null]],
            '/other' => [['self' => false], null],
            '/console' => [null, null],
        ], array_combine(array_column($byTool, 'resource'), array_map(static fn (array $entry): array => [$entry['user'], $entry['agent']], $byTool)));
        self::assertEquals($byTool[0], $reader->find($byTool[0]['id']));
        self::assertEquals($byTool[0], $reader->latest('/mine'));
        self::assertSame($byRest[0]['user'], $reader->find($byTool[0]['id'], true)['user'] ?? null);
        $toolRead(['mine' => 'true']);
        self::assertSame([2, ['/mine', '/theirs']], [($mineOnly = $reader->list(null, null, null, 1))['totalItems'], array_column($mineOnly['entries'], 'resource')]);
        $toolRead(['mine' => 'false']);
        self::assertSame(4, $reader->list(null, null, null, 1)['totalItems']);
        self::assertSame([['@id' => '/user/' . $other->getId(), 'username' => 'other@example.com'], ['id' => 'theirs', 'name' => 'Other']], [$byRest[2]['user'], $byRest[1]['agent']]);
        $tokenStorage->setToken(null);
        $toolRead(['mine' => 'true']);
        self::assertSame(['totalItems' => 0, 'entries' => []], $reader->list(null, null, null, 1));
        self::assertSame([['self' => false], ['self' => false, 'name' => null]], [$reader->find($byTool[0]['id'])['user'], $reader->find($byTool[0]['id'])['agent']]);
        $toolRead(['mine' => ['true']]);
        $this->expectException(BadRequestHttpException::class);
        $reader->list(null, null, null, 1);
    }

    public function test_a_tool_whose_caller_has_no_iri_sees_no_change_as_its_own(): void
    {
        $user = $this->user();
        $this->writer()->write([self::change('/mine', ChangeHistoryRecorder::UPDATE, DummyHtmlContent::class, [], [])], ['userId' => (string) $user->getId(), 'username' => 'editor'] + self::CONSOLE, false);
        $tokenStorage = new TokenStorage();
        $tokenStorage->setToken(new AssistantToken($user, 'mcp', ['ROLE_CMS_ADMIN']));
        $requestStack = new RequestStack();
        $requestStack->push($main = new Request());
        ToolRequest::mark($main, $read = new Request(['mine' => 'true']));
        $requestStack->push($read);
        $iriConverter = $this->createStub(IriConverterInterface::class);
        $iriConverter->method('getIriFromResource')->willThrowException(new InvalidArgumentException());
        $reader = new ToolChangeHistoryReader($this->reader(), $requestStack, $tokenStorage, $iriConverter);

        self::assertSame(['totalItems' => 0, 'entries' => []], $reader->list(null, null, null, 1));
        self::assertSame(['self' => false], $reader->latest('/mine')['user'] ?? null);
    }

    public function test_an_entry_of_a_class_the_reader_may_not_publish_is_never_listed_read_or_found(): void
    {
        $this->writer()->write([self::change('/allowed', ChangeHistoryRecorder::UPDATE, DummyHtmlContent::class, [], [])], self::CONSOLE, false);
        $this->writer()->write([self::change('/secured', ChangeHistoryRecorder::UPDATE, DummyPublishableWithSecurityGroups::class, [], [])], self::CONSOLE, false);
        $this->writer()->write([self::change('/removed', ChangeHistoryRecorder::UPDATE, 'App\Entity\Removed', [], [])], self::CONSOLE, false);
        $all = $this->reader(null, ['ROLE_CMS_ADMIN', 'ROLE_USER'])->list(null, null, null, 1);
        $secured = array_column($all['entries'], 'id', 'resource')['/secured'];

        $reader = $this->reader(null, ['ROLE_CMS_ADMIN']);
        self::assertSame([2, ['/secured', '/allowed']], [$all['totalItems'], array_column($all['entries'], 'resource')]);
        self::assertSame(['totalItems' => 1, 'resources' => ['/allowed']], ['totalItems' => ($list = $reader->list(null, null, null, 1))['totalItems'], 'resources' => array_column($list['entries'], 'resource')]);
        self::assertSame(0, $reader->list('/secured', null, null, 1)['totalItems']);
        self::assertNull($reader->find($secured));
        self::assertNull($reader->find($secured, true));
    }

    public function test_the_list_for_an_address_another_item_had_before_holds_only_the_current_item_s_changes(): void
    {
        $old = (string) Uuid::uuid4();
        $current = (string) Uuid::uuid4();
        $this->writer()->write([
            ['resourceId' => null] + self::change('/reused', ChangeHistoryRecorder::UPDATE, DummyHtmlContent::class, ['v' => 'unknown'], []),
            ['resourceId' => $old] + self::change('/reused', ChangeHistoryRecorder::UPDATE, DummyHtmlContent::class, ['v' => 'old'], []),
            ['resourceId' => $current] + self::change('/reused', ChangeHistoryRecorder::UPDATE, DummyHtmlContent::class, ['v' => 'current'], []),
            ['resourceId' => $old] + self::change('/gone', ChangeHistoryRecorder::UPDATE, DummyHtmlContent::class, ['v' => 'gone'], []),
        ], self::CONSOLE, false);

        self::assertSame([['v' => 'current'], ['v' => 'unknown']], array_column($this->reader(reused: $current)->list('/reused', null, null, 1)['entries'], 'before'));
        $toolCall = new RequestStack();
        $toolCall->push($main = new Request());
        ToolRequest::mark($main, $read = new Request());
        $toolCall->push($read);
        self::assertSame(2, $this->toolReader($toolCall, new TokenStorage(), $this->reader(reused: $current))->list('/reused', null, null, 1)['totalItems']);
        self::assertSame([['v' => 'gone']], array_column($this->reader(reused: $current)->list('/gone', null, null, 1)['entries'], 'before'));
    }

    public function test_an_entry_whose_item_no_longer_exists_cannot_be_restored_and_a_page_checks_each_class_once(): void
    {
        $components = [];
        for ($i = 0; $i < 2; ++$i) {
            $component = new DummyHtmlContent();
            $component->html = '<p>' . $i . '</p>';
            $this->entityManager->persist($component);
            $components[] = $component;
        }
        $user = $this->user();
        $this->entityManager->flush();
        $gone = (string) Uuid::uuid4();
        $this->writer()->write([
            ['resourceId' => (string) $components[0]->getId()] + self::change('/kept', ChangeHistoryRecorder::UPDATE, DummyHtmlContent::class, [], []),
            ['resourceId' => (string) $components[1]->getId()] + self::change('/also-kept', ChangeHistoryRecorder::UPDATE, DummyHtmlContent::class, [], []),
            ['resourceId' => $gone] + self::change('/gone', ChangeHistoryRecorder::UPDATE, DummyHtmlContent::class, [], []),
            ['resourceId' => (string) $user->getId()] + self::change('/user', ChangeHistoryRecorder::UPDATE, User::class, [], []),
            ['resourceId' => $gone] + self::change('/gone-user', ChangeHistoryRecorder::UPDATE, User::class, [], []),
            self::change('/unknown', ChangeHistoryRecorder::UPDATE, DummyHtmlContent::class, [], []),
        ], self::CONSOLE, false);
        $reader = $this->reader();
        QueryCountingMiddleware::reset();

        $entries = $reader->list(null, null, null, 1)['entries'];

        self::assertSame(['/unknown' => true, '/gone-user' => false, '/user' => true, '/gone' => false, '/also-kept' => true, '/kept' => true], array_column($entries, 'canRestore', 'resource'));
        self::assertCount(2, array_filter(QueryCountingMiddleware::queries(), static fn (string $sql): bool => !str_contains($sql, '_acb_change_history')));
        self::assertFalse($reader->find(array_column($entries, 'id', 'resource')['/gone'])['canRestore'] ?? null);
    }

    public function test_entries_written_in_the_same_microsecond_are_listed_and_read_in_order_of_their_ids(): void
    {
        $this->writer()->write([
            self::change('/page', ChangeHistoryRecorder::UPDATE, DummyHtmlContent::class, ['y' => 'before 1'], ['x' => 1]),
            self::change('/page', ChangeHistoryRecorder::UPDATE, DummyHtmlContent::class, ['y' => 'before 2'], ['x' => 2]),
            self::change('/page', ChangeHistoryRecorder::UPDATE, DummyHtmlContent::class, ['y' => 'before 3'], ['x' => 3]),
        ], self::CONSOLE, false);
        [$first, $second, $third] = $this->writeInOneMicrosecondWithIdsInReverse();

        self::assertSame([$first, $second, $third], array_column($this->reader()->list('/page', null, null, 1)['entries'], 'id'));
        self::assertSame($first, $this->reader()->latest('/page')['id'] ?? null);
        self::assertSame(['x' => 2, 'y' => 'before 1'], $this->reader()->versionAt('/page', null, 1, $second, ['x', 'y']));
        self::assertSame(['x' => 3, 'y' => 'before 2'], $this->reader()->versionAt('/page', null, 1, $third, ['x', 'y']));
        self::assertSame(['x' => 2, 'y' => 'before 1'], $this->toolReader(new RequestStack(), new TokenStorage())->versionAt('/page', null, 1, $second, ['x', 'y']));
    }

    public function test_a_version_without_its_own_entry_is_the_state_the_changes_before_it_left(): void
    {
        foreach ([[[], ['x' => 1, 'y' => 'a']], [['x' => 1], ['x' => 2]], [['x' => 2, 'y' => 'a'], ['x' => 3, 'y' => 'c']]] as [$before, $after]) {
            $this->writer()->write([self::change('/page', ChangeHistoryRecorder::UPDATE, DummyHtmlContent::class, $before, $after)], self::CONSOLE, false);
        }
        $second = array_column($this->reader()->list('/page', null, null, 1)['entries'], 'id')[1];
        $sequence = (int) $this->repository()->table()[0]->fetchOne(\sprintf('SELECT %s FROM %s WHERE %s = ?', $this->repository()->table()[2]['sequence'], $this->repository()->table()[1], $this->repository()->table()[2]['id']), [$second]);

        self::assertSame(['x' => 2, 'y' => 'a'], $this->reader()->versionAt('/page', null, $sequence, $second, ['x', 'y']));
        self::assertSame(['x' => 1, 'y' => 'a'], $this->reader()->versionAt('/page', null, $sequence, $second, ['x', 'y'], false));
        self::assertSame(['x' => 1, 'y' => 'a'], $this->toolReader(new RequestStack(), new TokenStorage())->versionAt('/page', null, $sequence, $second, ['x', 'y'], false));
    }

    public function test_a_version_read_over_several_pages_of_entries_written_in_the_same_microsecond_misses_none(): void
    {
        $count = 2 * ChangeHistoryReader::VERSION_PAGE + 1;
        $this->writer()->write(array_map(static fn (int $i): array => self::change('/page', ChangeHistoryRecorder::UPDATE, DummyHtmlContent::class, [], $count === $i ? ['x' => $i, 'z' => 'oldest'] : ['x' => $i]), range(1, $count)), self::CONSOLE, false);
        $ids = $this->writeInOneMicrosecondWithIdsInReverse();

        self::assertSame(['x' => 1, 'z' => 'oldest'], $this->reader()->versionAt('/page', null, 1, $ids[0], ['x', 'z']));
    }

    private function toolReader(RequestStack $requestStack, TokenStorage $tokenStorage, ?ChangeHistoryReader $reader = null): ToolChangeHistoryReader
    {
        $iriConverter = $this->createStub(IriConverterInterface::class);
        $iriConverter->method('getIriFromResource')->willReturnCallback(static fn (User $user): string => '/user/' . $user->getId());

        return new ToolChangeHistoryReader($reader ?? $this->reader(), $requestStack, $tokenStorage, $iriConverter);
    }

    private function reader(?FieldAccess $fieldAccess = null, array $roles = ['ROLE_CMS_ADMIN', 'ROLE_USER'], ?string $reused = null): ChangeHistoryReader
    {
        $iriConverter = $this->createStub(IriConverterInterface::class);
        $iriConverter->method('getIriFromResource')->willReturnCallback(static fn (User $user): string => '/user/' . $user->getId());
        $iriConverter->method('getResourceFromIri')->willReturnCallback(fn (string $iri): object => match (true) {
            str_starts_with($iri, '/user/') => $this->entityManager->getReference(User::class, substr($iri, 6)),
            '/not-a-user' === $iri => new \stdClass(),
            '/reused' === $iri && null !== $reused => $this->entityManager->getReference(DummyHtmlContent::class, Uuid::fromString($reused)),
            default => throw new ItemNotFoundException(),
        });
        $urlGenerator = $this->createStub(UrlGeneratorInterface::class);
        $urlGenerator->method('generate')->willReturnCallback(static fn (string $name, array $parameters): string => '/_/change_history_entries/' . $parameters['id']);

        return new ChangeHistoryReader($this->repository(), $this->contributorRepository(), $this->registry, $iriConverter, $urlGenerator, User::class, $fieldAccess ?? $this->fieldAccess(), $this->statusChecker($roles));
    }

    private function user(string $username = 'editor'): User
    {
        $user = new User();
        $user->setUsername($username)->setEmailAddress($username . '@example.com')->setPassword('x');
        $user->setCreatedAt(new \DateTimeImmutable())->setModifiedAt(new \DateTime());
        $this->entityManager->persist($user);
        $this->entityManager->flush();

        return $user;
    }

    /**
     * @param array<string, mixed>|null $before
     * @param array<string, mixed>|null $after
     *
     * @return array{resourceIri: string, resourceClass: string, kind: string, label: ?string, before: ?array<string, mixed>, after: ?array<string, mixed>}
     */
    private static function change(string $iri, string $kind, string $class = DummyHtmlContent::class, ?array $before = null, ?array $after = null): array
    {
        return ['resourceIri' => $iri, 'resourceClass' => $class, 'kind' => $kind, 'label' => 'Label', 'before' => $before, 'after' => $after];
    }
}
