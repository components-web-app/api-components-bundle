<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Tests\Security\EventListener;

use PHPUnit\Framework\TestCase;
use Silverback\ApiComponentsBundle\Security\EventListener\UnknownUserTimingListener;
use Silverback\ApiComponentsBundle\Tests\Functional\TestBundle\Entity\User;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\PasswordHasher\Hasher\PasswordHasherFactoryInterface;
use Symfony\Component\PasswordHasher\PasswordHasherInterface;
use Symfony\Component\Security\Core\Exception\AuthenticationException;
use Symfony\Component\Security\Core\Exception\BadCredentialsException;
use Symfony\Component\Security\Core\Exception\UserNotFoundException;
use Symfony\Component\Security\Core\User\InMemoryUser;
use Symfony\Component\Security\Http\Authenticator\AuthenticatorInterface;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\UserBadge;
use Symfony\Component\Security\Http\Authenticator\Passport\Credentials\CustomCredentials;
use Symfony\Component\Security\Http\Authenticator\Passport\Credentials\PasswordCredentials;
use Symfony\Component\Security\Http\Authenticator\Passport\Passport;
use Symfony\Component\Security\Http\Event\LoginFailureEvent;

final class UnknownUserTimingListenerTest extends TestCase
{
    /** @var list<array{string, string}> */
    private array $verified = [];

    /** @var list<string> */
    private array $hashed = [];

    public function test_a_failure_for_an_unknown_username_verifies_the_password_against_a_dummy_hash(): void
    {
        $listener = $this->listener();
        $typed = bin2hex(random_bytes(6));

        $listener->onLoginFailure($this->failure(new BadCredentialsException('Bad credentials.', 0, new UserNotFoundException()), new PasswordCredentials($typed)));
        $listener->onLoginFailure($this->failure(new BadCredentialsException('Bad credentials.', 0, new UserNotFoundException()), new PasswordCredentials($typed)));

        self::assertCount(1, $this->hashed);
        self::assertSame([['dummy-hash', $typed], ['dummy-hash', $typed]], $this->verified);
    }

    public function test_a_wrong_password_for_a_known_user_has_already_been_verified(): void
    {
        $this->listener()->onLoginFailure($this->failure(new BadCredentialsException(), new PasswordCredentials(bin2hex(random_bytes(6)))));

        self::assertSame([], $this->verified);
    }

    public function test_a_passport_without_a_password_is_left_alone(): void
    {
        $this->listener()->onLoginFailure($this->failure(new UserNotFoundException(), new CustomCredentials(static fn (): bool => false, null)));

        self::assertSame([], $this->verified);
    }

    private function listener(): UnknownUserTimingListener
    {
        $hasher = new class($this->verified, $this->hashed) implements PasswordHasherInterface {
            /**
             * @param list<array{string, string}> $verified
             * @param list<string>                $hashed
             */
            public function __construct(private array &$verified, private array &$hashed)
            {
            }

            public function hash(#[\SensitiveParameter] string $plainPassword): string
            {
                $this->hashed[] = $plainPassword;

                return 'dummy-hash';
            }

            public function verify(string $hashedPassword, #[\SensitiveParameter] string $plainPassword): bool
            {
                $this->verified[] = [$hashedPassword, $plainPassword];

                return false;
            }

            public function needsRehash(string $hashedPassword): bool
            {
                return false;
            }
        };
        $factory = $this->createStub(PasswordHasherFactoryInterface::class);
        $factory->method('getPasswordHasher')->willReturn($hasher);

        return new UnknownUserTimingListener($factory, User::class);
    }

    private function failure(AuthenticationException $exception, PasswordCredentials|CustomCredentials $credentials): LoginFailureEvent
    {
        $passport = new Passport(new UserBadge('someone', static fn (string $identifier): InMemoryUser => new InMemoryUser($identifier, 'hash')), $credentials);

        return new LoginFailureEvent($exception, $this->createStub(AuthenticatorInterface::class), Request::create('/login', 'POST'), null, 'login', $passport);
    }
}
