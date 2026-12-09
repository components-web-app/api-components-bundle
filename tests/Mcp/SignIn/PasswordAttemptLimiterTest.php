<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Tests\Mcp\SignIn;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Silverback\ApiComponentsBundle\Mcp\SignIn\PasswordAttemptLimiter;
use Silverback\ApiComponentsBundle\Tests\Functional\TestBundle\Entity\User;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\RateLimiter\Storage\InMemoryStorage;

#[CoversClass(PasswordAttemptLimiter::class)]
final class PasswordAttemptLimiterTest extends TestCase
{
    public function test_five_wrong_passwords_per_user_are_allowed_in_fifteen_minutes_and_then_even_the_right_one_is_refused(): void
    {
        $limiter = new PasswordAttemptLimiter(new RateLimiterFactory(PasswordAttemptLimiter::CONFIG, new InMemoryStorage()));
        $user = self::user('editor');
        for ($attempt = 0; $attempt < 5; ++$attempt) {
            self::assertFalse($limiter->verify($user, static fn (): bool => false));
        }
        self::assertFalse($limiter->verify(self::user('other'), static fn (): bool => false));

        try {
            $limiter->verify($user, static fn (): bool => self::fail('The password was checked.'));
            self::fail('The sixth attempt was allowed.');
        } catch (TooManyRequestsHttpException $exception) {
            self::assertSame('Too many password attempts. Try again later.', $exception->getMessage());
            self::assertEqualsWithDelta(900, $exception->getHeaders()['Retry-After'], 5);
        }
    }

    public function test_a_right_password_uses_no_attempt_and_leaves_the_wrong_ones_counted(): void
    {
        $limiter = new PasswordAttemptLimiter(new RateLimiterFactory(PasswordAttemptLimiter::CONFIG, new InMemoryStorage()));
        $user = self::user('editor');
        self::assertFalse($limiter->verify($user, static fn (): bool => false));
        for ($attempt = 0; $attempt < 10; ++$attempt) {
            self::assertTrue($limiter->verify($user, static fn (): bool => true));
        }
        for ($attempt = 0; $attempt < 4; ++$attempt) {
            self::assertFalse($limiter->verify($user, static fn (): bool => false));
        }

        $this->expectException(TooManyRequestsHttpException::class);
        $limiter->verify($user, static fn (): bool => true);
    }

    public function test_an_attempt_is_counted_before_its_password_is_checked_so_attempts_at_the_same_time_share_the_limit(): void
    {
        $limiter = new PasswordAttemptLimiter(new RateLimiterFactory(PasswordAttemptLimiter::CONFIG, new InMemoryStorage()));
        $user = self::user('editor');
        $concurrent = [];

        self::assertTrue($limiter->verify($user, static function () use ($limiter, $user, &$concurrent): bool {
            for ($attempt = 0; $attempt < 5; ++$attempt) {
                try {
                    $concurrent[] = $limiter->verify($user, static fn (): bool => false);
                } catch (TooManyRequestsHttpException) {
                    $concurrent[] = 'refused';
                }
            }

            return true;
        }));

        self::assertSame([false, false, false, false, 'refused'], $concurrent);
        self::assertFalse($limiter->verify($user, static fn (): bool => false));
        $this->expectException(TooManyRequestsHttpException::class);
        $limiter->verify($user, static fn (): bool => false);
    }

    public function test_a_user_without_an_id_is_limited_by_their_identifier(): void
    {
        $limiter = new PasswordAttemptLimiter(new RateLimiterFactory(['limit' => 1] + PasswordAttemptLimiter::CONFIG, new InMemoryStorage()));
        $limiter->verify((new User())->setUsername('editor'), static fn (): bool => false);
        $limiter->verify((new User())->setUsername('other'), static fn (): bool => false);

        $this->expectException(TooManyRequestsHttpException::class);
        $limiter->verify((new User())->setUsername('editor'), static fn (): bool => true);
    }

    private static function user(string $username): User
    {
        $user = (new User())->setUsername($username);
        (new \ReflectionProperty($user, 'id'))->setValue($user, \Ramsey\Uuid\Uuid::uuid4());

        return $user;
    }
}
