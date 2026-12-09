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
use Silverback\ApiComponentsBundle\ChangeHistory\FieldAccess;
use Silverback\ApiComponentsBundle\ChangeHistory\Snapshots;
use Silverback\ApiComponentsBundle\Mcp\SignIn\Security\AssistantToken;
use Silverback\ApiComponentsBundle\Tests\Functional\TestBundle\Entity\DummyHtmlContent;
use Silverback\ApiComponentsBundle\Tests\Functional\TestBundle\Entity\DummyPublishableWithSecurityGroups;
use Silverback\ApiComponentsBundle\Tests\Functional\TestBundle\Entity\User;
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

    public function test_an_entry_names_its_resource_user_and_assistant_and_says_whether_it_can_be_undone(): void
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
            'changeCount' => 1,
            'createdAt' => '2026-12-01T12:00:00+00:00',
            'modifiedAt' => '2026-12-01T12:00:00+00:00',
            'before' => ['x' => 1],
            'after' => ['x' => 2],
            'canUndo' => true,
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

    public function test_only_kinds_that_can_be_undone_and_kept_whole_can_be_undone(): void
    {
        foreach (ChangeHistoryReader::KINDS as $kind) {
            $this->writer()->write([self::change('/' . $kind, $kind, DummyHtmlContent::class, [], [])], self::CONSOLE, false);
        }
        $this->writer()->write([self::change('/large', ChangeHistoryRecorder::UPDATE, DummyHtmlContent::class, ['html' => [Snapshots::OMITTED => ['bytes' => 1, 'sha256' => 'x']]], [])], self::CONSOLE, false);

        $canUndo = array_column($this->reader()->list(null, null, null, 1)['entries'], 'canUndo', 'resource');

        self::assertSame(['/large' => false, '/delete' => false, '/reorder' => true, '/move' => true, '/schedule' => true, '/publish' => true, '/update' => true, '/create' => false], $canUndo);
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

    public function test_a_field_whose_own_security_denies_the_reader_is_withheld_and_its_change_cannot_be_undone(): void
    {
        $this->writer()->write([self::change('/a', ChangeHistoryRecorder::PUBLISH, DummyHtmlContent::class, ['html' => null, 'uiComponent' => null], ['html' => '<p>New</p>', 'uiComponent' => 'Wide'])], self::CONSOLE, false);
        $secured = ['html' => ['security' => "is_granted('ROLE_READER')", 'securityPostDenormalize' => "is_granted('ROLE_WRITER')"]];

        $withheld = $this->reader($this->fieldAccess($secured, ['ROLE_READER']));
        [$entry] = $withheld->list(null, null, null, 1)['entries'];
        $granted = $this->reader($this->fieldAccess($secured, ['ROLE_READER', 'ROLE_WRITER']))->find($entry['id']);

        self::assertSame([['uiComponent' => null], ['uiComponent' => 'Wide'], false], [$entry['before'], $entry['after'], $entry['canUndo']]);
        self::assertSame($entry, $withheld->find($entry['id']));
        self::assertSame([['html' => null, 'uiComponent' => null], ['html' => '<p>New</p>', 'uiComponent' => 'Wide'], ['html']], [($unfiltered = $withheld->find($entry['id'], true))['before'], $unfiltered['after'], $unfiltered['withheld']]);
        self::assertSame([['html' => null, 'uiComponent' => null], true, []], [$granted['before'], $granted['canUndo'], $this->reader($this->fieldAccess($secured, ['ROLE_READER', 'ROLE_WRITER']))->find($entry['id'], true)['withheld']]);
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
        $reader = $this->reader(null, $tokenStorage);

        $byTool = $reader->list(null, null, null, 1, true)['entries'];
        $byRest = $reader->list(null, null, null, 1)['entries'];

        self::assertSame([
            '/mine' => [['self' => true], ['self' => true, 'name' => 'Claude']],
            '/theirs' => [['self' => true], ['self' => false, 'name' => null]],
            '/other' => [['self' => false], null],
            '/console' => [null, null],
        ], array_combine(array_column($byTool, 'resource'), array_map(static fn (array $entry): array => [$entry['user'], $entry['agent']], $byTool)));
        self::assertEquals($byTool[0], $reader->find($byTool[0]['id'], false, true));
        self::assertSame([2, ['/mine', '/theirs']], [($mineOnly = $reader->list(null, null, null, 1, true, true))['totalItems'], array_column($mineOnly['entries'], 'resource')]);
        self::assertSame(4, $reader->list(null, null, null, 1, true, false)['totalItems']);
        self::assertSame([['@id' => '/user/' . $other->getId(), 'username' => 'other@example.com'], ['id' => 'theirs', 'name' => 'Other']], [$byRest[2]['user'], $byRest[1]['agent']]);
        $tokenStorage->setToken(null);
        self::assertSame(['totalItems' => 0, 'entries' => []], $reader->list(null, null, null, 1, true, true));
        self::assertSame([['self' => false], ['self' => false, 'name' => null]], [$reader->find($byTool[0]['id'], false, true)['user'], $reader->find($byTool[0]['id'], false, true)['agent']]);
    }

    public function test_an_entry_of_a_class_the_reader_may_not_publish_is_never_listed_read_or_found(): void
    {
        $this->writer()->write([self::change('/allowed', ChangeHistoryRecorder::UPDATE, DummyHtmlContent::class, [], [])], self::CONSOLE, false);
        $this->writer()->write([self::change('/secured', ChangeHistoryRecorder::UPDATE, DummyPublishableWithSecurityGroups::class, [], [])], self::CONSOLE, false);
        $this->writer()->write([self::change('/removed', ChangeHistoryRecorder::UPDATE, 'App\Entity\Removed', [], [])], self::CONSOLE, false);
        $all = $this->reader(null, null, ['ROLE_CMS_ADMIN', 'ROLE_USER'])->list(null, null, null, 1);
        $secured = array_column($all['entries'], 'id', 'resource')['/secured'];

        $reader = $this->reader(null, null, ['ROLE_CMS_ADMIN']);
        self::assertSame([2, ['/secured', '/allowed']], [$all['totalItems'], array_column($all['entries'], 'resource')]);
        self::assertSame(['totalItems' => 1, 'resources' => ['/allowed']], ['totalItems' => ($list = $reader->list(null, null, null, 1))['totalItems'], 'resources' => array_column($list['entries'], 'resource')]);
        self::assertSame(0, $reader->list('/secured', null, null, 1)['totalItems']);
        self::assertNull($reader->find($secured));
        self::assertNull($reader->find($secured, true));
    }

    private function reader(?FieldAccess $fieldAccess = null, ?TokenStorage $tokenStorage = null, array $roles = ['ROLE_CMS_ADMIN', 'ROLE_USER']): ChangeHistoryReader
    {
        $iriConverter = $this->createStub(IriConverterInterface::class);
        $iriConverter->method('getIriFromResource')->willReturnCallback(static fn (User $user): string => '/user/' . $user->getId());
        $iriConverter->method('getResourceFromIri')->willReturnCallback(fn (string $iri): object => match (true) {
            str_starts_with($iri, '/user/') => $this->entityManager->getReference(User::class, substr($iri, 6)),
            '/not-a-user' === $iri => new \stdClass(),
            default => throw new ItemNotFoundException(),
        });
        $urlGenerator = $this->createStub(UrlGeneratorInterface::class);
        $urlGenerator->method('generate')->willReturnCallback(static fn (string $name, array $parameters): string => '/_/change_history_entries/' . $parameters['id']);

        return new ChangeHistoryReader($this->writer(), $this->registry, $iriConverter, $urlGenerator, User::class, $fieldAccess ?? $this->fieldAccess(), $this->statusChecker($roles), $tokenStorage ?? new TokenStorage());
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
