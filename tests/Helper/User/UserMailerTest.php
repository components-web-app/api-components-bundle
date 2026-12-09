<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Tests\Helper\User;

use Doctrine\ORM\EntityManagerInterface;
use Monolog\Handler\TestHandler;
use Monolog\Level;
use Monolog\Logger;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Silverback\ApiComponentsBundle\Entity\User\AbstractUser;
use Silverback\ApiComponentsBundle\Exception\DisallowedRequestOriginException;
use Silverback\ApiComponentsBundle\Exception\MailerTransportException;
use Silverback\ApiComponentsBundle\Factory\User\Mailer\AbstractUserEmailFactory;
use Silverback\ApiComponentsBundle\Factory\User\Mailer\ChangeEmailConfirmationEmailFactory;
use Silverback\ApiComponentsBundle\Factory\User\Mailer\ChangeEmailNoticeEmailFactory;
use Silverback\ApiComponentsBundle\Factory\User\Mailer\PasswordChangedEmailFactory;
use Silverback\ApiComponentsBundle\Factory\User\Mailer\PasswordResetEmailFactory;
use Silverback\ApiComponentsBundle\Factory\User\Mailer\SsoAccountLinkedEmailFactory;
use Silverback\ApiComponentsBundle\Factory\User\Mailer\SsoAccountUnlinkedEmailFactory;
use Silverback\ApiComponentsBundle\Factory\User\Mailer\UserEnabledEmailFactory;
use Silverback\ApiComponentsBundle\Factory\User\Mailer\UsernameChangedEmailFactory;
use Silverback\ApiComponentsBundle\Factory\User\Mailer\VerifyEmailFactory;
use Silverback\ApiComponentsBundle\Factory\User\Mailer\WelcomeEmailFactory;
use Silverback\ApiComponentsBundle\Helper\User\UserMailer;
use Symfony\Bridge\Twig\Mime\TemplatedEmail;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\RawMessage;

class UserMailerTest extends TestCase
{
    private const TEST_CONTEXT = ['context_key' => 'context_value'];

    /**
     * @var MockObject|MailerInterface
     */
    private MockObject $mailerMock;
    /**
     * @var MockObject|ContainerInterface
     */
    private MockObject $containerMock;
    private UserMailer $userMailer;

    protected function setUp(): void
    {
        $this->mailerMock = $this->createMock(MailerInterface::class);
        $this->containerMock = $this->createMock(ContainerInterface::class);
        $this->userMailer = new UserMailer($this->mailerMock, $this->containerMock, self::TEST_CONTEXT);
    }

    public function test_context_can_be_omitted(): void
    {
        $user = new class extends AbstractUser {
        };

        $userMailer = new UserMailer($this->mailerMock, $this->containerMock);

        $factoryMock = $this->getFactoryFromContainerMock(PasswordResetEmailFactory::class);

        $factoryMock
            ->expects(self::once())
            ->method('create')
            ->with($user, [])
            ->willReturn(null);

        $this->mailerMock->expects($this->never())->method('send');

        $userMailer->sendPasswordResetEmail($user);
    }

    public function test_send_method_skipped_if_no_message_returned(): void
    {
        $user = new class extends AbstractUser {
        };
        $user->setPasswordRequestedAt(new \DateTime());

        $factoryMock = $this->getFactoryFromContainerMock(PasswordResetEmailFactory::class);

        $factoryMock
            ->expects(self::once())
            ->method('create')
            ->with($user, self::TEST_CONTEXT)
            ->willReturn(null);

        $this->mailerMock
            ->expects($this->never())
            ->method('send');

        $result = $this->userMailer->sendPasswordResetEmail($user);
        $this->assertFalse($result);
        $this->assertNull($user->getPasswordRequestedAt());
    }

    public function test_send_password_reset_email(): void
    {
        $user = new class extends AbstractUser {
            protected ?string $username = 'test_send_password_reset_email';
        };

        $additionalExpectations = $this->createEmMockExpectation();

        $this->expectFactoryCallAndSendMailerMethod(PasswordResetEmailFactory::class, $user, $additionalExpectations);

        $result = $this->userMailer->sendPasswordResetEmail($user);
        $this->assertTrue($result);
        $this->assertNotNull($user->getPasswordRequestedAt());
    }

