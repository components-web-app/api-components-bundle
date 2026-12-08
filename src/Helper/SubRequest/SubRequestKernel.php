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
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\Stopwatch\Stopwatch;

final class SubRequestKernel
{
    public const string STOPWATCH_EVENT = 'cwa.sub_request';

    private const string FORWARDED_PREFIX_HEADER = 'X-Forwarded-Prefix';

    public function __construct(
        private readonly HttpKernelInterface $httpKernel,
        private readonly ?Stopwatch $stopwatch = null,
    ) {
    }

    public function handle(Request $request): Response
    {
        $this->removeForwardedPrefix($request);
        $this->stopwatch?->start(self::STOPWATCH_EVENT, 'section');

        try {
            return $this->httpKernel->handle($request, HttpKernelInterface::SUB_REQUEST, false);
        } finally {
            $this->restoreCallerSection($request);
        }
    }

    private function removeForwardedPrefix(Request $request): void
    {
        if (!$request->headers->has(self::FORWARDED_PREFIX_HEADER)) {
            return;
        }

        $direct = $request->duplicate();
        $direct->headers->remove(self::FORWARDED_PREFIX_HEADER);
        $baseUrl = $request->duplicate()->getBaseUrl();
        $prefix = substr($baseUrl, 0, \strlen($baseUrl) - \strlen($direct->getBaseUrl()));
        $uri = (string) $request->server->get('REQUEST_URI');

        if ('' !== $prefix && str_starts_with($uri, $prefix . '/')) {
            $request->server->set('REQUEST_URI', substr($uri, \strlen($prefix)));
        }
    }

    private function restoreCallerSection(Request $request): void
    {
        if (null === $this->stopwatch) {
            return;
        }

        $sectionId = $request->attributes->get('_stopwatch_token');
        if (!$this->stopwatch->isStarted(self::STOPWATCH_EVENT) && \is_string($sectionId)) {
            try {
                $this->stopwatch->stopSection($sectionId);
            } catch (\LogicException) {
            }
        }

        if ($this->stopwatch->isStarted(self::STOPWATCH_EVENT)) {
            $this->stopwatch->stop(self::STOPWATCH_EVENT);
        }
    }
}
