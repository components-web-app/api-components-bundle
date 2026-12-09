<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Tests\Functional\TestBundle\Mcp;

use Mcp\Capability\Attribute\McpTool;

final class ApplicationTool
{
    #[McpTool(name: 'greet')]
    public function greet(): string
    {
        return 'Hello from the application';
    }
}
