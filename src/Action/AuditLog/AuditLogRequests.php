<?php

/*
 * This file is part of the CWA API Bundle
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Cwa\ApiBundle\Action\AuditLog;

use Cwa\ApiBundle\Exception\AuditLogQueryException;
use Cwa\ApiBundle\Security\AdminRoles;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

final readonly class AuditLogRequests
{
    public function __construct(private AuthorizationCheckerInterface $authorizationChecker)
    {
    }

    /**
     * @param \Closure(): (array<string, mixed>|Response) $read
     */
    public function answer(\Closure $read): Response
    {
        if (!$this->authorizationChecker->isGranted(AdminRoles::USER_ADMIN)) {
            throw new AccessDeniedException('Only a user admin can read the audit log.');
        }
        try {
            $result = $read();
            $response = $result instanceof Response ? $result : new JsonResponse($result);
        } catch (AuditLogQueryException $exception) {
            $response = new JsonResponse(['title' => 'Bad Request', 'status' => 400, 'detail' => $exception->getMessage(), 'parameter' => $exception->parameter], 400, ['Content-Type' => 'application/problem+json']);
        }
        $response->headers->set('Cache-Control', 'private, no-store');

        return $response;
    }
}
