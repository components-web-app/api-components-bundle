<?php

/*
 * This file is part of the CWA API Bundle
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Cwa\ApiBundle\DataProvider\StateProvider;

use ApiPlatform\Metadata\HttpOperation;
use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProviderInterface;
use Cwa\ApiBundle\Helper\Idempotency\IdempotencyKeys;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\User\UserInterface;

/**
 * @implements ProviderInterface<object>
 */
final readonly class IdempotencyKeyStateProvider implements ProviderInterface
{
    /**
     * @param ProviderInterface<object> $decorated
     */
    public function __construct(
        private ProviderInterface $decorated,
        private IdempotencyKeys $keys,
        private RequestStack $requestStack,
        private TokenStorageInterface $tokenStorage,
    ) {
    }

    public function provide(Operation $operation, array $uriVariables = [], array $context = []): object|array|null
    {
        $data = $this->decorated->provide($operation, $uriVariables, $context);

        $request = $context['request'] ?? null;
        $user = $this->tokenStorage->getToken()?->getUser();
        if (
            !$request instanceof Request
            || !$operation instanceof HttpOperation
            || !$user instanceof UserInterface
            || $request !== $this->requestStack->getMainRequest()
            || $request->isMethodSafe()
            || !$request->headers->has(IdempotencyKeys::HEADER)
            || $request->attributes->has(IdempotencyKeys::REQUEST_ATTRIBUTE)
        ) {
            return $data;
        }

        $key = IdempotencyKeys::parse((string) $request->headers->get(IdempotencyKeys::HEADER));
        $request->attributes->set(IdempotencyKeys::REQUEST_ATTRIBUTE, $this->keys->reserve($key, $user, $request, $operation->getClass()));

        return $data;
    }
}
