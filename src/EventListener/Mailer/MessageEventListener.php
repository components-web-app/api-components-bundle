<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\EventListener\Mailer;

use Symfony\Component\Mailer\Event\MessageEvent;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;

/**
 * @author Daniel West <daniel@silverback.is>
 */
class MessageEventListener
{
    public function __construct(private readonly ?string $from)
    {
    }

    public function __invoke(MessageEvent $messageEvent): void
    {
        $message = $messageEvent->getMessage();
        if (!$message instanceof Email || [] !== $message->getFrom() || '' === trim((string) $this->from)) {
            return;
        }
        $message->from(Address::create($this->from));
    }
}
