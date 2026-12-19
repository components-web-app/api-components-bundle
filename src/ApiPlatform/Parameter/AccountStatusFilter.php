<?php

/*
 * This file is part of the CWA API Bundle
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Cwa\ApiBundle\ApiPlatform\Parameter;

use ApiPlatform\Doctrine\Orm\Filter\FilterInterface;
use ApiPlatform\Doctrine\Orm\Util\QueryNameGeneratorInterface;
use ApiPlatform\Metadata\BackwardCompatibleFilterDescriptionTrait;
use ApiPlatform\Metadata\JsonSchemaFilterInterface;
use ApiPlatform\Metadata\Operation;
use ApiPlatform\Metadata\Parameter;
use Cwa\ApiBundle\Helper\User\AccountStatus;
use Doctrine\ORM\QueryBuilder;

final class AccountStatusFilter implements FilterInterface, JsonSchemaFilterInterface
{
    use BackwardCompatibleFilterDescriptionTrait;

    public function apply(QueryBuilder $queryBuilder, QueryNameGeneratorInterface $queryNameGenerator, string $resourceClass, ?Operation $operation = null, array $context = []): void
    {
        $alias = $queryBuilder->getRootAliases()[0];
        $status = AccountStatus::from($context['parameter']->getValue());
        $enabled = $queryNameGenerator->generateParameterName('enabled');
        $queryBuilder
            ->andWhere("$alias.enabled = :$enabled")
            ->setParameter($enabled, AccountStatus::Disabled !== $status);

        if (AccountStatus::Disabled !== $status) {
            $verified = $queryNameGenerator->generateParameterName('emailAddressVerified');
            $queryBuilder
                ->andWhere("$alias.emailAddressVerified = :$verified")
                ->setParameter($verified, AccountStatus::Active === $status);
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function getSchema(Parameter $parameter): array
    {
        return ['type' => 'string', 'enum' => array_column(AccountStatus::cases(), 'value')];
    }
}
