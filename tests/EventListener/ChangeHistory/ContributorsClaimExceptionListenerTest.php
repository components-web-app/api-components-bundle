<?php

/*
 * This file is part of the CWA API Bundle
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Cwa\ApiBundle\Tests\EventListener\ChangeHistory;

use Cwa\ApiBundle\EventListener\ChangeHistory\ContributorsClaimExceptionListener;
use Cwa\ApiBundle\Exception\ContributorsClaimRefusedException;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;

final class ContributorsClaimExceptionListenerTest extends TestCase
{
    public function test_a_refused_claim_is_a_private_problem_naming_its_reason(): void
    {
        $event = $this->event(ContributorsClaimRefusedException::because('it is for another body'));

        (new ContributorsClaimExceptionListener())->onKernelException($event);

        $response = $event->getResponse();
        self::assertNotNull($response);
        self::assertSame(400, $response->getStatusCode());
        self::assertSame('application/problem+json', $response->headers->get('Content-Type'));
        self::assertSame(['title' => 'An error occurred', 'status' => 400, 'detail' => 'The contributors claim was refused: it is for another body.', 'reason' => 'contributors_claim_refused'], json_decode((string) $response->getContent(), true));
        self::assertTrue($response->headers->hasCacheControlDirective('private'));
        self::assertTrue($response->headers->hasCacheControlDirective('no-store'));
        self::assertTrue($event->isAllowingCustomResponseCode());
    }

    public function test_any_other_exception_is_left_alone(): void
    {
        $event = $this->event(new \RuntimeException('x', 0, ContributorsClaimRefusedException::because('x')));

        (new ContributorsClaimExceptionListener())->onKernelException($event);

        self::assertNull($event->getResponse());
    }

    private function event(\Throwable $exception): ExceptionEvent
    {
        return new ExceptionEvent($this->createStub(HttpKernelInterface::class), Request::create('/'), HttpKernelInterface::MAIN_REQUEST, $exception);
    }
}
