<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Cwa\ApiBundle\Helper\User;

use Cwa\ApiBundle\Entity\User\AbstractUser;
use Cwa\ApiBundle\Exception\MailerTransportException;
use Cwa\ApiBundle\Exception\UnparseableRequestHeaderException;
use Cwa\ApiBundle\Factory\User\Mailer\ChangeEmailConfirmationEmailFactory;
use Cwa\ApiBundle\Factory\User\Mailer\ChangeEmailNoticeEmailFactory;
use Cwa\ApiBundle\Factory\User\Mailer\PasswordChangedEmailFactory;
use Cwa\ApiBundle\Factory\User\Mailer\PasswordResetEmailFactory;
use Cwa\ApiBundle\Factory\User\Mailer\SsoAccountLinkedEmailFactory;
use Cwa\ApiBundle\Factory\User\Mailer\SsoAccountUnlinkedEmailFactory;
use Cwa\ApiBundle\Factory\User\Mailer\TwoFactorBlockedEmailFactory;
use Cwa\ApiBundle\Factory\User\Mailer\TwoFactorResetEmailFactory;
use Cwa\ApiBundle\Factory\User\Mailer\UserEnabledEmailFactory;
use Cwa\ApiBundle\Factory\User\Mailer\UsernameChangedEmailFactory;
use Cwa\ApiBundle\Factory\User\Mailer\VerifyEmailFactory;
use Cwa\ApiBundle\Factory\User\Mailer\WelcomeEmailFactory;
use Cwa\ApiBundle\Utility\MaskedEmailAddress;
use Psr\Container\ContainerInterface;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\RawMessage;

/**
 * @author Daniel West <daniel@silverback.is>
 *
 * @internal
 */
class UserMailer
{
    private MailerInterface $mailer;
    private ContainerInterface $container;
    private array $context;

    public function __construct(MailerInterface $mailer, ContainerInterface $container, array $context = [])
    {
        $this->mailer = $mailer;
        $this->container = $container;
        $this->context = $context;
    }

    public function sendPasswordResetEmail(AbstractUser $user): bool
    {
        return $this->sendJobEmail(
            $user,
            PasswordResetEmailFactory::class,
            static fn (?\DateTime $requestedAt) => $user->setPasswordRequestedAt($requestedAt),
        );
    }

    public function sendChangeEmailConfirmationEmail(AbstractUser $user): bool
    {
        return $this->sendJobEmail(
            $user,
            ChangeEmailConfirmationEmailFactory::class,
            static fn (?\DateTime $requestedAt) => $user->setNewEmailAddressChangeRequestedAt($requestedAt),
        );
    }

    public function sendEmailVerifyEmail(AbstractUser $user): bool
    {
        return $this->sendJobEmail(
            $user,
            VerifyEmailFactory::class,
            static fn (?\DateTime $requestedAt) => $user->setEmailAddressVerificationRequestedAt($requestedAt),
        );
    }

    public function sendEmailVerifyEmailAfterWrite(AbstractUser $user): bool
    {
        return $this->afterWrite($user, fn (): bool => $this->sendEmailVerifyEmail($user));
    }

    public function sendChangeEmailConfirmationEmailAfterWrite(AbstractUser $user): bool
    {
        return $this->afterWrite($user, fn (): bool => $this->sendChangeEmailConfirmationEmail($user));
    }

    public function sendChangeEmailNoticeEmail(AbstractUser $user): bool
    {
        return $this->afterWrite($user, fn (): bool => $this->send($this->container->get(ChangeEmailNoticeEmailFactory::class)->create($user, $this->context)));
    }

    public function sendTwoFactorResetEmail(AbstractUser $user): bool
    {
        return $this->afterWrite($user, fn (): bool => $this->send($this->container->get(TwoFactorResetEmailFactory::class)->create($user, $this->context)));
    }

    public function sendTwoFactorBlockedEmail(AbstractUser $user, \DateTimeImmutable $blockedUntil): bool
    {
        return $this->afterWrite($user, fn (): bool => $this->send($this->container->get(TwoFactorBlockedEmailFactory::class)->create($user, [...$this->context, 'blocked_until' => $blockedUntil])));
    }

    public function sendSsoAccountLinkedEmail(AbstractUser $user, string $providerName, ?string $providerEmail): bool
    {
        return $this->afterWrite($user, fn (): bool => $this->send($this->container->get(SsoAccountLinkedEmailFactory::class)->create($user, $this->ssoContext($providerName, $providerEmail))));
    }

    public function sendSsoAccountUnlinkedEmail(AbstractUser $user, string $providerName, ?string $providerEmail): bool
    {
        return $this->afterWrite($user, fn (): bool => $this->send($this->container->get(SsoAccountUnlinkedEmailFactory::class)->create($user, $this->ssoContext($providerName, $providerEmail))));
    }

    public function sendWelcomeEmail(AbstractUser $user): bool
    {
        return $this->afterWrite($user, fn (): bool => $this->send($this->container->get(WelcomeEmailFactory::class)->create($user, $this->context)));
    }

    public function sendUserEnabledEmail(AbstractUser $user): bool
    {
        return $this->afterWrite($user, fn (): bool => $this->send($this->container->get(UserEnabledEmailFactory::class)->create($user, $this->context)));
    }

    public function sendUsernameChangedEmail(AbstractUser $user): bool
    {
        return $this->afterWrite($user, fn (): bool => $this->send($this->container->get(UsernameChangedEmailFactory::class)->create($user, $this->context)));
    }

    public function sendPasswordChangedEmail(AbstractUser $user): bool
    {
        return $this->afterWrite($user, fn (): bool => $this->send($this->container->get(PasswordChangedEmailFactory::class)->create($user, $this->context)));
    }

    /**
     * @param \Closure(?\DateTime): mixed $setRequestedAt
     */
    private function sendJobEmail(AbstractUser $user, string $factoryClass, \Closure $setRequestedAt): bool
    {
        $email = $this->container->get($factoryClass)->create($user, $this->context);

        if (!$email) {
            $setRequestedAt(null);

            return false;
        }

        if (!$this->send($email)) {
            return false;
        }

        $setRequestedAt(new \DateTime());
        $this->container->get('doctrine.orm.entity_manager')->flush();

        return true;
    }

    /**
     * @return array<string, mixed>
     */
    private function ssoContext(string $providerName, ?string $providerEmail): array
    {
        return ['provider_name' => $providerName, 'masked_provider_email' => null === $providerEmail ? null : MaskedEmailAddress::of($providerEmail)] + $this->context;
    }

    /**
     * @param \Closure(): bool $send
     */
    private function afterWrite(AbstractUser $user, \Closure $send): bool
    {
        try {
            return $send();
        } catch (UnparseableRequestHeaderException $exception) {
            if ($this->container->has('logger')) {
                $this->container->get('logger')->error(\sprintf('The email to the user `%s` was not sent: %s', $user->getUsername(), $exception->getMessage()), [
                    'user' => $user->getUsername(),
                    'exception' => $exception,
                ]);
            }

            return false;
        }
    }

    private function send(?RawMessage $message): bool
    {
        if (null === $message) {
            return false;
        }

        try {
            $this->mailer->send($message);
        } catch (TransportExceptionInterface $transportException) {
            if ($this->container->has('logger')) {
                $exception = new MailerTransportException($transportException->getMessage());
                $exception->appendDebug($transportException->getDebug());
                $this->container->get('logger')->error($exception->getMessage(), [
                    'exception' => $exception,
                ]);
            }

            return false;
        }

        return true;
    }
}
