<?php

/*
 * This file is part of the CWA API Bundle
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Cwa\ApiBundle\Tests\EventListener\Idempotency;

use Cwa\ApiBundle\EventListener\Idempotency\IdempotencyKeyListener;
use Cwa\ApiBundle\Exception\IdempotencyKeyException;
use Cwa\ApiBundle\Exception\IdempotentReplayException;
use Cwa\ApiBundle\Helper\Idempotency\IdempotencyKeys;
use Cwa\ApiBundle\Helper\Idempotency\StoredIdempotencyKey;
use Cwa\ApiBundle\Helper\SubRequest\SubRequestKernel;
use Cwa\ApiBundle\Tests\Helper\Idempotency\InMemoryIdempotencyKeys;
use Doctrine\ORM\EntityManager;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\Security\Core\User\InMemoryUser;

final class IdempotencyKeyListenerTest extends TestCase
{
    private const string KEY = '6f1c2d3e-4b5a-4c6d-8e7f-9a0b1c2d3e4f';

    private IdempotencyKeys $keys;
    private EntityManager $entityManager;
    /** @var list<Request> */
    private array $subRequests = [];

    protected function setUp(): void
    {
        [$this->keys, $this->entityManager] = InMemoryIdempotencyKeys::create();
    }

    public function test_a_replay_is_the_first_status_with_the_current_resource_read_without_the_request_headers(): void
    {
        $request = Request::create('/component/x?published=true', 'PATCH', cookies: ['api_components' => 'jwt'], server: ['HTTP_IDEMPOTENCY_KEY' => self::KEY, 'HTTP_IF_MATCH' => '"1"', 'HTTP_X_CWA_CONTRIBUTORS' => 'jws', 'CONTENT_TYPE' => 'application/merge-patch+json', 'HTTP_ACCEPT' => 'application/ld+json'], content: '{}');
        $event = $this->exceptionEvent($request, new IdempotentReplayException(self::stored(201, '/component/x', 4)));

        $this->listener(new Response('{"html":"now"}', 200, ['ETag' => '"5"']))->onKernelException($event);

        $response = $event->getResponse();
        self::assertNotNull($response);
        self::assertSame([201, '{"html":"now"}', 'true', '4', '"5"'], [$response->getStatusCode(), $response->getContent(), $response->headers->get('Idempotent-Replayed'), $response->headers->get('X-CWA-Idempotent-Version'), $response->headers->get('ETag')]);
        self::assertTrue($event->isAllowingCustomResponseCode());
        self::assertSame(['no-store' => true, 'private' => true], self::cacheControl($response));
        [$read] = $this->subRequests;
        self::assertSame(['GET', '/component/x', [], 'jwt', 'application/ld+json'], [$read->getMethod(), $read->getPathInfo(), $read->query->all(), $read->cookies->get('api_components'), $read->headers->get('Accept')]);
        foreach (['Idempotency-Key', 'If-Match', 'X-CWA-Contributors', 'Content-Type'] as $header) {
            self::assertFalse($read->headers->has($header), $header);
        }
    }

    public function test_a_replay_of_a_recorded_response_is_that_response_exactly_with_no_read(): void
    {
        $first = new StoredIdempotencyKey(self::KEY, 'owner', 'fingerprint', 'POST', '/orders/1/payments', null, 'completed', null, null, 502, null, 4, new \DateTimeImmutable(), ['Content-Type' => ['application/problem+json'], 'Link' => ['<a>', '<b>']], '{"status":502}', new \DateTimeImmutable());
        $event = $this->exceptionEvent(Request::create('/orders/1/payments', 'POST'), new IdempotentReplayException($first));

        $this->listener(new Response('{"html":"now"}'))->onKernelException($event);

        $response = $event->getResponse();
        self::assertNotNull($response);
        self::assertSame([502, '{"status":502}', 'application/problem+json', ['<a>', '<b>'], 'true', '4'], [$response->getStatusCode(), $response->getContent(), $response->headers->get('Content-Type'), $response->headers->all('link'), $response->headers->get('Idempotent-Replayed'), $response->headers->get('X-CWA-Idempotent-Version')]);
        self::assertSame(['no-store' => true, 'private' => true], self::cacheControl($response));
        self::assertTrue($event->isAllowingCustomResponseCode());
        self::assertSame([], $this->subRequests);
    }

    public function test_the_response_to_a_completed_write_is_recorded_as_it_was_sent(): void
    {
        $request = $this->reserved();
        $this->keys->complete($request->attributes->get(IdempotencyKeys::REQUEST_ATTRIBUTE), 201, '/x', 6);

        $this->listener(new Response())->onLateKernelResponse($this->responseEvent($request, new Response('{"status":"failed"}', 422, ['Content-Type' => 'application/problem+json'])));

        $stored = $this->keys->find(self::KEY);
        self::assertSame([422, '{"status":"failed"}', ['Content-Type' => ['application/problem+json']]], [$stored?->responseStatus, $stored?->responseBody, $stored?->responseHeaders]);
    }

    public function test_no_response_is_recorded_for_a_sub_request_or_a_reservation_that_did_not_complete(): void
    {
        $request = $this->reserved();
        $completed = $this->reserved('0a1b2c3d-4e5f-4a6b-8c7d-9e0f1a2b3c4d');
        $this->keys->complete($completed->attributes->get(IdempotencyKeys::REQUEST_ATTRIBUTE), 200, '/x', 6);

        $this->listener(new Response())->onLateKernelResponse($this->responseEvent($request, new Response('{}')));
        $this->listener(new Response())->onLateKernelResponse(new ResponseEvent($this->createStub(HttpKernelInterface::class), $completed, HttpKernelInterface::SUB_REQUEST, new Response('{}')));
        $this->listener(new Response())->onLateKernelResponse($this->responseEvent(Request::create('/x', 'PATCH'), new Response('{}')));

        self::assertSame(['in_progress', false], [$this->keys->find(self::KEY)?->status, $this->keys->find(self::KEY)?->isResponded()]);
        self::assertFalse($this->keys->find('0a1b2c3d-4e5f-4a6b-8c7d-9e0f1a2b3c4d')?->isResponded());
    }

    public function test_a_response_that_cannot_be_recorded_is_logged_and_still_sent(): void
    {
        $request = $this->reserved();
        $this->keys->complete($request->attributes->get(IdempotencyKeys::REQUEST_ATTRIBUTE), 200, '/x', 6);
        $this->entityManager->getConnection()->executeStatement('DROP TABLE _acb_idempotency_key');
        $logger = new class extends AbstractLogger {
            /** @var list<string> */
            public array $records = [];

            public function log($level, \Stringable|string $message, array $context = []): void
            {
                $this->records[] = $level . ' ' . strtr((string) $message, ['{message}' => \is_string($context['message'] ?? null) ? $context['message'] : '']) . ' ' . (($context['exception'] ?? null) instanceof \Throwable ? 'exception' : '');
            }
        };

        $this->listener(new Response(), $logger)->onLateKernelResponse($event = $this->responseEvent($request, new Response('{}')));

        self::assertSame('{}', $event->getResponse()->getContent());
        self::assertCount(1, $logger->records);
        self::assertMatchesRegularExpression('/^error The response to a request with an idempotency key could not be recorded: .*_acb_idempotency_key.* exception$/s', $logger->records[0]);
        $this->listener(new Response())->onLateKernelResponse($this->responseEvent($request, new Response('{}')));
    }

    public function test_a_replay_with_no_content_or_no_resource_or_one_no_longer_readable_has_no_body(): void
    {
        foreach ([self::stored(204, '/component/x', null), self::stored(200, null, null), self::stored(null, '/component/x', 3)] as $i => $first) {
            $event = $this->exceptionEvent(Request::create('/x', 'PATCH'), new IdempotentReplayException($first));
            $this->listener(2 === $i ? new NotFoundHttpException() : new Response('body'))->onKernelException($event);

            $response = $event->getResponse();
            self::assertNotNull($response);
            self::assertSame([[204, null], [200, null], [200, '3']][$i], [$response->getStatusCode(), $response->headers->get('X-CWA-Idempotent-Version')]);
            self::assertSame('', $response->getContent());
            self::assertSame('true', $response->headers->get('Idempotent-Replayed'));
        }
        self::assertCount(1, $this->subRequests);
    }

    public function test_a_refusal_is_a_private_problem_with_its_reason_and_the_first_outcome(): void
    {
        $event = $this->exceptionEvent(Request::create('/x', 'PATCH'), IdempotencyKeyException::reused(self::stored(200, '/component/x', 4)));

        $this->listener(new Response())->onKernelException($event);

        $response = $event->getResponse();
        self::assertNotNull($response);
        self::assertSame([422, 'application/problem+json'], [$response->getStatusCode(), $response->headers->get('Content-Type')]);
        self::assertSame(['title' => 'An error occurred', 'status' => 422, 'detail' => 'This idempotency key was already used for another request.', 'reason' => 'idempotency_key_reused', 'idempotencyKey' => ['status' => 'completed', 'responseStatus' => 200, 'resource' => '/component/x', 'version' => 4]], json_decode((string) $response->getContent(), true));
        self::assertSame(['no-store' => true, 'private' => true], self::cacheControl($response));
        self::assertTrue($event->isAllowingCustomResponseCode());
    }

    public function test_a_refusal_with_no_outcome_has_none_and_keeps_its_headers(): void
    {
        $event = $this->exceptionEvent(Request::create('/x', 'PATCH'), IdempotencyKeyException::inProgress(12));
        $invalid = $this->exceptionEvent(Request::create('/x', 'PATCH'), IdempotencyKeyException::invalid());

        $this->listener(new Response())->onKernelException($event);
        $this->listener(new Response())->onKernelException($invalid);

        self::assertSame('12', $event->getResponse()?->headers->get('Retry-After'));
        self::assertSame(['status' => 'in_progress'], json_decode((string) $event->getResponse()?->getContent(), true)['idempotencyKey']);
        self::assertArrayNotHasKey('idempotencyKey', json_decode((string) $invalid->getResponse()?->getContent(), true));
    }

    public function test_any_other_exception_is_left_alone(): void
    {
        $event = $this->exceptionEvent(Request::create('/x', 'PATCH'), new \RuntimeException('other'));

        $this->listener(new Response())->onKernelException($event);

        self::assertNull($event->getResponse());
    }

    public function test_a_response_releases_a_reservation_that_did_not_complete(): void
    {
        $request = $this->reserved();

        $this->listener(new Response())->onKernelResponse($this->responseEvent($request, $response = new Response()));

        self::assertNull($this->keys->find(self::KEY));
        self::assertFalse($response->headers->has('X-CWA-Idempotent-Version'));
    }

    public function test_a_response_to_a_completed_write_carries_the_version_it_made_and_keeps_the_key(): void
    {
        $request = $this->reserved();
        $this->keys->complete($request->attributes->get(IdempotencyKeys::REQUEST_ATTRIBUTE), 200, '/x', 6);
        $noVersion = $this->reserved('0a1b2c3d-4e5f-4a6b-8c7d-9e0f1a2b3c4d');
        $this->keys->complete($noVersion->attributes->get(IdempotencyKeys::REQUEST_ATTRIBUTE), 204, '/x', null);

        $this->listener(new Response())->onKernelResponse($this->responseEvent($request, $response = new Response()));
        $this->listener(new Response())->onKernelResponse($this->responseEvent($noVersion, $other = new Response()));

        self::assertSame('6', $response->headers->get('X-CWA-Idempotent-Version'));
        self::assertFalse($other->headers->has('X-CWA-Idempotent-Version'));
        self::assertSame('completed', $this->keys->find(self::KEY)?->status);
    }

    public function test_a_sub_request_or_a_request_with_no_reservation_is_left_alone(): void
    {
        $request = $this->reserved();

        $this->listener(new Response())->onKernelResponse(new ResponseEvent($this->createStub(HttpKernelInterface::class), $request, HttpKernelInterface::SUB_REQUEST, new Response()));
        $this->listener(new Response())->onKernelResponse($this->responseEvent(Request::create('/x'), new Response()));

        self::assertSame('in_progress', $this->keys->find(self::KEY)?->status);
    }

    private function reserved(string $key = self::KEY): Request
    {
        $request = Request::create('/x', 'PATCH');
        $request->attributes->set(IdempotencyKeys::REQUEST_ATTRIBUTE, $this->keys->reserve($key, new InMemoryUser('alice', null), $request, null));

        return $request;
    }

    private static function stored(?int $status, ?string $resource, ?int $version): StoredIdempotencyKey
    {
        return new StoredIdempotencyKey(self::KEY, 'owner', 'fingerprint', 'PATCH', '/component/x', null, 'completed', null, null, $status, $resource, $version, new \DateTimeImmutable());
    }

    /**
     * @return array<string, bool|string>
     */
    private static function cacheControl(Response $response): array
    {
        $directives = $response->headers->getCacheControlDirective('no-store') ? ['no-store' => true] : [];
        $directives['private'] = $response->headers->hasCacheControlDirective('private');
        $directives += $response->headers->hasCacheControlDirective('s-maxage') ? ['s-maxage' => true] : [];

        return $directives;
    }

    private function exceptionEvent(Request $request, \Throwable $exception): ExceptionEvent
    {
        return new ExceptionEvent($this->createStub(HttpKernelInterface::class), $request, HttpKernelInterface::MAIN_REQUEST, $exception);
    }

    private function responseEvent(Request $request, Response $response): ResponseEvent
    {
        return new ResponseEvent($this->createStub(HttpKernelInterface::class), $request, HttpKernelInterface::MAIN_REQUEST, $response);
    }

    private function listener(Response|\Throwable $answer, ?LoggerInterface $logger = null): IdempotencyKeyListener
    {
        $kernel = $this->createStub(HttpKernelInterface::class);
        $kernel->method('handle')->willReturnCallback(function (Request $request) use ($answer): Response {
            $this->subRequests[] = $request;
            if ($answer instanceof \Throwable) {
                throw $answer;
            }

            return $answer;
        });

        return new IdempotencyKeyListener($this->keys, new SubRequestKernel($kernel), $logger);
    }
}
