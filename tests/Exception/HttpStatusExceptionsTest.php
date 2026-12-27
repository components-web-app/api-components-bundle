<?php

/*
 * This file is part of the CWA API Bundle
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Cwa\ApiBundle\Tests\Exception;

use ApiPlatform\Metadata\Exception\HttpExceptionInterface;
use Cwa\ApiBundle\Exception\ApiPlatformAuthenticationException;
use Cwa\ApiBundle\Exception\ContributorsClaimRefusedException;
use Cwa\ApiBundle\Exception\DisallowedRequestOriginException;
use Cwa\ApiBundle\Exception\HttpCachePurgeAllFailedException;
use Cwa\ApiBundle\Exception\HttpCachePurgeFailedException;
use Cwa\ApiBundle\Exception\UnparseableRequestHeaderException;
use Cwa\ApiBundle\Exception\UserDisabledException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class HttpStatusExceptionsTest extends TestCase
{
    public static function exceptions(): iterable
    {
        yield 'an unparseable request header' => [new UnparseableRequestHeaderException('x'), 400];
        yield 'a disallowed request origin' => [new DisallowedRequestOriginException('x'), 400];
        yield 'a refused contributors claim' => [ContributorsClaimRefusedException::because('x'), 400];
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
