<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\EventListener\TwoFactor;

use Lexik\Bundle\JWTAuthenticationBundle\Security\Http\Cookie\JWTCookieProvider;
use Silverback\ApiComponentsBundle\Helper\TwoFactor\TwoFactorProof;
use Silverback\ApiComponentsBundle\Security\Http\AccountRequests;
use Silverback\ApiComponentsBundle\Security\Http\ProblemResponses;
use Symfony\Component\HttpKernel\Event\ResponseEvent;

final readonly class SessionCookieGuardListener
{
    private string $cookieName;

    public function __construct(private JWTCookieProvider $cookieProvider, private AccountRequests $requests)
    {
        $this->cookieName = $cookieProvider->createCookie('header.payload.signature')->getName();
    }

    public function onKernelResponse(ResponseEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }
        foreach ($event->getResponse()->headers->getCookies() as $cookie) {
            if ($cookie->getName() !== $this->cookieName || $cookie->isCleared() || !$this->isIssuedWithoutSecondFactor((string) $cookie->getValue())) {
                continue;
            }
            $response = ProblemResponses::unauthorized('Sign in again with your second factor.');
            $response->headers->setCookie($this->cookieProvider->createCookie('x.x.x', null, 1));
            $event->setResponse($response);

            return;
        }
    }

    private function isIssuedWithoutSecondFactor(string $jwt): bool
    {
        $parts = explode('.', $jwt);
        $payload = 3 === \count($parts) ? json_decode((string) base64_decode(strtr($parts[1], '-_', '+/'), true), true) : null;
        if (!\is_array($payload) || true === ($payload[TwoFactorProof::CLAIM] ?? null) || !\is_string($payload['id'] ?? null)) {
            return false;
        }

        return true === $this->requests->find($payload['id'], false)?->isTwoFactorEnabled();
    }
}
