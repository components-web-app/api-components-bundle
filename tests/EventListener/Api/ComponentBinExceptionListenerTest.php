<?php

/*
 * This file is part of the CWA API Bundle
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Cwa\ApiBundle\Tests\EventListener\Api;

use Cwa\ApiBundle\EventListener\Api\ComponentBinExceptionListener;
use Cwa\ApiBundle\Exception\ComponentBinException;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;

final class ComponentBinExceptionListenerTest extends TestCase
{
    public function test_a_refusal_is_problem_json_with_its_reason_never_stored(): void
    {
        $event = $this->event(new ComponentBinException(409, 'group_full', 'Full.'));

        new ComponentBinExceptionListener()->onKernelException($event);

        $response = $event->getResponse();
        self::assertSame('{"title":"An error occurred","status":409,"detail":"Full.","reason":"group_full"}', $response?->getContent());
        self::assertSame([409, 'application/problem+json', 'no-store, private'], [$response->getStatusCode(), $response->headers->get('Content-Type'), $response->headers->get('Cache-Control')]);
        self::assertTrue($event->isAllowingCustomResponseCode());
    }

    public function test_any_other_exception_is_left_alone(): void
    {
        $event = $this->event(new \RuntimeException());

        new ComponentBinExceptionListener()->onKernelException($event);

        self::assertNull($event->getResponse());
    }

    private function event(\Throwable $exception): ExceptionEvent
    {
        return new ExceptionEvent($this->createStub(HttpKernelInterface::class), new Request(), HttpKernelInterface::MAIN_REQUEST, $exception);
    }
}
