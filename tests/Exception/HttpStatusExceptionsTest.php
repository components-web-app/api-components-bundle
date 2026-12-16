<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Tests\Exception;

use ApiPlatform\Metadata\Exception\HttpExceptionInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Silverback\ApiComponentsBundle\Exception\ApiPlatformAuthenticationException;
use Silverback\ApiComponentsBundle\Exception\DisallowedRequestOriginException;
use Silverback\ApiComponentsBundle\Exception\HttpCachePurgeAllFailedException;
use Silverback\ApiComponentsBundle\Exception\HttpCachePurgeFailedException;
use Silverback\ApiComponentsBundle\Exception\UnparseableRequestHeaderException;
use Silverback\ApiComponentsBundle\Exception\UserDisabledException;

final class HttpStatusExceptionsTest extends TestCase
{
    public static function exceptions(): iterable
    {
        yield 'an unparseable request header' => [new UnparseableRequestHeaderException('x'), 400];
        yield 'a disallowed request origin' => [new DisallowedRequestOriginException('x'), 400];
        yield 'an API Platform authentication failure' => [new ApiPlatformAuthenticationException('x'), 401];
        yield 'a disabled user' => [new UserDisabledException('x'), 401];
        yield 'a failed purge' => [new HttpCachePurgeFailedException('x'), 502];
        yield 'a failed purge of everything' => [new HttpCachePurgeAllFailedException('x'), 502];
    }

    #[DataProvider('exceptions')]
    public function test_api_platform_answers_a_bundle_exception_with_its_own_status_and_no_headers(\Throwable $exception, int $status): void
    {
        self::assertInstanceOf(HttpExceptionInterface::class, $exception);
        self::assertSame([$status, []], [$exception->getStatusCode(), $exception->getHeaders()]);
    }
}
