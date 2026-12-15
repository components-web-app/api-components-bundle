<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Mcp;

use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\HttpKernelInterface;

final readonly class ToolSubRequestKernel implements HttpKernelInterface
{
    public function __construct(
        private HttpKernelInterface $kernel,
        private RequestStack $requestStack,
    ) {
    }

    public function handle(Request $request, int $type = self::MAIN_REQUEST, bool $catch = true): Response
    {
        $current = $this->requestStack->getCurrentRequest();
        if (null === $current || !ToolRequest::isReadByTool($current)) {
            return $this->kernel->handle($request, $type, $catch);
        }
        ToolRequest::mark($this->requestStack->getMainRequest(), $request);
        $response = $this->kernel->handle($request, $type, $catch);
        $refusedListing = ToolRequest::getRefusedListing($request);
        if (null !== $refusedListing) {
            ToolRequest::refuseListing($current, $refusedListing);
        }

        return $response;
    }
}
