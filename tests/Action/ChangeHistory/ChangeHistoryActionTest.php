<?php

/*
 * This file is part of the CWA API Bundle
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Cwa\ApiBundle\Tests\Action\ChangeHistory;

use Cwa\ApiBundle\Action\ChangeHistory\ChangeHistoryAction;
use Cwa\ApiBundle\AttributeReader\UploadableAttributeReader;
use Cwa\ApiBundle\Helper\ChangeHistory\ChangeHistoryReader;
use Cwa\ApiBundle\Helper\ChangeHistory\ChangeHistoryRecorder;
use Cwa\ApiBundle\Helper\ChangeHistory\ChangeHistoryRestore;
use Cwa\ApiBundle\Helper\ChangeHistory\RequestedDeletions;
use Cwa\ApiBundle\Helper\Publishable\PublishableStatusChecker;
use Cwa\ApiBundle\Helper\SubRequest\SubRequestKernel;
use Cwa\ApiBundle\Mcp\ToolChangeHistoryReader;
use Cwa\ApiBundle\Mcp\ToolRequest;
use Cwa\ApiBundle\Tests\Functional\TestBundle\Entity\DummyHtmlContent;
use Cwa\ApiBundle\Tests\Functional\TestBundle\Entity\User;
use Cwa\ApiBundle\Tests\Helper\ChangeHistory\ChangeHistoryDatabaseTrait;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;
use Symfony\Component\HttpKernel\Exception\UnsupportedMediaTypeHttpException;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorage;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Security\Core\User\InMemoryUser;

final class ChangeHistoryActionTest extends TestCase
{
    use ChangeHistoryDatabaseTrait;

    private const array CONSOLE = ['userId' => null, 'username' => null, 'agentId' => null, 'agentName' => null];

    private TokenStorage $tokenStorage;
    private RequestStack $requestStack;

    protected function setUp(): void
    {
        $this->setUpChangeHistoryDatabase();
        $this->tokenStorage = new TokenStorage();
        $this->requestStack = new RequestStack();
        $this->tokenStorage->setToken(new UsernamePasswordToken(new InMemoryUser('admin', null, ['ROLE_CMS_ADMIN']), 'main', ['ROLE_CMS_ADMIN']));
    }

    public function test_the_list_is_a_private_page_of_entries(): void
    {
        $this->writer()->write([self::change('/a', ChangeHistoryRecorder::UPDATE), self::change('/b', ChangeHistoryRecorder::PUBLISH)], self::CONSOLE, false);

        $response = $this->action()->list(Request::create('/_/change_history_entries', 'GET', ['kind' => 'publish', 'page' => '1', 'resource' => '', 'user' => '']));
        $body = json_decode((string) $response->getContent(), true);

        self::assertSame('no-store, private', $response->headers->get('Cache-Control'));
        self::assertSame(['@id' => '/_/change_history_entries', '@type' => 'ChangeHistory', 'totalItems' => 1, 'itemsPerPage' => 30, 'page' => 1, 'maxAgeDays' => 45], array_diff_key($body, ['entries' => true]));
        self::assertSame(['/b'], array_column($body['entries'], 'resource'));
        self::assertSame(2, json_decode((string) $this->action()->list(Request::create('/_/change_history_entries'))->getContent(), true)['totalItems']);
    }

    public function test_a_list_without_values_names_the_changed_fields_and_one_entry_keeps_its_values(): void
    {
        $this->writer()->write([['before' => ['x' => 1, 'b' => 1], 'after' => ['x' => 2, 'a' => 2]] + self::change('/a', ChangeHistoryRecorder::UPDATE)], self::CONSOLE, false);
        $this->writer()->write([['before' => null, 'after' => null] + self::change('/b', ChangeHistoryRecorder::DELETE)], self::CONSOLE, false);
        $entries = fn (array $query): array => json_decode((string) $this->action()->list(Request::create('/_/change_history_entries', 'GET', $query))->getContent(), true)['entries'];

        [$delete, $update] = $entries(['values' => 'false']);
        self::assertSame([[], ['a', 'b', 'x']], [$delete['fields'], $update['fields']]);
        $full = $entries(['values' => 'true'])[1];
        self::assertSame($full, $entries([])[1]);
        self::assertArrayNotHasKey('fields', $full);
        self::assertSame([['x' => 1, 'b' => 1], ['x' => 2, 'a' => 2]], [$full['before'], $full['after']]);
        self::assertSame(array_diff_key($full, ['before' => true, 'after' => true]), array_diff_key($update, ['fields' => true]));
        self::assertSame($full, json_decode((string) $this->action()->read(Request::create('/'), $update['id'])->getContent(), true));
    }

    public function test_values_takes_only_true_or_false(): void
    {
        $this->expectException(BadRequestHttpException::class);
        $this->expectExceptionMessage('values must be true or false.');

        $this->action()->list(Request::create('/_/change_history_entries', 'GET', ['values' => '0']));
    }

    public function test_the_list_is_searched_and_limited_by_date(): void
    {
        $this->writer()->write([['label' => 'Home'] + self::change('/a', ChangeHistoryRecorder::UPDATE)], self::CONSOLE, false);
        $this->clock->modify('+1 hour');
        $this->writer()->write([['label' => 'About'] + self::change('/b', ChangeHistoryRecorder::UPDATE)], self::CONSOLE, false);
        $resources = fn (array $query): array => array_column(json_decode((string) $this->action()->list(Request::create('/_/change_history_entries', 'GET', $query))->getContent(), true)['entries'], 'resource');

        self::assertSame(['/a'], $resources(['q' => 'HOME']));
        self::assertSame(['/b', '/a'], $resources(['q' => '']));
        self::assertSame(['/b'], $resources(['createdAt' => ['after' => '2026-12-01T12:30:00.5+00:00']]));
        self::assertSame(['/a'], $resources(['createdAt' => ['before' => '2026-12-01T12:30:00Z'], 'q' => 'o']));
    }

    public function test_a_tool_reads_who_made_a_change_only_as_whether_it_was_the_caller(): void
    {
        $this->writer()->write([self::change('/a', ChangeHistoryRecorder::UPDATE)], ['username' => 'someone@example.com'] + self::CONSOLE, false);
        $toolRequest = function (): Request {
            $request = Request::create('/');
            ToolRequest::mark(null, $request);
            $this->requestStack->push($request);

            return $request;
        };

        $listed = json_decode((string) $this->action()->list($toolRequest())->getContent(), true)['entries'][0];
        $read = json_decode((string) $this->action()->read($toolRequest(), $listed['id'])->getContent(), true);

        self::assertSame([['self' => false], ['self' => false]], [$listed['user'], $read['user']]);
        $this->requestStack->push($request = Request::create('/'));
        self::assertSame(['@id' => null, 'username' => 'someone@example.com'], json_decode((string) $this->action()->read($request, $listed['id'])->getContent(), true)['user']);
    }

    public function test_a_tool_reads_each_contributor_only_as_whether_it_was_the_caller(): void
    {
        $caller = $this->persistedUser('caller');
        $other = $this->persistedUser('other@example.com');
        $this->writer()->write([self::change('/a', ChangeHistoryRecorder::UPDATE)], ['contributors' => [['id' => (string) $other->getId(), 'username' => 'other@example.com'], ['id' => (string) $caller->getId(), 'username' => 'caller']]] + self::CONSOLE, false);
        $this->tokenStorage->setToken(new UsernamePasswordToken($caller, 'main', ['ROLE_CMS_ADMIN']));
        $request = Request::create('/');
        ToolRequest::mark(null, $request);
        $this->requestStack->push($request);

        $listed = json_decode((string) $this->action()->list($request)->getContent(), true)['entries'][0];

        self::assertSame([['self' => true], ['self' => false]], $listed['contributors']);
        $this->requestStack->push($request = Request::create('/'));
        self::assertSame([['@id' => '/user/' . $caller->getId(), 'username' => 'caller'], ['@id' => '/user/' . $other->getId(), 'username' => 'other@example.com']], json_decode((string) $this->action()->read($request, $listed['id'])->getContent(), true)['contributors']);
    }

    public function test_a_tool_filters_by_its_caller_with_mine_and_never_by_a_user(): void
    {
        $this->writer()->write([self::change('/a', ChangeHistoryRecorder::UPDATE)], ['username' => 'someone@example.com'] + self::CONSOLE, false);
        $request = function (array $query, bool $isTool): Request {
            $request = Request::create('/_/change_history_entries', 'GET', $query);
            if ($isTool) {
                ToolRequest::mark(null, $request);
            }
            $this->requestStack->push($request);

            return $request;
        };
        $total = fn (array $query, bool $isTool): int => json_decode((string) $this->action()->list($request($query, $isTool))->getContent(), true)['totalItems'];

        self::assertSame([0, 1, 1, 0, 1], [
            $total(['mine' => 'true'], true),
            $total(['mine' => 'false'], true),
            $total(['user' => '/missing'], true),
            $total(['user' => '/missing'], false),
            $total(['mine' => 'true'], false),
        ]);
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string}>
     */
    public static function invalidQueries(): iterable
    {
        yield 'page zero' => [['page' => '0'], 'page must be a positive integer.'];
        yield 'a page that is not a number' => [['page' => 'one'], 'page must be a positive integer.'];
        yield 'a page past the last one allowed' => [['page' => '1000000'], 'page must be a positive integer.'];
        yield 'an unknown kind' => [['kind' => 'rename'], 'kind must be one of create, update, publish, schedule, move, unbin, reorder, restore, bin, delete.'];
        yield 'a search that is not text' => [['q' => ['a']], 'A filter must be a single value.'];
        yield 'a date that is not RFC 3339' => [['createdAt' => ['after' => '2026-12-01']], 'createdAt[after] must be an RFC 3339 date and time.'];
        yield 'a date with no time zone' => [['createdAt' => ['before' => '2026-12-01T12:00:00']], 'createdAt[before] must be an RFC 3339 date and time.'];
        yield 'an impossible date' => [['createdAt' => ['before' => '2026-02-30T12:00:00Z']], 'createdAt[before] must be an RFC 3339 date and time.'];
        yield 'an unknown date bound' => [['createdAt' => ['since' => '2026-12-01T12:00:00Z']], 'createdAt takes only after and before.'];
        yield 'a date filter that is not a pair' => [['createdAt' => '2026-12-01T12:00:00Z'], 'createdAt takes only after and before.'];
    }

    /**
     * @param array<string, mixed> $query
     */
    #[DataProvider('invalidQueries')]
    public function test_an_invalid_query_is_a_bad_request(array $query, string $message): void
    {
        $this->expectException(BadRequestHttpException::class);
        $this->expectExceptionMessage($message);

        $this->action()->list(Request::create('/_/change_history_entries', 'GET', $query));
    }

    public function test_an_entry_is_read_by_its_id(): void
    {
        $this->writer()->write([self::change('/a', ChangeHistoryRecorder::UPDATE)], self::CONSOLE, false);
        $id = json_decode((string) $this->action()->list(Request::create('/'))->getContent(), true)['entries'][0]['id'];

        $response = $this->action()->read(Request::create('/'), $id);

        self::assertSame(['/a', 'no-store, private'], [json_decode((string) $response->getContent(), true)['resource'], $response->headers->get('Cache-Control')]);
        $this->expectException(NotFoundHttpException::class);
        $this->action()->read(Request::create('/'), '00000000-0000-4000-8000-000000000000');
    }

    public function test_a_restore_must_be_sent_as_json_and_its_preview_is_a_get(): void
    {
        $this->writer()->write([self::change('/a', ChangeHistoryRecorder::DELETE)], self::CONSOLE, false);
        $id = json_decode((string) $this->action()->list(Request::create('/'))->getContent(), true)['entries'][0]['id'];

        foreach ([
            fn () => $this->action()->restore(Request::create('/', 'POST', server: ['CONTENT_TYPE' => 'application/json'], content: '{}'), $id),
            fn () => $this->action()->restore(Request::create('/', 'POST', server: ['CONTENT_TYPE' => 'application/ld+json'], content: '{}'), $id),
            fn () => $this->action()->preview(Request::create('/'), $id),
        ] as $call) {
            try {
                $call();
                self::fail('A delete was restored.');
            } catch (UnprocessableEntityHttpException $exception) {
                self::assertSame('A delete has no version to restore.', $exception->getMessage());
            }
        }
        $this->expectException(UnsupportedMediaTypeHttpException::class);
        $this->action()->restore(Request::create('/', 'POST', server: ['CONTENT_TYPE' => 'text/plain'], content: 'x'), $id);
    }

    public function test_a_restore_and_its_preview_take_the_version_after_or_before_the_change(): void
    {
        $this->writer()->write([self::change('/a', ChangeHistoryRecorder::DELETE), self::change('/b', ChangeHistoryRecorder::CREATE)], self::CONSOLE, false);
        $ids = array_column(json_decode((string) $this->action()->list(Request::create('/'))->getContent(), true)['entries'], 'id', 'resource');
        $json = ['CONTENT_TYPE' => 'application/json'];
        foreach ([[['version' => 'after'], $ids['/a'], UnprocessableEntityHttpException::class, 'A delete has no version to restore.'], [['version' => 'before'], $ids['/b'], UnprocessableEntityHttpException::class, 'A create has no version before it.'], [['version' => 'first'], $ids['/a'], BadRequestHttpException::class, 'version must be after or before.'], [['version' => ['before']], $ids['/a'], BadRequestHttpException::class, 'version must be after or before.']] as [$query, $id, $class, $message]) {
            foreach ([fn () => $this->action()->preview(Request::create('/', 'GET', $query), $id), fn () => $this->action()->restore(Request::create('/?' . http_build_query($query), 'POST', server: $json, content: '{}'), $id)] as $call) {
                try {
                    $call();
                    self::fail('The restore was not refused.');
                } catch (BadRequestHttpException|UnprocessableEntityHttpException $exception) {
                    self::assertSame([$class, $message], [$exception::class, $exception->getMessage()]);
                }
            }
        }
    }

    public function test_only_a_signed_in_caller_who_can_publish_reads_or_restores_the_history(): void
    {
        foreach ([[$this->action(false), true], [$this->action(), false]] as [$action, $signedIn]) {
            $this->tokenStorage->setToken($signedIn ? $this->tokenStorage->getToken() : null);
            foreach ([static fn () => $action->list(Request::create('/')), static fn () => $action->read(Request::create('/'), 'x'), static fn () => $action->preview(Request::create('/'), 'x'), static fn () => $action->restore(Request::create('/', 'POST'), 'x')] as $call) {
                try {
                    $call();
                    self::fail('The history was answered.');
                } catch (AccessDeniedException $exception) {
                    self::assertSame('Only an account that can edit drafts can read and restore the change history.', $exception->getMessage());
                }
            }
        }
    }

    private function action(bool $isGranted = true): ChangeHistoryAction
    {
        $urlGenerator = $this->createStub(UrlGeneratorInterface::class);
        $urlGenerator->method('generate')->willReturnCallback(static fn (string $name, array $parameters = []): string => '/_/change_history_entries' . (isset($parameters['id']) ? '/' . $parameters['id'] : ''));
        $authorizationChecker = $this->createStub(AuthorizationCheckerInterface::class);
        $authorizationChecker->method('isGranted')->willReturn($isGranted);
        $reader = new ToolChangeHistoryReader(new ChangeHistoryReader($this->repository(), $this->contributorRepository(), $this->registry, $this->iriConverter(), $urlGenerator, User::class, $this->fieldAccess(), $this->statusChecker()), $this->requestStack, $this->tokenStorage, $this->iriConverter());
        $snapshots = $this->snapshots();
        $restore = new ChangeHistoryRestore(
            $reader,
            $snapshots,
            $this->fieldAccess(),
            new ChangeHistoryRecorder($snapshots, $this->writer(), $this->publishableAttributeReader, $this->tokenStorage, new RequestStack(), new RequestedDeletions(), $this->uploadableFileManager()),
            $this->registry,
            $this->iriConverter(),
            $this->publishableAttributeReader,
            new UploadableAttributeReader($this->registry, true),
            new SubRequestKernel($this->createStub(HttpKernelInterface::class)),
            $this->requestStack,
            new EventDispatcher(),
        );

        return new ChangeHistoryAction($reader, $restore, new PublishableStatusChecker($this->registry, $this->publishableAttributeReader, $authorizationChecker, "is_granted('ROLE_CMS_ADMIN')"), $this->tokenStorage, $urlGenerator, '45');
    }

    /**
     * @return array{resourceIri: string, resourceClass: string, kind: string, label: ?string, before: ?array<string, mixed>, after: ?array<string, mixed>}
     */
    private static function change(string $iri, string $kind): array
    {
        return ['resourceIri' => $iri, 'resourceClass' => DummyHtmlContent::class, 'kind' => $kind, 'label' => null, 'before' => ['x' => 1], 'after' => ['x' => 2]];
    }

    private function persistedUser(string $username): User
    {
        $user = new User();
        $user->setUsername($username)->setEmailAddress(str_contains($username, '@') ? $username : $username . '@example.com')->setPassword('x');
        $user->setCreatedAt(new \DateTimeImmutable())->setModifiedAt(new \DateTime());
        $this->entityManager->persist($user);
        $this->entityManager->flush();

        return $user;
    }
}