    public function test_send_change_email_null_case(): void
    {
        $user = new class extends AbstractUser {
        };
        $user->setNewEmailAddressChangeRequestedAt(new \DateTime());

        $factoryMock = $this->getFactoryFromContainerMock(ChangeEmailConfirmationEmailFactory::class);
        $factoryMock
            ->expects(self::once())
            ->method('create')
            ->with($user, self::TEST_CONTEXT)
            ->willReturn(null);

        $this->mailerMock->expects($this->never())->method('send');

        $result = $this->userMailer->sendChangeEmailConfirmationEmail($user);
        $this->assertFalse($result);
        $this->assertNull($user->getNewEmailAddressChangeRequestedAt());
    }

    public function test_send_change_email_verification_email(): void
    {
        $user = new class extends AbstractUser {
            protected ?string $username = 'test_send_change_email_verification_email';
        };

        $additionalExpectations = $this->createEmMockExpectation();

        $this->expectFactoryCallAndSendMailerMethod(ChangeEmailConfirmationEmailFactory::class, $user, $additionalExpectations);

        $result = $this->userMailer->sendChangeEmailConfirmationEmail($user);
        $this->assertTrue($result);
        $this->assertNotNull($user->getNewEmailAddressChangeRequestedAt());
    }

    public function test_send_email_verify_email_null_case(): void
    {
        $user = new class extends AbstractUser {
        };
        $user->setEmailAddressVerificationRequestedAt(new \DateTime());

        $factoryMock = $this->getFactoryFromContainerMock(VerifyEmailFactory::class);
        $factoryMock
            ->expects(self::once())
            ->method('create')
            ->with($user, self::TEST_CONTEXT)
            ->willReturn(null);

        $this->mailerMock->expects($this->never())->method('send');

        $result = $this->userMailer->sendEmailVerifyEmail($user);
        $this->assertFalse($result);
        $this->assertNull($user->getEmailAddressVerificationRequestedAt());
    }

    public function test_send_email_verify_email(): void
    {
        $user = new class extends AbstractUser {
        };

        $additionalExpectations = $this->createEmMockExpectation();

        $this->expectFactoryCallAndSendMailerMethod(VerifyEmailFactory::class, $user, $additionalExpectations);

        $result = $this->userMailer->sendEmailVerifyEmail($user);
        $this->assertTrue($result);
        $this->assertNotNull($user->getEmailAddressVerificationRequestedAt());
    }

    public function test_send_welcome_email(): void
    {
        $user = new class extends AbstractUser {
            protected ?string $username = 'test_send_welcome_email';
        };

        $this->expectFactoryCallAndSendMailerMethod(WelcomeEmailFactory::class, $user);

        $result = $this->userMailer->sendWelcomeEmail($user);
        $this->assertTrue($result);
    }

    public function test_send_user_enabled_email(): void
    {
        $user = new class extends AbstractUser {
            protected ?string $username = 'test_send_user_enabled_email';
        };

        $this->expectFactoryCallAndSendMailerMethod(UserEnabledEmailFactory::class, $user);

        $result = $this->userMailer->sendUserEnabledEmail($user);
        $this->assertTrue($result);
    }

    public function test_send_username_changed_email(): void
    {
        $user = new class extends AbstractUser {
            protected ?string $username = 'test_send_username_changed_email';
        };

        $this->expectFactoryCallAndSendMailerMethod(UsernameChangedEmailFactory::class, $user);

        $result = $this->userMailer->sendUsernameChangedEmail($user);
        $this->assertTrue($result);
    }

    public function test_send_password_changed_email(): void
    {
        $user = new class extends AbstractUser {
            protected ?string $username = 'test_send_password_changed_email';
        };

        $this->expectFactoryCallAndSendMailerMethod(PasswordChangedEmailFactory::class, $user);

        $result = $this->userMailer->sendPasswordChangedEmail($user);
        $this->assertTrue($result);
    }

    public function test_send_change_email_notice_email(): void
    {
        $user = new class extends AbstractUser {
            protected ?string $username = 'test_send_change_email_notice_email';
        };

        $this->expectFactoryCallAndSendMailerMethod(ChangeEmailNoticeEmailFactory::class, $user);

        $this->assertTrue($this->userMailer->sendChangeEmailNoticeEmail($user));
    }

