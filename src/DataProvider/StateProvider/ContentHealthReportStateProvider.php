<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Cwa\ApiBundle\DataProvider\StateProvider;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProviderInterface;
use Cwa\ApiBundle\ApiResource\ContentHealthReport;
use Cwa\ApiBundle\Repository\Report\ContentHealthReportRepository;

/**
 * @implements ProviderInterface<ContentHealthReport>
 */
final class ContentHealthReportStateProvider implements ProviderInterface
{
    public function __construct(private readonly ContentHealthReportRepository $reports)
    {
    }

    public function provide(Operation $operation, array $uriVariables = [], array $context = []): ?ContentHealthReport
    {
        return $this->reports->fetch();
    }
}
