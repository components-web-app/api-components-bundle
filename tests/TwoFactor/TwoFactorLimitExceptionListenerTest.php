<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Tests\TwoFactor;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Silverback\ApiComponentsBundle\TwoFactor\EventListener\TwoFactorLimitExceptionListener;
use Silverback\ApiComponentsBundle\TwoFactor\Exception\TwoFactorLimitException;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;

#[CoversClass(TwoFactorLimitExceptionListener::class)]
final class TwoFactorLimitExceptionListenerTest extends TestCase
{
    public function test_a_lock_answers_with_its_reason_until_and_retry_after(): void
    {
        $event = self::event(new \RuntimeException('wrapped', 0, new TwoFactorLimitException(TwoFactorLimitException::LOCKED, 120, 'Blocked.', new \DateTimeImmutable('2026-12-02T12:00:00+00:00'))));

        (new TwoFactorLimitExceptionListener())->onKernelException($event);

        $response = $event->getResponse();
        self::assertNotNull($response);
        self::assertSame(429, $response->getStatusCode());
        self::assertSame('application/problem+json', $response->headers->get('Content-Type'));
        self::assertSame('120', $response->headers->get('Retry-After'));
        self::assertTrue($response->headers->hasCacheControlDirective('private'));
        self::assertTrue($response->headers->hasCacheControlDirective('no-store'));
        self::assertSame(['title' => 'An error occurred', 'status' => 429, 'detail' => 'Blocked.', 'reason' => 'two_factor_locked', 'until' => '2026-12-02T12:00:00+00:00'], json_decode((string) $response->getContent(), true));
        self::assertTrue($event->isAllowingCustomResponseCode());
    }

    public function test_a_limit_without_an_until_has_no_until(): void
    {
        $event = self::event(new TwoFactorLimitException(TwoFactorLimitException::TOO_MANY_REQUESTS, 30, 'Slow down.'));

        (new TwoFactorLimitExceptionListener())->onKernelException($event);

        self::assertSame(['title' => 'An error occurred', 'status' => 429, 'detail' => 'Slow down.', 'reason' => 'too_many_requests'], json_decode((string) $event->getResponse()?->getContent(), true));
    }

    public function test_any_other_exception_is_left_alone(): void
    {
        $event = self::event(new \RuntimeException('other', 0, new \LogicException()));

        (new TwoFactorLimitExceptionListener())->onKernelException($event);

        self::assertNull($event->getResponse());
    }

    private static function event(\Throwable $exception): ExceptionEvent
    {
        return new ExceptionEvent(new class implements HttpKernelInterface {
            public function handle(Request $request, int $type = self::MAIN_REQUEST, bool $catch = true): never
            {
                throw new \LogicException();
            }
        }, new Request(), HttpKernelInterface::MAIN_REQUEST, $exception);
    }
}
