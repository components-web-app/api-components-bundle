<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Tests\EventListener\Sso;

use Doctrine\ORM\EntityManager;
use Doctrine\ORM\Events;
use Doctrine\ORM\Tools\SchemaTool;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Silverback\ApiComponentsBundle\Entity\Sso\SsoIdentity;
use Silverback\ApiComponentsBundle\Entity\User\AbstractUser;
use Silverback\ApiComponentsBundle\EventListener\Sso\SsoOnlyListener;
use Silverback\ApiComponentsBundle\RefreshToken\Storage\RefreshTokenStorageInterface;
use Silverback\ApiComponentsBundle\Security\EventListener\PasswordLoginListener;
use Silverback\ApiComponentsBundle\Tests\Functional\TestBundle\Entity\User;
use Silverback\ApiComponentsBundle\Tests\Helper\Sso\SsoDatabaseTrait;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\PasswordHasher\Hasher\PasswordHasherFactory;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasher;
use Symfony\Component\PasswordHasher\PasswordHasherInterface;
use Symfony\Component\Security\Core\Exception\BadCredentialsException;
use Symfony\Component\Security\Core\User\InMemoryUser;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Component\Security\Http\Authenticator\AuthenticatorInterface;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\UserBadge;
use Symfony\Component\Security\Http\Authenticator\Passport\Credentials\CustomCredentials;
use Symfony\Component\Security\Http\Authenticator\Passport\Credentials\PasswordCredentials;
use Symfony\Component\Security\Http\Authenticator\Passport\Passport;
use Symfony\Component\Security\Http\Authenticator\Passport\SelfValidatingPassport;
use Symfony\Component\Security\Http\Event\CheckPassportEvent;
use Symfony\Component\Security\Http\EventListener\CheckCredentialsListener;

final class SsoListenersTest extends TestCase
{
    use SsoDatabaseTrait;

    public function test_a_password_never_signs_in_an_sso_only_user(): void
    {
        $this->expectException(BadCredentialsException::class);
        $this->expectExceptionMessage('This account signs in only with a linked provider.');

        (new PasswordLoginListener())($this->event(new Passport(self::badge((new User('user'))->setSsoOnly(true)), new PasswordCredentials('password'))));
    }

    public function test_a_password_signs_in_a_user_who_is_not_sso_only(): void
    {
        $passport = new Passport(self::badge(new User('user')), new PasswordCredentials('password'));

        (new PasswordLoginListener())($this->event($passport));

        self::assertFalse($passport->getBadge(PasswordCredentials::class)?->isResolved());
    }

    public function test_other_credentials_and_other_users_are_left_alone(): void
    {
        (new PasswordLoginListener())($this->event(new SelfValidatingPassport(self::badge((new User('user'))->setSsoOnly(true)))));
        (new PasswordLoginListener())($this->event(new Passport(self::badge((new User('user'))->setSsoOnly(true)), new CustomCredentials(static fn (): bool => true, 'x'))));
        (new PasswordLoginListener())($this->event(new Passport(self::badge(new InMemoryUser('user', 'hash')), new PasswordCredentials('password'))));

        $this->expectNotToPerformAssertions();
    }

    /**
     * @return iterable<string, array{bool, string}>
     */
    public static function passwordOutcomes(): iterable
    {
        yield 'the right password' => [true, 'This account signs in only with a linked provider.'];
        yield 'a wrong password' => [false, 'The presented password is invalid.'];
    }

