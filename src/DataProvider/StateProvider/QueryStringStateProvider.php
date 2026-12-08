<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\DataProvider\StateProvider;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProviderInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;

/**
 * @implements ProviderInterface<object>
 */
final readonly class QueryStringStateProvider implements ProviderInterface
{
    /**
     * @param ProviderInterface<object> $decorated
     */
    public function __construct(private ProviderInterface $decorated)
    {
    }

    public function provide(Operation $operation, array $uriVariables = [], array $context = []): object|array|null
    {
        $request = $context['request'] ?? null;
        if ($request instanceof Request && !$request->attributes->has('exception')) {
            $queryString = urldecode((string) $request->server->get('QUERY_STRING'));
            if (str_contains($queryString, "\0") || !mb_check_encoding($queryString, 'UTF-8')) {
                throw new BadRequestHttpException('The query string must be valid UTF-8 and must not contain a NUL byte.');
            }
        }

        return $this->decorated->provide($operation, $uriVariables, $context);
    }
}
