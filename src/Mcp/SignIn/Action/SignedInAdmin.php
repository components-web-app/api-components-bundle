<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Mcp\SignIn\Action;

use Doctrine\ORM\EntityManagerInterface;
use Silverback\ApiComponentsBundle\Entity\User\AbstractUser;
use Silverback\ApiComponentsBundle\Mcp\SignIn\Security\AssistantToken;
use Silverback\ApiComponentsBundle\Mcp\SignIn\SignInUrls;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;
use Symfony\Component\HttpKernel\Exception\UnsupportedMediaTypeHttpException;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

final readonly class SignedInAdmin
{
    public const string CSRF = 'csrf';
    public const string CANNOT_PUBLISH = 'cannot_publish';

    /**
     * @param class-string<AbstractUser> $userClass
     */
    public function __construct(
        private TokenStorageInterface $tokenStorage,
        private AuthorizationCheckerInterface $authorizationChecker,
        private EntityManagerInterface $entityManager,
        private string $userClass,
    ) {
    }

    public static function forbidden(string $reason, string $detail): JsonResponse
    {
        return new JsonResponse(['title' => 'An error occurred', 'status' => 403, 'detail' => $detail, 'reason' => $reason], 403, ['Content-Type' => 'application/problem+json']);
    }

    public function get(): AbstractUser
    {
        $token = $this->tokenStorage->getToken();
        $user = $token?->getUser();
        if ($token instanceof AssistantToken || !$user instanceof AbstractUser || !$this->authorizationChecker->isGranted(SignInUrls::ROLE)) {
            throw new AccessDeniedException();
        }

        return $this->entityManager->find($this->userClass, $user->getId()) ?? throw new AccessDeniedException();
    }

    /**
     * @return array<array-key, mixed>
     */
    public static function json(Request $request): array
    {
        $isPatch = Request::METHOD_PATCH === $request->getMethod();
        if (1 !== preg_match($isPatch ? '~\Aapplication/(?:merge-patch\+)?json\s*(?:;|\z)~i' : '~\Aapplication/json\s*(?:;|\z)~i', (string) $request->headers->get('Content-Type'))) {
            throw new UnsupportedMediaTypeHttpException($isPatch ? 'The content type must be application/json or application/merge-patch+json.' : 'The content type must be application/json.');
        }
        $body = json_decode($request->getContent(), true);

        return \is_array($body) ? $body : throw new UnprocessableEntityHttpException('The body must be a JSON object.');
    }
}