    public function test_send_sso_account_emails_with_the_provider_and_its_masked_email(): void
    {
        $user = new class extends AbstractUser {
            protected ?string $username = 'test_send_sso_account_emails';
        };
        $email = new TemplatedEmail();
        $linked = $this->createMock(AbstractUserEmailFactory::class);
        $linked->expects(self::once())->method('create')->with($user, ['provider_name' => 'Google', 'masked_provider_email' => 'u***@example.com'] + self::TEST_CONTEXT)->willReturn($email);
        $unlinked = $this->createMock(AbstractUserEmailFactory::class);
        $unlinked->expects(self::once())->method('create')->with($user, ['provider_name' => 'GitHub', 'masked_provider_email' => null] + self::TEST_CONTEXT)->willReturn($email);
        $this->containerMock->expects(self::exactly(2))->method('get')->willReturnMap([[SsoAccountLinkedEmailFactory::class, $linked], [SsoAccountUnlinkedEmailFactory::class, $unlinked]]);
        $this->mailerMock->expects(self::exactly(2))->method('send')->with($email);

        self::assertTrue($this->userMailer->sendSsoAccountLinkedEmail($user, 'Google', 'user@example.com'));
        self::assertTrue($this->userMailer->sendSsoAccountUnlinkedEmail($user, 'GitHub', null));
    }

    public static function afterWriteEmails(): iterable
    {
        yield 'welcome' => ['sendWelcomeEmail', WelcomeEmailFactory::class];
        yield 'user enabled' => ['sendUserEnabledEmail', UserEnabledEmailFactory::class];
        yield 'username changed' => ['sendUsernameChangedEmail', UsernameChangedEmailFactory::class];
        yield 'password changed' => ['sendPasswordChangedEmail', PasswordChangedEmailFactory::class];
        yield 'email verify' => ['sendEmailVerifyEmailAfterWrite', VerifyEmailFactory::class];
        yield 'change email confirmation' => ['sendChangeEmailConfirmationEmailAfterWrite', ChangeEmailConfirmationEmailFactory::class];
        yield 'change email notice' => ['sendChangeEmailNoticeEmail', ChangeEmailNoticeEmailFactory::class];
    }

    public static function jobEmails(): iterable
    {
        yield 'password reset' => ['sendPasswordResetEmail', PasswordResetEmailFactory::class];
        yield 'email verify' => ['sendEmailVerifyEmail', VerifyEmailFactory::class];
        yield 'change email confirmation' => ['sendChangeEmailConfirmationEmail', ChangeEmailConfirmationEmailFactory::class];
    }

    #[AllowMockObjectsWithoutExpectations]
    #[DataProvider('afterWriteEmails')]
    public function test_an_email_after_a_write_whose_link_is_refused_is_logged_and_not_sent(string $method, string $factoryClass): void
    {
        $user = $this->createNamedUser();
        $exception = new DisallowedRequestOriginException('refused');
        $handler = new TestHandler();
        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->expects(self::never())->method('flush');
        $this->mailerMock->expects(self::never())->method('send');

        $userMailer = $this->createMailerWithServices([
            $factoryClass => $this->createRefusingFactory($exception),
            'doctrine.orm.entity_manager' => $entityManager,
            'logger' => new Logger('test', [$handler]),
        ]);

        self::assertFalse($userMailer->{$method}($user));
        $records = $handler->getRecords();
        self::assertCount(1, $records);
        self::assertSame(Level::Error, $records[0]->level);
        self::assertSame('The email to the user `refused_user` was not sent: refused', $records[0]->message);
        self::assertSame(['user' => 'refused_user', 'exception' => $exception], $records[0]->context);
        self::assertNull($user->getEmailAddressVerificationRequestedAt());
        self::assertNull($user->getNewEmailAddressChangeRequestedAt());
    }

    #[AllowMockObjectsWithoutExpectations]
    #[DataProvider('afterWriteEmails')]
    public function test_an_email_after_a_write_whose_link_is_refused_is_not_sent_without_a_logger(string $method, string $factoryClass): void
    {
        $this->mailerMock->expects(self::never())->method('send');
        $userMailer = $this->createMailerWithServices([
            $factoryClass => $this->createRefusingFactory(new DisallowedRequestOriginException('refused')),
        ]);

        self::assertFalse($userMailer->{$method}($this->createNamedUser()));
    }

    #[AllowMockObjectsWithoutExpectations]
    #[DataProvider('jobEmails')]
    public function test_an_email_that_is_the_job_of_the_request_throws_when_its_link_is_refused(string $method, string $factoryClass): void
    {
        $exception = new DisallowedRequestOriginException('refused');
        $handler = new TestHandler();
        $this->mailerMock->expects(self::never())->method('send');
        $userMailer = $this->createMailerWithServices([
            $factoryClass => $this->createRefusingFactory($exception),
            'logger' => new Logger('test', [$handler]),
        ]);

        try {
            $userMailer->{$method}($this->createNamedUser());
            self::fail('The refused link was not thrown');
        } catch (DisallowedRequestOriginException $thrown) {
            self::assertSame($exception, $thrown);
        }
        self::assertSame([], $handler->getRecords());
    }

