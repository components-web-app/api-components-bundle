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

use Symfony\Component\Config\Definition\Builder\ScalarNodeDefinition;
use Symfony\Component\Config\Definition\ScalarNode;

final class EnvAwareScalarNodeDefinition extends ScalarNodeDefinition
{
    protected function instantiateNode(): ScalarNode
    {
        return new EnvAwareScalarNode($this->name, $this->parent, $this->pathSeparator);
    }
}
