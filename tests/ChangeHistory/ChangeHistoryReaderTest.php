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
use Silverback\ApiComponentsBundle\ChangeHistory\Snapshots;
use Silverback\ApiComponentsBundle\Tests\Functional\TestBundle\Entity\User;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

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
        $this->writer()->write([self::change('/a', ChangeHistoryRecorder::UPDATE, 'App\Entity\Hero', ['x' => 1], ['x' => 2])], ['userId' => (string) $user->getId(), 'username' => 'editor', 'agentId' => 'connection', 'agentName' => 'Claude'], false);

        [$entry] = $this->reader()->list(null, null, null, 1)['entries'];

        self::assertSame([
            '@id' => '/_/change_history_entries/' . $entry['id'],
            'id' => $entry['id'],
            'resource' => '/a',
            'resourceType' => 'Hero',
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
        $this->writer()->write([self::change('/console', ChangeHistoryRecorder::UPDATE, 'Hero', [], [])], self::CONSOLE, false);
        $this->writer()->write([self::change('/named', ChangeHistoryRecorder::UPDATE, 'Hero', [], [])], ['username' => 'gone'] + self::CONSOLE, false);

        self::assertSame([['@id' => null, 'username' => 'gone'], null], array_column($this->reader()->list(null, null, null, 1)['entries'], 'user'));
        self::assertSame(['Hero', 'Hero'], array_column($this->reader()->list(null, null, null, 1)['entries'], 'resourceType'));
    }

    public function test_only_kinds_that_can_be_undone_and_kept_whole_can_be_undone(): void
    {
        foreach (ChangeHistoryReader::KINDS as $kind) {
            $this->writer()->write([self::change('/' . $kind, $kind, 'Hero', [], [])], self::CONSOLE, false);
        }
        $this->writer()->write([self::change('/large', ChangeHistoryRecorder::UPDATE, 'Hero', ['html' => [Snapshots::OMITTED => ['bytes' => 1, 'sha256' => 'x']]], [])], self::CONSOLE, false);

        $canUndo = array_column($this->reader()->list(null, null, null, 1)['entries'], 'canUndo', 'resource');

        self::assertSame(['/large' => false, '/delete' => false, '/reorder' => true, '/move' => true, '/schedule' => true, '/publish' => true, '/update' => true, '/create' => false], $canUndo);
    }

    public function test_the_list_is_filtered_by_resource_kind_and_user_and_paged_newest_first(): void
    {
        $user = $this->user();
        $author = ['userId' => (string) $user->getId(), 'username' => 'editor'] + self::CONSOLE;
        $this->writer()->write(array_map(static fn (int $i): array => self::change('/page', ChangeHistoryRecorder::UPDATE, 'Hero', ['i' => $i], []), range(1, 31)), $author, false);
        $this->writer()->write([self::change('/page', ChangeHistoryRecorder::PUBLISH, 'Hero', [], []), self::change('/other', ChangeHistoryRecorder::UPDATE, 'Hero', [], [])], self::CONSOLE, false);

        $first = $this->reader()->list('/page', null, null, 1);
        $second = $this->reader()->list('/page', null, null, 2);

        self::assertSame([32, 30, ['publish', 'update']], [$first['totalItems'], \count($first['entries']), array_values(array_unique(array_column($first['entries'], 'kind')))]);
        self::assertSame([32, [['i' => 2], ['i' => 1]]], [$second['totalItems'], array_column($second['entries'], 'before')]);
        self::assertSame(1, $this->reader()->list(null, null, ChangeHistoryRecorder::PUBLISH, 1)['totalItems']);
        self::assertSame(31, $this->reader()->list(null, '/user/' . $user->getId(), null, 1)['totalItems']);
        self::assertSame(['totalItems' => 0, 'entries' => []], $this->reader()->list(null, '/missing', null, 1));
        self::assertSame(['totalItems' => 0, 'entries' => []], $this->reader()->list(null, '/not-a-user', null, 1));
    }

    private function reader(): ChangeHistoryReader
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

        return new ChangeHistoryReader($this->writer(), $this->registry, $iriConverter, $urlGenerator, User::class);
    }

    private function user(): User
    {
        $user = new User();
        $user->setUsername('editor')->setEmailAddress('editor@example.com')->setPassword('x');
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
    private static function change(string $iri, string $kind, string $class = 'App\Entity\Hero', ?array $before = null, ?array $after = null): array
    {
        return ['resourceIri' => $iri, 'resourceClass' => $class, 'kind' => $kind, 'label' => 'Label', 'before' => $before, 'after' => $after];
    }
}
