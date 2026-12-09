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
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;
use Symfony\Component\HttpKernel\Exception\UnsupportedMediaTypeHttpException;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

final readonly class SignedInAdmin
{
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
        if (1 !== preg_match('~\Aapplication/json\s*(?:;|\z)~i', (string) $request->headers->get('Content-Type'))) {
            throw new UnsupportedMediaTypeHttpException('The content type must be application/json.');
        }
        $body = json_decode($request->getContent(), true);

        return \is_array($body) ? $body : throw new UnprocessableEntityHttpException('The body must be a JSON object.');
    }
}
