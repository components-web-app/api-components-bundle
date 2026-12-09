<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Tests\Mcp;

use Composer\InstalledVersions;
use Silverback\ApiComponentsBundle\DependencyInjection\McpRequirements;

trait ApiPlatformMcpSupportTrait
{
    protected static function skipIfApiPlatformDoesNotFitTheMcpSdk(): void
    {
        if (!McpRequirements::supportsApiPlatform(class_exists(...), InstalledVersions::getVersion('api-platform/core'))) {
            self::markTestSkipped(\sprintf('api-platform/core %s does not work with mcp/sdk %s.', InstalledVersions::getPrettyVersion('api-platform/core'), InstalledVersions::getPrettyVersion('mcp/sdk')));
        }
    }
}
