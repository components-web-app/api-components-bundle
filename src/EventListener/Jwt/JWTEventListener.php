<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\EventListener\Jwt;

use Lexik\Bundle\JWTAuthenticationBundle\Event\AuthenticationSuccessEvent;
use Lexik\Bundle\JWTAuthenticationBundle\Event\JWTAuthenticatedEvent;
use Lexik\Bundle\JWTAuthenticationBundle\Event\JWTCreatedEvent;
use Lexik\Bundle\JWTAuthenticationBundle\Security\Http\Cookie\JWTCookieProvider;
use Silverback\ApiComponentsBundle\DataCollector\CwaCollectorData;
use Silverback\ApiComponentsBundle\Entity\User\AbstractUser;
use Silverback\ApiComponentsBundle\Event\JWTRefreshedEvent;
use Silverback\ApiComponentsBundle\Helper\TwoFactor\TwoFactorProof;
use Silverback\ApiComponentsBundle\Mercure\MercureAuthorization;
use Silverback\ApiComponentsBundle\Security\JWTManager;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\Security\Core\Role\RoleHierarchy;
use Symfony\Contracts\Service\ResetInterface;

/**
 * @author Daniel West <daniel@silverback.is>
 * @author Vincent Chalamon <vincent@les-tilleuls.coop>
 */
final class JWTEventListener implements ResetInterface
{
    private ?string $token = null;
    private readonly string $jwtCookieName;

    public function __construct(
        private readonly RoleHierarchy $roleHierarchy,
        private readonly JWTCookieProvider $cookieProvider,
        private readonly MercureAuthorization $mercureAuthorization,
        private readonly ?CwaCollectorData $collectorData = null,
        private readonly ?TwoFactorProof $twoFactorProof = null,
    ) {
        $this->jwtCookieName = $cookieProvider->createCookie('header.payload.signature')->getName();
    }

    public function onJWTAuthenticationSuccess(AuthenticationSuccessEvent $event): void
    {
        if ($mercureCookie = $this->mercureAuthorization->getAuthorizationCookie()) {
            $event->getResponse()->headers->setCookie($mercureCookie);
        }
    }

    public function onJWTCreated(JWTCreatedEvent $event): void
    {
        /** @var AbstractUser $user */
        $user = $event->getUser();
        $data = $event->getData();
        $rolesAsEntities = $user->getRoles();
        $data['roles'] = $this->roleHierarchy->getReachableRoleNames($rolesAsEntities);
        $data['id'] = $user->getId();
        $data['emailAddress'] = $user->getEmailAddress();
        $data['emailAddressVerified'] = $user->isEmailAddressVerified();
        $data['newEmailAddress'] = $user->getNewEmailAddress();
        if ($this->twoFactorProof?->isProven($user)) {
            $data[TwoFactorProof::CLAIM] = true;
        }

        $event->setData($data);
    }

    public function onJWTAuthenticated(JWTAuthenticatedEvent $event): void
    {
        $event->getToken()->setAttribute(JWTManager::SESSION_CLAIM, $event->getPayload()[JWTManager::SESSION_CLAIM] ?? null);
        $event->getToken()->setAttribute(TwoFactorProof::CLAIM, true === ($event->getPayload()[TwoFactorProof::CLAIM] ?? null));
    }

    public function reset(): void
    {
        $this->token = null;
    }

    public function onJWTRefreshed(JWTRefreshedEvent $event): void
    {
        $this->token = $event->getToken();
        $this->collectorData?->recordJwtRefreshIssued();
    }

    public function onKernelResponse(ResponseEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }

        $token = $this->token;
        $this->token = null;

        $request = $event->getRequest();
        if ($request->cookies->has($this->jwtCookieName)) {
            $this->collectorData?->recordJwtCookiePresent($this->jwtCookieName);
        }

        $responseHeaders = $event->getResponse()->headers;
        if (!empty($token) && !$this->isJwtCookieCleared($responseHeaders)) {
            $responseHeaders->setCookie($this->cookieProvider->createCookie($token));
            if ($mercureCookie = $this->mercureAuthorization->getAuthorizationCookie()) {
                $responseHeaders->setCookie($mercureCookie);
            }
        }
    }

    private function isJwtCookieCleared(ResponseHeaderBag $headers): bool
    {
        return array_any($headers->getCookies(), fn (Cookie $cookie): bool => $cookie->getName() === $this->jwtCookieName && $cookie->isCleared());
    }
}
