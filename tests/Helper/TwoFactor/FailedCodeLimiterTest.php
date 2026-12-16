<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Tests\Helper\TwoFactor;

use Doctrine\ORM\EntityManager;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Ramsey\Uuid\Uuid;
use Silverback\ApiComponentsBundle\Exception\AttemptLimitException;
use Silverback\ApiComponentsBundle\Helper\TwoFactor\FailedCodeLimiter;
use Silverback\ApiComponentsBundle\Repository\Security\AttemptCountRepository;
use Silverback\ApiComponentsBundle\Security\AttemptCounter;
use Silverback\ApiComponentsBundle\Security\AttemptLimiter;
use Silverback\ApiComponentsBundle\Security\ClientIpAddressResolver;
use Silverback\ApiComponentsBundle\Tests\Doctrine\Extension\ORM\RouteDatabaseTrait;
use Silverback\ApiComponentsBundle\Tests\Functional\TestBundle\Entity\User;
use Silverback\ApiComponentsBundle\Tests\Security\AttemptCounterDatabase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;

#[CoversClass(FailedCodeLimiter::class)]
#[CoversClass(AttemptCountRepository::class)]
final class FailedCodeLimiterTest extends TestCase
{
    use RouteDatabaseTrait;

    /** @var array<string, mixed> */
    private array $parameters;
    private ?string $file = null;
    private MockClock $clock;
    private EntityManager $entityManager;

    protected function setUp(): void
    {
        $this->parameters = self::connectionParameters();
        if ($this->parameters['memory'] ?? false) {
            $this->file = (string) tempnam(sys_get_temp_dir(), 'failed-code-limiter-');
            $this->parameters = ['driver' => 'pdo_sqlite', 'path' => $this->file];
        }
        $this->clock = new MockClock('2026-12-01 12:00:00');
        $this->entityManager = AttemptCounterDatabase::entityManager($this->parameters);
        AttemptCounterDatabase::recreateSchema($this->entityManager, false);
    }

    protected function tearDown(): void
    {
        $this->entityManager->getConnection()->close();
        if (null !== $this->file) {
            unlink($this->file);
        }
    }

    public function test_five_wrong_codes_per_user_in_fifteen_minutes_then_even_a_right_one_is_refused(): void
    {
        $limiter = $this->limiter();
        $user = self::user();
        self::assertTrue($limiter->verify($user, self::request(), static fn (): bool => true));
        for ($attempt = 0; $attempt < 5; ++$attempt) {
            self::assertFalse($limiter->verify($user, self::request(), static fn (): bool => false));
        }

        try {
            $limiter->verify($user, self::request(), static fn (): bool => false);
            self::fail('The sixth code was checked.');
        } catch (AttemptLimitException $exception) {
            self::assertSame('Too many two-factor attempts. Try again later.', $exception->getMessage());
            self::assertSame(AttemptLimitException::TOO_MANY_ATTEMPTS, $exception->reason);
            self::assertNull($exception->until);
            self::assertEqualsWithDelta(900, $exception->getHeaders()['Retry-After'], 5);
        }
        $checked = false;
        try {
            $limiter->verify($user, self::request(), static function () use (&$checked): bool {
                $checked = true;

                return true;
            });
        } catch (TooManyRequestsHttpException) {
        }
        self::assertFalse($checked);
        $this->clock->modify('+900 seconds');
        self::assertTrue($limiter->verify($user, self::request(), static fn (): bool => true));
        self::assertTrue($limiter->verify(self::user(), self::request(), static fn (): bool => true));
    }

    public function test_a_code_is_counted_before_it_is_checked_so_codes_at_the_same_time_share_the_limit(): void
    {
        $limiter = $this->limiter();
        $user = self::user();
        $concurrent = [];

        self::assertTrue($limiter->verify($user, self::request(), static function () use ($limiter, $user, &$concurrent): bool {
            for ($attempt = 0; $attempt < 5; ++$attempt) {
                try {
                    $concurrent[] = $limiter->verify($user, self::request(), static fn (): bool => false);
                } catch (TooManyRequestsHttpException) {
                    $concurrent[] = 'refused';
                }
            }

            return true;
        }));

        self::assertSame([false, false, false, false, 'refused'], $concurrent);
        self::assertFalse($limiter->verify($user, self::request(), static fn (): bool => false));
        $this->expectException(TooManyRequestsHttpException::class);
        $limiter->verify($user, self::request(), static fn (): bool => false);
    }