    public static function jobEmailRequestTimes(): iterable
    {
        yield 'password reset' => ['sendPasswordResetEmail', PasswordResetEmailFactory::class, static fn (AbstractUser $user): ?\DateTime => $user->getPasswordRequestedAt()];
        yield 'email verify' => ['sendEmailVerifyEmail', VerifyEmailFactory::class, static fn (AbstractUser $user): ?\DateTime => $user->getEmailAddressVerificationRequestedAt()];
        yield 'change email confirmation' => ['sendChangeEmailConfirmationEmail', ChangeEmailConfirmationEmailFactory::class, static fn (AbstractUser $user): ?\DateTime => $user->getNewEmailAddressChangeRequestedAt()];
    }

    #[AllowMockObjectsWithoutExpectations]
    #[DataProvider('jobEmailRequestTimes')]
    public function test_an_email_that_fails_to_send_leaves_the_request_time_unset_and_saves_nothing(string $method, string $factoryClass, \Closure $requestedAt): void
    {
        $user = $this->createNamedUser();
        $factory = $this->createStub(AbstractUserEmailFactory::class);
        $factory->method('create')->willReturn(new TemplatedEmail());
        $this->mailerMock->expects(self::once())->method('send')->willThrowException($this->createStub(TransportExceptionInterface::class));
        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->expects(self::never())->method('flush');
        $userMailer = $this->createMailerWithServices([
            $factoryClass => $factory,
            'doctrine.orm.entity_manager' => $entityManager,
            'logger' => new Logger('test', [new TestHandler()]),
        ]);

        self::assertFalse($userMailer->{$method}($user));
        self::assertNull($requestedAt($user));
    }

    #[AllowMockObjectsWithoutExpectations]
    #[DataProvider('jobEmailRequestTimes')]
    public function test_an_email_that_fails_to_send_without_a_logger_leaves_the_request_time_unset_and_saves_nothing(string $method, string $factoryClass, \Closure $requestedAt): void
    {
        $user = $this->createNamedUser();
        $this->mailerMock->expects(self::once())->method('send')->willThrowException(new TransportException('unreachable'));
        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->expects(self::never())->method('flush');
        $userMailer = $this->createMailerWithServices([
            $factoryClass => $this->createEmailFactory(),
            'doctrine.orm.entity_manager' => $entityManager,
        ]);

        self::assertFalse($userMailer->{$method}($user));
        self::assertNull($requestedAt($user));
    }

    #[AllowMockObjectsWithoutExpectations]
    #[DataProvider('afterWriteEmails')]
    public function test_an_email_after_a_write_that_fails_to_send_without_a_logger_is_not_sent(string $method, string $factoryClass): void
    {
        $this->mailerMock->expects(self::once())->method('send')->willThrowException(new TransportException('unreachable'));
        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->expects(self::never())->method('flush');
        $userMailer = $this->createMailerWithServices([
            $factoryClass => $this->createEmailFactory(),
            'doctrine.orm.entity_manager' => $entityManager,
        ]);

        self::assertFalse($userMailer->{$method}($this->createNamedUser()));
    }

    #[AllowMockObjectsWithoutExpectations]
    #[DataProvider('afterWriteEmails')]
    public function test_an_email_after_a_write_that_fails_to_send_is_logged_with_the_transport_debug(string $method, string $factoryClass): void
    {
        $transportException = new TransportException('unreachable');
        $transportException->appendDebug('SMTP 421 service not available');
        $this->mailerMock->expects(self::once())->method('send')->willThrowException($transportException);
        $handler = new TestHandler();
        $userMailer = $this->createMailerWithServices([
            $factoryClass => $this->createEmailFactory(),
            'doctrine.orm.entity_manager' => $this->createStub(EntityManagerInterface::class),
            'logger' => new Logger('test', [$handler]),
        ]);

        self::assertFalse($userMailer->{$method}($this->createNamedUser()));
        $records = $handler->getRecords();
        self::assertCount(1, $records);
        self::assertSame(Level::Error, $records[0]->level);
        self::assertSame('unreachable', $records[0]->message);
        $logged = $records[0]->context['exception'];
        self::assertInstanceOf(MailerTransportException::class, $logged);
        self::assertSame('SMTP 421 service not available', $logged->getDebug());
    }

