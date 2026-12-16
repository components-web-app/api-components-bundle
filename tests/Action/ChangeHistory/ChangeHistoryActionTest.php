<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Tests\Action\ChangeHistory;

use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\GetCollection;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Silverback\ApiComponentsBundle\Action\ChangeHistory\ChangeHistoryAction;
use Silverback\ApiComponentsBundle\AttributeReader\UploadableAttributeReader;
use Silverback\ApiComponentsBundle\DataProvider\StateProvider\ChangeHistoryStateProvider;
use Silverback\ApiComponentsBundle\Helper\ChangeHistory\ChangeHistoryAccess;
use Silverback\ApiComponentsBundle\Helper\ChangeHistory\ChangeHistoryReader;
use Silverback\ApiComponentsBundle\Helper\ChangeHistory\ChangeHistoryRecorder;
use Silverback\ApiComponentsBundle\Helper\ChangeHistory\ChangeHistoryRestore;
use Silverback\ApiComponentsBundle\Helper\ChangeHistory\RequestedDeletions;
use Silverback\ApiComponentsBundle\Helper\Publishable\PublishableStatusChecker;
use Silverback\ApiComponentsBundle\Helper\SubRequest\SubRequestKernel;
use Silverback\ApiComponentsBundle\Mcp\ToolChangeHistoryReader;
use Silverback\ApiComponentsBundle\Mcp\ToolRequest;
use Silverback\ApiComponentsBundle\Tests\Functional\TestBundle\Entity\DummyHtmlContent;
use Silverback\ApiComponentsBundle\Tests\Functional\TestBundle\Entity\User;
use Silverback\ApiComponentsBundle\Tests\Helper\ChangeHistory\ChangeHistoryDatabaseTrait;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;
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