    #[DataProvider('passwordOutcomes')]
    public function test_an_sso_only_user_is_refused_only_after_the_password_has_been_hashed(bool $isRight, string $message): void
    {
        $hasher = new class($isRight) implements PasswordHasherInterface {
            /** @var list<string> */
            public array $verified = [];

            public function __construct(private readonly bool $isRight)
            {
            }

            public function hash(#[\SensitiveParameter] string $plainPassword): string
            {
                return 'hash';
            }

            public function verify(string $hashedPassword, #[\SensitiveParameter] string $plainPassword): bool
            {
                $this->verified[] = $plainPassword;

                return $this->isRight;
            }

            public function needsRehash(string $hashedPassword): bool
            {
                return false;
            }
        };
        $dispatcher = new EventDispatcher();
        $dispatcher->addSubscriber(new CheckCredentialsListener(new PasswordHasherFactory([User::class => $hasher])));
        $dispatcher->addListener(CheckPassportEvent::class, new PasswordLoginListener(), PasswordLoginListener::PRIORITY);
        $user = new User('user', 'user@example.com', true, ['ROLE_USER'], 'stored-hash');

        try {
            $dispatcher->dispatch($this->event(new Passport(self::badge($user->setSsoOnly(true)), new PasswordCredentials('password'))));
            self::fail('The sign-in was not refused.');
        } catch (BadCredentialsException $exception) {
            self::assertSame([$message, ['password']], [$exception->getMessage(), $hasher->verified]);
        }
    }

    public function test_turning_sso_only_on_expires_every_session_once(): void
    {
        $expired = [];
        [$manager, $user] = $this->managerWithListener($expired);

        $user->setSsoOnly(true);
        $manager->flush();
        $user->setUsername('renamed');
        $manager->flush();
        $user->setSsoOnly(false);
        $manager->flush();

        self::assertSame(['user'], $expired);
    }

    public function test_turning_sso_only_on_replaces_the_password_with_a_hash_of_a_secret_nobody_knows_and_revokes_second_factor_tokens(): void
    {
        $expired = [];
        [$manager, $user] = $this->managerWithListener($expired);
        $stamp = $user->getTwoFactorStamp();

        $user->setSsoOnly(true);
        $manager->flush();
        $manager->clear();
        $stored = $manager->find(User::class, $user->getId());

        self::assertNotSame('hash', $stored?->getPassword());
        self::assertMatchesRegularExpression('/\A\$2y\$04\$/', (string) $stored?->getPassword());
        self::assertFalse(self::hasher()->isPasswordValid($stored, 'password'));
        self::assertNotSame($stamp, $stored?->getTwoFactorStamp());
    }

    public function test_turning_sso_only_off_keeps_the_unusable_password(): void
    {
        $expired = [];
        [$manager, $user] = $this->managerWithListener($expired);
        $user->setSsoOnly(true);
        $manager->flush();
        $unusable = $user->getPassword();

        $user->setSsoOnly(false);
        $manager->flush();
        $user->setUsername('renamed');
        $manager->flush();

        self::assertSame($unusable, $user->getPassword());
    }

    public function test_other_changes_expire_nothing(): void
    {
        $expired = [];
        [$manager, $user] = $this->managerWithListener($expired);

        $user->setUsername('renamed');
        $manager->flush();
        $identity = new SsoIdentity($user, 'google', 'subject', null, new \DateTimeImmutable());
        $manager->persist($identity);
        $manager->flush();
        $identity->emailAddress = 'x@example.com';
        $manager->flush();

        self::assertSame([], $expired);
    }

    /**
     * @param list<string> $expired
     *
     * @return array{EntityManager, User}
     */
    private function managerWithListener(array &$expired): array
    {
        $manager = self::entityManager(['driver' => 'pdo_sqlite', 'memory' => true]);
        (new SchemaTool($manager))->createSchema(array_map($manager->getClassMetadata(...), [User::class, SsoIdentity::class]));
        $refreshTokens = $this->createStub(RefreshTokenStorageInterface::class);
        $refreshTokens->method('expireAll')->willReturnCallback(static function (UserInterface $user) use (&$expired): void {
            \assert($user instanceof AbstractUser);
            $expired[] = $user->getUsername();
        });
        $listener = new SsoOnlyListener($refreshTokens, self::hasher());
        $manager->getEventManager()->addEventListener([Events::onFlush, Events::postUpdate], $listener);
        $user = new User('user', 'user@example.com', true, ['ROLE_USER'], 'hash');
        $user->setCreatedAt(new \DateTimeImmutable())->setModifiedAt(new \DateTime());
        $manager->persist($user);
        $manager->flush();

        return [$manager, $user];
    }

    private static function hasher(): UserPasswordHasher
    {
        return new UserPasswordHasher(new PasswordHasherFactory([User::class => ['algorithm' => 'bcrypt', 'cost' => 4]]));
    }

    private function event(Passport $passport): CheckPassportEvent
    {
        return new CheckPassportEvent($this->createStub(AuthenticatorInterface::class), $passport);
    }

    private static function badge(UserInterface $user): UserBadge
    {
        return new UserBadge('user', static fn (): UserInterface => $user);
    }
}
