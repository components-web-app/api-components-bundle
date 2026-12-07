<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Tests\Functional\Email;

use Silverback\ApiComponentsBundle\Tests\Functional\FunctionalTestCase;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\Email;

final class EmailSenderTest extends FunctionalTestCase
{
    public function test_an_application_email_with_no_from_is_sent_from_mailer_email(): void
    {
        self::assertSame(['test@website.com', 'test@website.com'], self::sendAndReadFromAndEnvelopeSender(new Email()));
    }

    public function test_an_application_email_keeps_its_own_from(): void
    {
        self::assertSame(['Shop <shop@example.com>', 'shop@example.com'], self::sendAndReadFromAndEnvelopeSender((new Email())->from('Shop <shop@example.com>')));
    }

    /**
     * @return array{string|null, string}
     */
    private static function sendAndReadFromAndEnvelopeSender(Email $email): array
    {
        static::bootKernel();
        static::getContainer()->get(MailerInterface::class)->send($email->to('user@example.com')->subject('Order')->text('Thank you'));
        $event = self::getMailerEvent();
        self::assertNotNull($event);

        return [$event->getMessage()->getHeaders()->get('from')?->getBodyAsString(), $event->getEnvelope()->getSender()->getAddress()];
    }
}
