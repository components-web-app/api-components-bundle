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
use Cwa\ApiBundle\Helper\ChangeHistory\ContributorsClaim;
use Symfony\Component\HttpFoundation\Request;

/**
 * @implements ProviderInterface<object>
 */
final readonly class ContributorsClaimStateProvider implements ProviderInterface
{
    /**
     * @param ProviderInterface<object> $decorated
     */
    public function __construct(private ProviderInterface $decorated, private ContributorsClaim $claim)
    {
    }

    public function provide(Operation $operation, array $uriVariables = [], array $context = []): object|array|null
    {
        $data = $this->decorated->provide($operation, $uriVariables, $context);

        $request = $context['request'] ?? null;
        if (!$operation instanceof HttpOperation || !$request instanceof Request || $request->isMethodSafe() || $request->attributes->has('exception')) {
            return $data;
        }
        $contributors = $this->claim->verify($request);
        if (null !== $contributors) {
            $request->attributes->set(ContributorsClaim::REQUEST_ATTRIBUTE, $contributors);
        }

        return $data;
    }
}
