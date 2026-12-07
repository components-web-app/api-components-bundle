<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Tests\EventListener\Mailer;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Silverback\ApiComponentsBundle\EventListener\Mailer\MessageEventListener;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\Event\MessageEvent;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\NullTransport;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;
use Symfony\Component\Mime\RawMessage;

class MessageEventListenerTest extends TestCase
{
    public function test_an_email_with_no_from_is_sent_from_the_default_address(): void
    {
        $email = self::email();

        $sent = self::send($email, 'My Website <website@example.com>');

        self::assertEquals([new Address('website@example.com', 'My Website')], self::from($sent));
        self::assertSame('website@example.com', $sent->getEnvelope()->getSender()->getAddress());
    }

    public function test_an_email_with_a_from_keeps_it_as_its_from_and_envelope_sender(): void
    {
        $email = self::email()->from(new Address('shop@example.com', 'Shop'), 'owner@example.com');

        $sent = self::send($email, 'website@example.com');

        self::assertEquals([new Address('shop@example.com', 'Shop'), new Address('owner@example.com')], self::from($sent));
        self::assertSame('shop@example.com', $sent->getEnvelope()->getSender()->getAddress());
    }

    public function test_an_email_with_only_a_sender_gets_the_default_from_and_keeps_its_envelope_sender(): void
    {
        $email = self::email()->sender('bounces@example.com');

        $sent = self::send($email, 'website@example.com');

        self::assertEquals([new Address('website@example.com')], self::from($sent));
        self::assertSame('bounces@example.com', $sent->getEnvelope()->getSender()->getAddress());
    }

    #[DataProvider('noDefaultAddress')]
    public function test_with_no_default_address_an_email_is_left_as_it_is(?string $from): void
    {
        $email = self::email()->sender('bounces@example.com');

        $sent = self::send($email, $from);

        self::assertSame([], self::from($sent));
    }

    public static function noDefaultAddress(): iterable
    {
        yield 'null' => [null];
        yield 'an empty string' => [''];
        yield 'blank' => [' '];
    }

    public function test_a_raw_message_is_left_as_it_is(): void
    {
        $message = new RawMessage('raw');

        (new MessageEventListener('website@example.com'))(new MessageEvent($message, new Envelope(new Address('a@example.com'), [new Address('b@example.com')]), 'null'));

        self::assertSame('raw', $message->toString());
    }

    /**
     * @return Address[]
     */
    private static function from(SentMessage $sent): array
    {
        $message = $sent->getOriginalMessage();
        self::assertInstanceOf(Email::class, $message);

        return $message->getFrom();
    }

    private static function email(): Email
    {
        return (new Email())->to('user@example.com')->subject('Subject')->text('Text');
    }

    private static function send(Email $email, ?string $from): SentMessage
    {
        $dispatcher = new EventDispatcher();
        $dispatcher->addListener(MessageEvent::class, new MessageEventListener($from));
        $sent = (new NullTransport($dispatcher))->send($email);
        self::assertNotNull($sent);

        return $sent;
    }
}
