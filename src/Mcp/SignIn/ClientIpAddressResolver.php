<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Mcp\SignIn;

use Symfony\Component\HttpFoundation\Request;

final readonly class ClientIpAddressResolver implements ClientAddressResolverInterface
{
    public const string SERVICE_ID = 'silverback.api_components.mcp.sign_in.client_ip_address_resolver';

    public function resolve(Request $request): ?string
    {
        return $request->getClientIp();
    }
}
