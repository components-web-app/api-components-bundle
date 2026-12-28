<?php

/*
 * This file is part of the CWA API Bundle
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Cwa\ApiBundle\Tests\DataProvider\StateProvider;

use ApiPlatform\Metadata\GraphQl\Mutation;
use ApiPlatform\Metadata\Operation;
use ApiPlatform\Metadata\Patch;
use ApiPlatform\State\ProviderInterface;
use Cwa\ApiBundle\DataProvider\StateProvider\IdempotencyKeyStateProvider;
use Cwa\ApiBundle\Exception\IdempotencyKeyException;
use Cwa\ApiBundle\Helper\Idempotency\IdempotencyKeys;
use Cwa\ApiBundle\Helper\Idempotency\IdempotencyReservation;
use Cwa\ApiBundle\Tests\Helper\Idempotency\InMemoryIdempotencyKeys;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorage;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\User\InMemoryUser;

final class IdempotencyKeyStateProviderTest extends TestCase
{
    private const string KEY = '6f1c2d3e-4b5a-4c6d-8e7f-9a0b1c2d3e4f';

    private IdempotencyKeys $keys;
    private RequestStack $requestStack;
    private TokenStorage $tokenStorage;
    private \stdClass $data;

    protected function setUp(): void
    {
        [$this->keys] = InMemoryIdempotencyKeys::create();
        $this->requestStack = new RequestStack();
        $this->tokenStorage = new TokenStorage();
        $this->tokenStorage->setToken(new UsernamePasswordToken(new InMemoryUser('alice', null), 'main'));
        $this->data = new \stdClass();
    }

    public function test_a_signed_in_main_write_with_a_key_reserves_it_after_the_read_for_the_operation_class(): void
    {
        $request = $this->mainRequest();

        self::assertSame($this->data, $this->provider()->provide(new Patch(class: \stdClass::class), [], ['request' => $request]));

        $reservation = $request->attributes->get(IdempotencyKeys::REQUEST_ATTRIBUTE);
        self::assertInstanceOf(IdempotencyReservation::class, $reservation);
        self::assertSame(self::KEY, $reservation->key);
        self::assertSame(['in_progress', \stdClass::class, 'PATCH'], [$this->keys->find(self::KEY)?->status, $this->keys->find(self::KEY)?->resourceClass, $this->keys->find(self::KEY)?->method]);
    }

    /**
     * @return iterable<string, array{\Closure(self): array{Operation, array<string, mixed>}}>
     */
    public static function ignored(): iterable
    {
        yield 'no request' => [static fn (self $test): array => [new Patch(), []]];
        yield 'no key' => [static fn (self $test): array => [new Patch(), ['request' => $test->mainRequest(headers: [])]]];
        yield 'a safe method' => [static fn (self $test): array => [new Patch(), ['request' => $test->mainRequest('GET')]]];
        yield 'a sub-request' => [static fn (self $test): array => [new Patch(), ['request' => Request::create('/x', 'PATCH', server: ['HTTP_IDEMPOTENCY_KEY' => self::KEY])]]];
        yield 'not an HTTP operation' => [static fn (self $test): array => [new Mutation(), ['request' => $test->mainRequest()]]];
        yield 'already reserved' => [static fn (self $test): array => [new Patch(), ['request' => $test->mainRequest(attributes: [IdempotencyKeys::REQUEST_ATTRIBUTE => true])]]];
        yield 'anonymous' => [static function (self $test): array {
            $test->tokenStorage->setToken(null);

            return [new Patch(), ['request' => $test->mainRequest()]];
        }];
    }

    /**
     * @param \Closure(self): array{Operation, array<string, mixed>} $arrange
     */
    #[DataProvider('ignored')]
    public function test_anything_else_reserves_nothing(\Closure $arrange): void
    {
        [$operation, $context] = $arrange($this);

        self::assertSame($this->data, $this->provider()->provide($operation, [], $context));

        self::assertNull($this->keys->find(self::KEY));
    }

    public function test_a_key_that_is_not_a_uuid_is_refused(): void
    {
        $this->expectExceptionObject(IdempotencyKeyException::invalid());

        $this->provider()->provide(new Patch(), [], ['request' => $this->mainRequest(headers: ['HTTP_IDEMPOTENCY_KEY' => 'nope'])]);
    }

    public function test_a_read_that_fails_reserves_nothing(): void
    {
        $inner = $this->createStub(ProviderInterface::class);
        $inner->method('provide')->willThrowException(new \RuntimeException('denied'));

        try {
            (new IdempotencyKeyStateProvider($inner, $this->keys, $this->requestStack, $this->tokenStorage))->provide(new Patch(), [], ['request' => $this->mainRequest()]);
        } catch (\RuntimeException) {
        }

        self::assertNull($this->keys->find(self::KEY));
    }

    /**
     * @param array<string, string> $headers
     * @param array<string, mixed>  $attributes
     */
    public function mainRequest(string $method = 'PATCH', array $headers = ['HTTP_IDEMPOTENCY_KEY' => self::KEY], array $attributes = []): Request
    {
        $request = Request::create('/x', $method, server: $headers, content: '{}');
        $request->attributes->add($attributes);
        $this->requestStack->push($request);

        return $request;
    }

    private function provider(): IdempotencyKeyStateProvider
    {
        $inner = $this->createStub(ProviderInterface::class);
        $inner->method('provide')->willReturn($this->data);

        return new IdempotencyKeyStateProvider($inner, $this->keys, $this->requestStack, $this->tokenStorage);
    }
}
