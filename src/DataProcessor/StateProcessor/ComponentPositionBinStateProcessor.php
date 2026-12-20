<?php

/*
 * This file is part of the CWA API Bundle
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Cwa\ApiBundle\DataProcessor\StateProcessor;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use Cwa\ApiBundle\Entity\Core\ComponentPosition;
use Cwa\ApiBundle\Helper\ComponentBin\ComponentBin;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * @implements ProcessorInterface<mixed, ComponentPosition>
 */
final readonly class ComponentPositionBinStateProcessor implements ProcessorInterface
{
    public const string OPERATION_EXTRA_PROPERTY = 'cwa_api_component_position_bin';
    public const string BIN = 'bin';
    public const string RESTORE = 'restore';

    public function __construct(private ComponentBin $bin)
    {
    }

    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): ComponentPosition
    {
        if (!$data instanceof ComponentPosition) {
            throw new NotFoundHttpException('Not Found');
        }

        if (self::RESTORE === ($operation->getExtraProperties()[self::OPERATION_EXTRA_PROPERTY] ?? null)) {
            $this->bin->restore($data);
        } else {
            $this->bin->bin($data);
        }

        return $data;
    }
}
