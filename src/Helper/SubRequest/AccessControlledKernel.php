<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Helper\SubRequest;

use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\Security\Http\Firewall\AccessListener;

final readonly class AccessControlledKernel implements HttpKernelInterface
{
    public function __construct(
        private HttpKernelInterface $kernel,
        private AccessListener $accessListener,
    ) {
    }

    public function handle(Request $request, int $type = self::MAIN_REQUEST, bool $catch = true): Response
    {
        if (false !== $this->accessListener->supports($request)) {
            $this->accessListener->authenticate(new RequestEvent($this->kernel, $request, $type));
        }

        return $this->kernel->handle($request, $type, $catch);
    }
}
