<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Tests\DataProvider\StateProvider;

use ApiPlatform\Metadata\GetCollection;
use ApiPlatform\State\ProviderInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Silverback\ApiComponentsBundle\DataProvider\StateProvider\QueryStringStateProvider;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;

class QueryStringStateProviderTest extends TestCase
{
    /**
     * @return iterable<string, array{string}>
     */
    public static function refusedQueryStrings(): iterable
    {
        yield 'a byte that is never UTF-8' => ['search=%FF'];
        yield 'a raw byte that is never UTF-8' => ["search=\xFF"];
        yield 'a character cut short' => ['search=%C3'];
        yield 'a second value' => ['search=a&pages[]=b&pages[]=%FF'];
        yield 'a key' => ['filter[%FF]=a'];
        yield 'a NUL byte' => ['search=a%00b'];
    }

    #[DataProvider('refusedQueryStrings')]
    public function test_a_query_string_a_database_refuses_is_a_400_and_nothing_is_read(string $queryString): void
    {
        $inner = $this->createMock(ProviderInterface::class);
        $inner->expects(self::never())->method('provide');

        $this->expectExceptionObject(new BadRequestHttpException('The query string must be valid UTF-8 and must not contain a NUL byte.'));
        (new QueryStringStateProvider($inner))->provide(new GetCollection(), [], ['request' => self::request($queryString)]);
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function acceptedContexts(): iterable
    {
        yield 'no request' => [[]];
        yield 'no query string' => [['request' => new Request()]];
        yield 'encoded UTF-8' => [['request' => self::request('search=caf%C3%A9+%F0%9F%8D%B0&pages[]=%2F_%2Fpages')]];
        $errorRequest = self::request('search=%FF');
        $errorRequest->attributes->set('exception', new BadRequestHttpException());
        yield 'the request the error itself is rendered with' => [['request' => $errorRequest]];
        yield 'an encoded percent sign before two zeros' => [['request' => self::request('search=100%2500')]];
    }

    /**
     * @param array<string, mixed> $context
     */
    #[DataProvider('acceptedContexts')]
    public function test_the_read_goes_ahead_with(array $context): void
    {
        $operation = new GetCollection();
        $result = [new \stdClass()];
        $inner = $this->createMock(ProviderInterface::class);
        $inner->expects(self::once())->method('provide')->with($operation, ['id' => 'x'], $context)->willReturn($result);

        self::assertSame($result, (new QueryStringStateProvider($inner))->provide($operation, ['id' => 'x'], $context));
    }

    private static function request(string $queryString): Request
    {
        return new Request(server: ['QUERY_STRING' => $queryString]);
    }
}