    public function test_right_codes_count_toward_neither_limit(): void
    {
        $limiter = $this->limiter();
        $user = self::user();
        for ($attempt = 0; $attempt < 40; ++$attempt) {
            self::assertTrue($limiter->verify($user, self::request(), static fn (): bool => true));
        }

        self::assertSame(['0', '0', '0'], $this->counts());
        for ($attempt = 0; $attempt < 5; ++$attempt) {
            self::assertFalse($limiter->verify($user, self::request(), static fn (): bool => false));
        }
        $this->expectException(TooManyRequestsHttpException::class);
        $limiter->verify($user, self::request(), static fn (): bool => true);
    }

    public function test_twenty_wrong_codes_in_a_day_refuse_every_code_until_the_day_ends_and_report_it_once(): void
    {
        $blocked = [];
        $limiter = $this->limiter();
        $user = self::user();
        $onBlocked = static function (\DateTimeImmutable $until) use (&$blocked): void {
            $blocked[] = $until->format('Y-m-d H:i:s');
        };
        for ($window = 0; $window < 4; ++$window) {
            for ($attempt = 0; $attempt < 5; ++$attempt) {
                self::assertFalse($limiter->verify($user, self::request(), static fn (): bool => false, $onBlocked));
            }
            $this->clock->modify('+900 seconds');
        }
        self::assertSame(['2026-12-02 12:00:00'], $blocked);

        try {
            $limiter->verify($user, self::request(), static fn (): bool => true, $onBlocked);
            self::fail('A code was checked after twenty wrong ones in a day.');
        } catch (AttemptLimitException $exception) {
            self::assertSame(AttemptLimitException::LOCKED, $exception->reason);
            self::assertSame('2026-12-02 12:00:00', $exception->until?->format('Y-m-d H:i:s'));
            self::assertSame('Too many wrong two-factor codes. Sign-in is blocked until the time in the email we sent, or until an administrator resets two-factor sign-in.', $exception->getMessage());
            self::assertSame(82800, $exception->getHeaders()['Retry-After']);
        }
        self::assertSame(['2026-12-02 12:00:00'], $blocked);
        $this->clock->modify('+82800 seconds');
        self::assertTrue($limiter->verify($user, self::request(), static fn (): bool => true, $onBlocked));
    }

    public function test_a_right_twentieth_code_does_not_trip_the_day_limit(): void
    {
        $limiter = $this->limiter();
        $user = self::user();
        for ($window = 0; $window < 4; ++$window) {
            for ($attempt = 0; $attempt < ($window < 3 ? 5 : 4); ++$attempt) {
                $limiter->verify($user, self::request(), static fn (): bool => false, static fn () => self::fail('The day limit tripped early.'));
            }
            $this->clock->modify('+900 seconds');
        }

        self::assertTrue($limiter->verify($user, self::request(), static fn (): bool => true, static fn () => self::fail('A right code tripped the day limit.')));
    }

    public function test_clearing_a_user_lifts_both_of_their_limits(): void
    {
        $limiter = $this->limiter();
        $user = self::user();
        $other = self::user();
        for ($attempt = 0; $attempt < 5; ++$attempt) {
            $limiter->verify($user, self::request(), static fn (): bool => false);
            $limiter->verify($other, self::request('192.0.2.2'), static fn (): bool => false);
        }

        $limiter->clear($user);

        self::assertTrue($limiter->verify($user, self::request(), static fn (): bool => true));
        $this->expectException(TooManyRequestsHttpException::class);
        $limiter->verify($other, self::request('192.0.2.2'), static fn (): bool => true);
    }

    public function test_thirty_wrong_codes_a_minute_from_one_network_whatever_the_user(): void
    {
        $limiter = $this->limiter();
        for ($attempt = 0; $attempt < 30; ++$attempt) {
            self::assertFalse($limiter->verify(self::user(), self::request('2001:db8:1:1::' . dechex($attempt + 1)), static fn (): bool => false));
        }

        try {
            $limiter->verify(self::user(), self::request('2001:db8:1:1::ff'), static fn (): bool => true);
            self::fail('The thirty-first code from the network was checked.');
        } catch (AttemptLimitException $exception) {
            self::assertSame('Too many requests. Try again shortly.', $exception->getMessage());
            self::assertSame(AttemptLimitException::TOO_MANY_REQUESTS, $exception->reason);
            self::assertNull($exception->until);
            self::assertEqualsWithDelta(60, $exception->getHeaders()['Retry-After'], 5);
        }
        self::assertTrue($limiter->verify(self::user(), self::request('2001:db8:2::1'), static fn (): bool => true));
        $this->clock->modify('+60 seconds');
        self::assertTrue($limiter->verify(self::user(), self::request('2001:db8:1:1::ff'), static fn (): bool => true));
    }