#[CoversClass(ChangeHistoryAction::class)]
#[CoversClass(ChangeHistoryStateProvider::class)]
#[CoversClass(ChangeHistoryAccess::class)]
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

        $response = $this->listed(Request::create('/_/change_history_entries', 'GET', ['kind' => 'publish', 'page' => '1', 'resource' => '', 'user' => '']));
        $body = json_decode((string) $response->getContent(), true);

        self::assertSame('no-store, private', $response->headers->get('Cache-Control'));
        self::assertSame(['@id' => '/_/change_history_entries', '@type' => 'ChangeHistory', 'totalItems' => 1, 'itemsPerPage' => 30, 'page' => 1], array_diff_key($body, ['entries' => true]));
        self::assertSame(['/b'], array_column($body['entries'], 'resource'));
        self::assertSame(2, json_decode((string) $this->listed(Request::create('/_/change_history_entries'))->getContent(), true)['totalItems']);
    }

    public function test_the_list_is_searched_and_limited_by_date(): void
    {
        $this->writer()->write([['label' => 'Home'] + self::change('/a', ChangeHistoryRecorder::UPDATE)], self::CONSOLE, false);
        $this->clock->modify('+1 hour');
        $this->writer()->write([['label' => 'About'] + self::change('/b', ChangeHistoryRecorder::UPDATE)], self::CONSOLE, false);
        $resources = fn (array $query): array => array_column(json_decode((string) $this->listed(Request::create('/_/change_history_entries', 'GET', $query))->getContent(), true)['entries'], 'resource');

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

        $listed = json_decode((string) $this->listed($toolRequest())->getContent(), true)['entries'][0];
        $read = json_decode((string) $this->read($toolRequest(), $listed['id'])->getContent(), true);

        self::assertSame([['self' => false], ['self' => false]], [$listed['user'], $read['user']]);
        $this->requestStack->push($request = Request::create('/'));
        self::assertSame(['@id' => null, 'username' => 'someone@example.com'], json_decode((string) $this->read($request, $listed['id'])->getContent(), true)['user']);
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
        $total = fn (array $query, bool $isTool): int => json_decode((string) $this->listed($request($query, $isTool))->getContent(), true)['totalItems'];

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
        yield 'an unknown kind' => [['kind' => 'rename'], 'kind must be one of create, update, publish, schedule, move, reorder, restore, delete.'];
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

        $this->listed(Request::create('/_/change_history_entries', 'GET', $query));
    }

    public function test_an_entry_is_read_by_its_id(): void
    {
        $this->writer()->write([self::change('/a', ChangeHistoryRecorder::UPDATE)], self::CONSOLE, false);
        $id = json_decode((string) $this->listed(Request::create('/'))->getContent(), true)['entries'][0]['id'];

        $response = $this->read(Request::create('/'), $id);

        self::assertSame(['/a', 'no-store, private'], [json_decode((string) $response->getContent(), true)['resource'], $response->headers->get('Cache-Control')]);
        $this->expectException(NotFoundHttpException::class);
        $this->read(Request::create('/'), '00000000-0000-4000-8000-000000000000');
    }

    public function test_a_restore_must_be_sent_as_json_and_its_preview_is_a_get(): void
    {
        $this->writer()->write([self::change('/a', ChangeHistoryRecorder::DELETE)], self::CONSOLE, false);
        $id = json_decode((string) $this->listed(Request::create('/'))->getContent(), true)['entries'][0]['id'];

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

    public function test_only_a_signed_in_caller_who_can_publish_reads_or_restores_the_history(): void
    {
        foreach ([true, false] as $signedIn) {
            $isGranted = !$signedIn;
            $this->tokenStorage->setToken($signedIn ? $this->tokenStorage->getToken() : null);
            $action = $this->action($isGranted);
            $provider = $this->provider($isGranted);
            foreach ([static fn () => $provider->provide(new GetCollection(), [], ['request' => Request::create('/')]), static fn () => $provider->provide(new Get(), ['id' => 'x'], ['request' => Request::create('/')]), static fn () => $action->preview(Request::create('/'), 'x'), static fn () => $action->restore(Request::create('/', 'POST'), 'x')] as $call) {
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
        $reader = $this->reader();
        $snapshots = $this->snapshots();
        $restore = new ChangeHistoryRestore(
            $reader,
            $snapshots,
            $this->fieldAccess(),
            new ChangeHistoryRecorder($snapshots, $this->writer(), $this->publishableAttributeReader, $this->tokenStorage, new RequestStack(), new RequestedDeletions()),
            $this->registry,
            $this->iriConverter(),
            $this->publishableAttributeReader,
            new UploadableAttributeReader($this->registry, true),
            new SubRequestKernel($this->createStub(HttpKernelInterface::class)),
            $this->requestStack,
            new EventDispatcher(),
        );

        return new ChangeHistoryAction($this->access($isGranted), $restore);
    }

    private function provider(bool $isGranted = true): ChangeHistoryStateProvider
    {
        return new ChangeHistoryStateProvider($this->reader(), $this->access($isGranted), $this->urlGenerator());
    }

    private function listed(Request $request): Response
    {
        return $this->provider()->provide(new GetCollection(), [], ['request' => $request]);
    }

    private function read(Request $request, string $id): Response
    {
        return $this->provider()->provide(new Get(), ['id' => $id], ['request' => $request]);
    }

    private function access(bool $isGranted): ChangeHistoryAccess
    {
        $authorizationChecker = $this->createStub(AuthorizationCheckerInterface::class);
        $authorizationChecker->method('isGranted')->willReturn($isGranted);

        return new ChangeHistoryAccess(new PublishableStatusChecker($this->registry, $this->publishableAttributeReader, $authorizationChecker, "is_granted('ROLE_CMS_ADMIN')"), $this->tokenStorage);
    }

    private function reader(): ToolChangeHistoryReader
    {
        return new ToolChangeHistoryReader(new ChangeHistoryReader($this->writer(), $this->registry, $this->iriConverter(), $this->urlGenerator(), User::class, $this->fieldAccess(), $this->statusChecker()), $this->requestStack, $this->tokenStorage, $this->iriConverter());
    }

    private function urlGenerator(): UrlGeneratorInterface
    {
        $urlGenerator = $this->createStub(UrlGeneratorInterface::class);
        $urlGenerator->method('generate')->willReturnCallback(static fn (string $name, array $parameters = []): string => '/_/change_history_entries' . (isset($parameters['id']) ? '/' . $parameters['id'] : ''));

        return $urlGenerator;
    }

    /**
     * @return array{resourceIri: string, resourceClass: string, kind: string, label: ?string, before: ?array<string, mixed>, after: ?array<string, mixed>}
     */
    private static function change(string $iri, string $kind): array
    {
        return ['resourceIri' => $iri, 'resourceClass' => DummyHtmlContent::class, 'kind' => $kind, 'label' => null, 'before' => ['x' => 1], 'after' => ['x' => 2]];
    }
}
