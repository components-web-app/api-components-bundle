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

use PHPUnit\Framework\Attributes\DataProvider;
use Silverback\ApiComponentsBundle\Helper\User\UserMailer;
use Silverback\ApiComponentsBundle\Tests\Functional\FunctionalTestCase;
use Silverback\ApiComponentsBundle\Tests\Functional\TestBundle\Entity\User;
use Silverback\ApiComponentsBundle\Tests\Functional\User\UserTrait;

final class EmailWordingTest extends FunctionalTestCase
{
    use UserTrait;

    /**
     * @param \Closure(UserMailer, User): mixed $send
     */
    #[DataProvider('emails')]
    public function test_an_email_says_only_what_is_true_whoever_caused_it(\Closure $send, string $expected, string $untrue): void
    {
        self::setEmailLinkDefaultOrigin('http://www.website.com');
        static::bootKernel();
        $user = self::createUserWithRole('my_username', self::generatedSecret(), 'ROLE_USER');
        $user->plainEmailAddressVerifyToken = 'verify-token';

        $send(static::getContainer()->get(UserMailer::class), $user);

        $text = preg_replace('/\s+/', ' ', strip_tags((string) self::assertOneTemplatedEmailSentTo('test.user@example.com')->getHtmlBody()));
        self::assertStringContainsString($expected, $text);
        self::assertStringNotContainsStringIgnoringCase($untrue, $text);
    }

    public static function emails(): iterable
    {
        yield 'a changed username is not a changed email address' => [
            static fn (UserMailer $mailer, User $user) => $mailer->sendUsernameChangedEmail($user),
            'The username of your New Website account has been changed to my_username.',
            'email address',
        ];
        yield 'a verification is not always of a changed email address' => [
            static fn (UserMailer $mailer, User $user) => $mailer->sendEmailVerifyEmailAfterWrite($user),
            'Please verify that this is the email address of your New Website account.',
            'requested to change',
        ];
        yield 'an enabled account is not always a new registration' => [
            static fn (UserMailer $mailer, User $user) => $mailer->sendUserEnabledEmail($user),
            'Your New Website account has been enabled. You can now sign in.',
            'registration',
        ];
        yield 'a new account is not always a sign up' => [
            static fn (UserMailer $mailer, User $user) => $mailer->sendWelcomeEmail($user),
            'Your New Website account has been created.',
            'signing up',
        ];
    }

    public function test_a_password_reset_email_tells_someone_who_did_not_ask_for_it_to_ignore_it(): void
    {
        $client = static::createClient();
        self::createUserWithRole('my_username', self::generatedSecret(), 'ROLE_USER');

        self::requestJsonLd($client, 'POST', '/password/reset/request/my_username', null, ['referer' => 'http://www.website.com']);

        self::assertResponseStatusCodeSame(200);
        $html = (string) self::assertOneTemplatedEmailSentTo('test.user@example.com')->getHtmlBody();
        self::assertStringContainsString('If this was not you please ignore this email.', $html);
        self::assertStringNotContainsString('forgotten your password', $html);
    }
}