    #[AllowMockObjectsWithoutExpectations]
    #[DataProvider('jobEmailRequestTimes')]
    public function test_the_request_time_is_recorded_and_saved_only_after_the_email_was_sent(string $method, string $factoryClass, \Closure $requestedAt): void
    {
        $user = $this->createNamedUser();
        $calls = [];
        $factory = $this->createStub(AbstractUserEmailFactory::class);
        $factory->method('create')->willReturn(new TemplatedEmail());
        $this->mailerMock->expects(self::once())->method('send')->willReturnCallback(static function () use (&$calls, $user, $requestedAt) {
            $calls[] = null === $requestedAt($user) ? 'send' : 'send after the request time was recorded';

            return null;
        });
        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->expects(self::once())->method('flush')->willReturnCallback(static function () use (&$calls, $user, $requestedAt) {
            $calls[] = null === $requestedAt($user) ? 'flush before the request time was recorded' : 'flush';
        });
        $userMailer = $this->createMailerWithServices([
            $factoryClass => $factory,
            'doctrine.orm.entity_manager' => $entityManager,
        ]);

        self::assertTrue($userMailer->{$method}($user));
        self::assertSame(['send', 'flush'], $calls);
        self::assertNotNull($requestedAt($user));
    }

    public function test_an_email_verification_after_a_write_is_sent(): void
    {
        $user = $this->createNamedUser();
        $this->expectFactoryCallAndSendMailerMethod(VerifyEmailFactory::class, $user, $this->createEmMockExpectation());

        self::assertTrue($this->userMailer->sendEmailVerifyEmailAfterWrite($user));
        self::assertNotNull($user->getEmailAddressVerificationRequestedAt());
    }

    public function test_an_email_change_confirmation_after_a_write_is_sent(): void
    {
        $user = $this->createNamedUser();
        $this->expectFactoryCallAndSendMailerMethod(ChangeEmailConfirmationEmailFactory::class, $user, $this->createEmMockExpectation());

        self::assertTrue($this->userMailer->sendChangeEmailConfirmationEmailAfterWrite($user));
        self::assertNotNull($user->getNewEmailAddressChangeRequestedAt());
    }

    private function createNamedUser(): AbstractUser
    {
        $user = new class extends AbstractUser {
        };
        $user->setUsername('refused_user');

        return $user;
    }

    private function createEmailFactory(): AbstractUserEmailFactory
    {
        $factory = $this->createStub(AbstractUserEmailFactory::class);
        $factory->method('create')->willReturn(new TemplatedEmail());

        return $factory;
    }

    private function createRefusingFactory(\Throwable $exception): AbstractUserEmailFactory
    {
        $factory = $this->createStub(AbstractUserEmailFactory::class);
        $factory->method('create')->willThrowException($exception);

        return $factory;
    }

    /**
     * @param array<string, object> $services
     */
    private function createMailerWithServices(array $services): UserMailer
    {
        return new UserMailer($this->mailerMock, new ServiceLocator(array_map(static fn (object $service): \Closure => static fn (): object => $service, $services)), self::TEST_CONTEXT);
    }

    private function expectFactoryCallAndSendMailerMethod(string $factoryClass, AbstractUser $user, array $additionalExpectations = []): void
    {
        $templateEmail = new TemplatedEmail();

        $factoryMock = $this->getFactoryFromContainerMock($factoryClass, $additionalExpectations);

        $factoryMock
            ->expects(self::once())
            ->method('create')
            ->with($user, self::TEST_CONTEXT)
            ->willReturn($templateEmail);

        $this->expectMailerSendMethod($templateEmail);
    }

    private function createEmMockExpectation(): array
    {
        $emMock = $this->createMock(EntityManagerInterface::class);
        $emMock->expects(self::once())->method('flush');

        return [
            [
                ['doctrine.orm.entity_manager'],
                $emMock,
            ],
        ];
    }

    private function getFactoryFromContainerMock(string $factory, array $additionalExpectations = []): MockObject
    {
        $factoryMock = $this->createMock(AbstractUserEmailFactory::class);
        $expectations = [
            [[$factory], $factoryMock],
            ...$additionalExpectations,
        ];

        $invokedCount = self::exactly(\count($expectations));

        $this->containerMock
            ->expects($invokedCount)
            ->method('get')
            ->willReturnCallback(function (...$parameters) use ($invokedCount, $expectations) {
                $currentInvocationCount = $invokedCount->numberOfInvocations();
                $currentExpectation = $expectations[$currentInvocationCount - 1];
                $this->assertSame($currentExpectation[0], $parameters);

                return $currentExpectation[1];
            });

        return $factoryMock;
    }

    private function expectMailerSendMethod(?RawMessage $message): void
    {
        $this->mailerMock
            ->expects(self::once())
            ->method('send')
            ->with($message);
    }
}
