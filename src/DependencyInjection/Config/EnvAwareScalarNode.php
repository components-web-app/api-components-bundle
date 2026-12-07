<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\DependencyInjection\Config;

use Symfony\Component\Config\Definition\ScalarNode;

final class EnvAwareScalarNode extends ScalarNode
{
    public function setFinalValidationClosures(array $closures): void
    {
        parent::setFinalValidationClosures(array_map(
            fn (\Closure $closure): \Closure => fn (mixed $value): mixed => $this->isHandlingPlaceholder() || EnvPlaceholder::isIn($value) ? $value : $closure($value),
            $closures
        ));
    }
}