    public function test_a_code_refused_by_a_user_limit_gives_back_its_network_attempt(): void
    {
        $limiter = $this->limiter();
        $user = self::user();
        $locked = self::user();
        for ($window = 0; $window < 4; ++$window) {
            for ($attempt = 0; $attempt < 5; ++$attempt) {
                $limiter->verify($locked, self::request('192.0.2.9'), static fn (): bool => false);
            }
            $this->clock->modify('+900 seconds');
        }
        for ($attempt = 0; $attempt < 5; ++$attempt) {
            $limiter->verify($user, self::request(), static fn (): bool => false);
        }

        for ($attempt = 0; $attempt < 40; ++$attempt) {
            foreach ([$user, $locked] as $refused) {
                try {
                    $limiter->verify($refused, self::request('192.0.2.7'), static fn (): bool => true);
                    self::fail('A refused code was checked.');
                } catch (AttemptLimitException $exception) {
                    self::assertNotSame(AttemptLimitException::TOO_MANY_REQUESTS, $exception->reason);
                }
            }
        }

        self::assertTrue($limiter->verify(self::user(), self::request('192.0.2.7'), static fn (): bool => true));
    }

    public function test_requests_with_an_address_that_cannot_be_read_share_one_network(): void
    {
        $limiter = $this->limiter();
        for ($attempt = 0; $attempt < 30; ++$attempt) {
            $limiter->verify(self::user(), self::request('not an address'), static fn (): bool => false);
        }

        $this->expectException(TooManyRequestsHttpException::class);
        $limiter->verify(self::user(), new Request(), static fn (): bool => true);
    }

    public function test_wrong_codes_at_the_same_time_beyond_the_limit_are_refused(): void
    {
        $user = (string) Uuid::uuid4();
        $start = microtime(true) + 2;
        $processes = [];
        for ($attempt = 0; $attempt < 12; ++$attempt) {
            $process = proc_open([\PHP_BINARY, __DIR__ . '/assets/verify-wrong-code.php', $user, '2001:db8:' . dechex($attempt + 1) . '::1', (string) $start], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, ['ATTEMPT_COUNTER_DATABASE' => json_encode($this->parameters, \JSON_THROW_ON_ERROR)] + getenv());
            self::assertIsResource($process);
            $processes[] = [$process, $pipes];
        }
        $outputs = [];
        foreach ($processes as [$process, $pipes]) {
            $outputs[] = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
            proc_close($process);
        }

        $counts = array_count_values($outputs);
        ksort($counts);
        self::assertSame(['checked' => 5, 'refused' => 7], $counts, implode("\n", $outputs));
        self::assertSame((string) FailedCodeLimiter::USER_LIMIT, (string) $this->entityManager->getConnection()->fetchOne('SELECT attempt_count FROM _acb_attempt_counter WHERE attempt_key = ?', [hash('sha256', FailedCodeLimiter::USER_KEY_PREFIX . $user)]));
    }

    private function limiter(): FailedCodeLimiter
    {
        return new FailedCodeLimiter(new AttemptLimiter(new AttemptCounter(AttemptCounterDatabase::store($this->entityManager), $this->clock), $this->clock), new ClientIpAddressResolver(), AttemptCounterDatabase::store($this->entityManager));
    }

    /**
     * @return list<string>
     */
    private function counts(): array
    {
        return array_map(strval(...), $this->entityManager->getConnection()->fetchFirstColumn('SELECT attempt_count FROM _acb_attempt_counter ORDER BY attempt_key'));
    }

    private static function request(string $address = '192.0.2.1'): Request
    {
        return new Request(server: ['REMOTE_ADDR' => $address]);
    }

    private static function user(): User
    {
        $user = (new User())->setUsername('editor');
        (new \ReflectionProperty($user, 'id'))->setValue($user, Uuid::uuid4());

        return $user;
    }
}
