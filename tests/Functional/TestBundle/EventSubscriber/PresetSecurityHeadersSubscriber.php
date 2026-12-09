<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Tests\Functional\TestBundle\EventSubscriber;

use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\KernelEvents;

final class PresetSecurityHeadersSubscriber implements EventSubscriberInterface
{
    public const string REQUEST_HEADER = 'X-Preset-Security-Headers';

    public const array HEADERS = [
        'X-Content-Type-Options' => 'application-value',
        'Content-Security-Policy' => "frame-ancestors 'self'",
        'X-Frame-Options' => 'SAMEORIGIN',
        'Referrer-Policy' => 'same-origin',
    ];

    public static function getSubscribedEvents(): array
    {
        return [KernelEvents::RESPONSE => ['onKernelResponse', 10]];
    }

    public function onKernelResponse(ResponseEvent $event): void
    {
        if (!$event->getRequest()->headers->has(self::REQUEST_HEADER)) {
            return;
        }

        $event->getResponse()->headers->add(self::HEADERS);
    }
}
