<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Tests\EventListener\Api;

use PHPUnit\Framework\TestCase;
use Silverback\ApiComponentsBundle\EventListener\Api\PublishPermissionExceptionListener;
use Silverback\ApiComponentsBundle\Exception\PublishPermissionRequiredException;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\HttpKernelInterface;

final class PublishPermissionExceptionListenerTest extends TestCase
{
    public function test_a_refusal_found_anywhere_in_the_chain_answers_with_its_detail_and_reason_privately(): void
    {
        $event = self::event(new \RuntimeException('wrapped', 0, new PublishPermissionRequiredException('publish_permission_delete', 'Not yet.')));

        (new PublishPermissionExceptionListener())->onKernelException($event);

        $response = $event->getResponse();
        self::assertNotNull($response);
        self::assertSame([403, 'application/problem+json', true, true], [$response->getStatusCode(), $response->headers->get('Content-Type'), $response->headers->hasCacheControlDirective('private'), $response->headers->hasCacheControlDirective('no-store')]);
        self::assertSame(['title' => 'An error occurred', 'status' => 403, 'detail' => 'Not yet.', 'reason' => 'publish_permission_delete'], json_decode((string) $response->getContent(), true));
        self::assertTrue($event->isAllowingCustomResponseCode());
    }

    public function test_any_other_exception_is_left_alone(): void
    {
        $event = self::event(new AccessDeniedHttpException('other', new \LogicException()));

        (new PublishPermissionExceptionListener())->onKernelException($event);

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
