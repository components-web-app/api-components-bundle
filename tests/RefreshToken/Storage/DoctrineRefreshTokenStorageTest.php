<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Tests\RefreshToken\Storage;

use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\Persistence\ManagerRegistry;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Silverback\ApiComponentsBundle\RefreshToken\Storage\DoctrineRefreshTokenStorage;
use Silverback\ApiComponentsBundle\RefreshToken\Storage\LiveSession;
use Silverback\ApiComponentsBundle\RefreshToken\Storage\LiveSessionUser;
use Silverback\ApiComponentsBundle\Tests\Functional\TestBundle\Entity\RefreshToken;
use Silverback\ApiComponentsBundle\Tests\Functional\TestBundle\Entity\User;
use Silverback\ApiComponentsBundle\Tests\Helper\Session\SessionDatabaseTrait;

#[CoversClass(DoctrineRefreshTokenStorage::class)]
final class DoctrineRefreshTokenStorageTest extends TestCase
{
    use SessionDatabaseTrait;

    private string $timezone;

    protected function setUp(): void
    {
        $this->timezone = date_default_timezone_get();
        date_default_timezone_set('Pacific/Auckland');
        $this->setUpSessionDatabase();
    }

    protected function tearDown(): void
    {
        date_default_timezone_set($this->timezone);
    }

    public function test_a_ttl_of_zero_from_the_environment_is_refused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('silverback_api_components.refresh_token.ttl must be at least 1 second, got 0.');

        new DoctrineRefreshTokenStorage($this->createStub(ManagerRegistry::class), 0, ['class' => 'App\Entity\RefreshToken']);
    }

    public function test_a_ttl_of_one_second_is_accepted(): void
    {
        $this->expectNotToPerformAssertions();

        new DoctrineRefreshTokenStorage($this->createStub(ManagerRegistry::class), 1, ['class' => 'App\Entity\RefreshToken']);
    }

    public function test_signing_in_records_activity_now_in_utc(): void
    {
        $user = $this->persistUser();

        $this->storage->create($user, 'signed-in');

        $sessions = $this->sessions();
        self::assertFalse($sessions['signed-in']['expired']);
        self::assertIsString($sessions['signed-in']['lastActivityAt']);
        self::assertEqualsWithDelta(time(), (new \DateTimeImmutable($sessions['signed-in']['lastActivityAt'], new \DateTimeZone('UTC')))->getTimestamp(), 5);
    }

    public function test_a_live_session_is_found_with_its_last_activity_in_utc_and_the_users_stored_limit_and_roles(): void
    {
        $user = $this->persistUser('editor', ['ROLE_CMS_ADMIN']);
        $user->setIdleTimeoutMinutes(15);
        $this->entityManager->flush();
        $this->persistRefreshToken($user, 'live', '+1 hour', '2026-12-01 09:30:00', '2026-11-30 08:00:00');
        $user->setRoles(['ROLE_USER'])->setIdleTimeoutMinutes(null);

        $session = $this->storage->findLive($user, 'live');

        self::assertEquals(new LiveSession(new \DateTimeImmutable('2026-12-01 09:30:00', new \DateTimeZone('UTC')), ['ROLE_CMS_ADMIN'], 15, new \DateTimeImmutable('2026-11-30 08:00:00'), new LiveSessionUser(true, false)), $session);
        self::assertSame((new \DateTimeImmutable('2026-11-30 08:00:00'))->getTimestamp(), $session?->startedAt?->getTimestamp());
        self::assertSame('UTC', $session?->lastActivityAt?->getTimezone()->getName());
    }

    public function test_a_live_session_with_no_recorded_activity_is_found_without_it(): void
    {
        $user = $this->persistUser();
        $this->persistRefreshToken($user, 'live', '+1 hour', null, '2026-11-30 08:00:00');

        self::assertEquals(new LiveSession(null, ['ROLE_USER'], null, new \DateTimeImmutable('2026-11-30 08:00:00'), new LiveSessionUser(true, false)), $this->storage->findLive($user, 'live'));
    }

    public function test_a_live_session_carries_the_stored_users_status_two_factor_and_set_up_skip_in_utc(): void
    {
        $user = $this->persistUser('editor', ['ROLE_CMS_ADMIN']);
        $user->setEnabled(false)->setTwoFactorEnabled(true)->setTwoFactorSetupSkippedAt(new \DateTimeImmutable('2026-12-01 09:30:00', new \DateTimeZone('UTC')));
        $this->entityManager->flush();
        $this->persistRefreshToken($user, 'live', '+1 hour', null, '2026-11-30 08:00:00');
        $user->setEnabled(true)->setTwoFactorEnabled(false)->setTwoFactorSetupSkippedAt(null);

        $state = $this->storage->findLive($user, 'live')?->user;

        self::assertEquals(new LiveSessionUser(false, true, new \DateTimeImmutable('2026-12-01 09:30:00', new \DateTimeZone('UTC'))), $state);
        self::assertSame('UTC', $state?->twoFactorSetupSkippedAt?->getTimezone()->getName());
    }

    public function test_an_ended_unknown_or_another_users_session_is_not_found(): void
    {
        $user = $this->persistUser();
        $other = $this->persistUser('other');
        $this->persistRefreshToken($user, 'ended', '-1 second');
        $this->persistRefreshToken($other, 'others');

        self::assertSame([null, null, null], [
            $this->storage->findLive($user, 'ended'),
            $this->storage->findLive($user, 'unknown'),
            $this->storage->findLive($user, 'others'),
        ]);
    }

    /**
     * @return iterable<string, array{?string, string}>
     */
    public static function activity(): iterable
    {
        yield 'never recorded' => [null, '2026-12-01 12:00:00'];
        yield 'a minute and a second ago' => ['2026-12-01 11:58:59', '2026-12-01 12:00:00'];
        yield 'exactly a minute ago' => ['2026-12-01 11:59:00', '2026-12-01 12:00:00'];
        yield 'fifty-nine seconds ago' => ['2026-12-01 11:59:01', '2026-12-01 11:59:01'];
    }

    #[DataProvider('activity')]
    public function test_activity_is_recorded_in_utc_at_most_once_a_minute(?string $lastActivityAt, string $expected): void
    {
        $user = $this->persistUser();
        $this->persistRefreshToken($user, 'live', '+1 hour', $lastActivityAt);
        $this->persistRefreshToken($user, 'other', '+1 hour');

        $this->storage->recordActivity($user, 'live', new \DateTimeImmutable('2026-12-02 01:00:00', new \DateTimeZone('Pacific/Auckland')));

        $sessions = $this->sessions();
        self::assertSame([$expected, null], [$sessions['live']['lastActivityAt'], $sessions['other']['lastActivityAt']]);
    }

    public function test_activity_is_not_recorded_on_another_users_session(): void
    {
        $user = $this->persistUser();
        $other = $this->persistUser('other');
        $this->persistRefreshToken($other, 'others');

        $this->storage->recordActivity($user, 'others', new \DateTimeImmutable());

        self::assertNull($this->sessions()['others']['lastActivityAt']);
    }

    public function test_every_session_of_the_user_ends(): void
    {
        $user = $this->persistUser();
        $other = $this->persistUser('other');
        $this->persistRefreshToken($user, 'one');
        $this->persistRefreshToken($user, 'two');
        $this->persistRefreshToken($other, 'others');

        $this->storage->expireAll($user);

        self::assertSame(['one' => true, 'others' => false, 'two' => true], array_map(static fn (array $session): bool => $session['expired'], $this->sessions()));
    }

    public function test_every_session_but_the_one_kept_ends_including_one_with_no_id(): void
    {
        $user = $this->persistUser();
        $this->persistRefreshToken($user, 'kept');
        $this->persistRefreshToken($user, 'ended');
        $legacy = new RefreshToken();
        $legacy->setUser($user)->setCreatedAt(new \DateTimeImmutable())->setExpiresAt(new \DateTimeImmutable('+1 hour'));
        $this->entityManager->persist($legacy);
        $this->entityManager->flush();

        $this->storage->expireAll($user, 'kept');

        self::assertSame(['' => true, 'ended' => true, 'kept' => false], array_map(static fn (array $session): bool => $session['expired'], $this->sessions()));
    }

    public function test_a_new_session_lives_for_the_ttl_and_leaves_the_users_other_sessions_live(): void
    {
        $user = $this->persistUser();

        $this->storage->create($user, 'laptop');
        $this->storage->create($user, 'phone');

        $this->assertLive(['laptop', 'phone']);
        $session = $this->storedSession('phone');
        self::assertEqualsWithDelta(time(), $session->getCreatedAt()?->getTimestamp(), 5);
        self::assertEqualsWithDelta(time() + 3600, $session->getExpiresAt()?->getTimestamp(), 5);
        self::assertSame((string) $user->getId(), (string) $session->getUser());
    }

    public function test_two_rows_can_never_hold_one_session(): void
    {
        $this->storage->create($this->persistUser(), 'session');

        $this->expectException(UniqueConstraintViolationException::class);

        $this->storage->create($this->persistUser('other'), 'session');
    }

    public function test_extending_a_live_session_gives_it_the_whole_ttl_again_and_no_other_session(): void
    {
        $user = $this->persistUser();
        $this->persistRefreshToken($user, 'session', '+1 minute');
        $this->persistRefreshToken($user, 'phone', '+1 minute');

        self::assertTrue($this->storage->extend($user, 'session'));

        self::assertEqualsWithDelta(time() + 3600, $this->storedSession('session')->getExpiresAt()?->getTimestamp(), 5);
        self::assertEqualsWithDelta(time() + 60, $this->storedSession('phone')->getExpiresAt()?->getTimestamp(), 5);
    }

    public function test_extending_a_session_never_takes_it_past_the_time_given(): void
    {
        $user = $this->persistUser();
        $this->persistRefreshToken($user, 'session', '+1 minute');
        $notAfter = new \DateTimeImmutable('+10 minutes');

        self::assertTrue($this->storage->extend($user, 'session', $notAfter));

        self::assertSame($notAfter->getTimestamp(), $this->storedSession('session')->getExpiresAt()?->getTimestamp());
    }

    public function test_a_time_later_than_the_ttl_still_gives_the_session_only_the_ttl(): void
    {
        $user = $this->persistUser();
        $this->persistRefreshToken($user, 'session', '+1 minute');

        self::assertTrue($this->storage->extend($user, 'session', new \DateTimeImmutable('+2 hours')));

        self::assertEqualsWithDelta(time() + 3600, $this->storedSession('session')->getExpiresAt()?->getTimestamp(), 5);
    }

    public function test_every_extension_changes_the_row_so_mysql_counts_it_when_the_expiry_is_the_same_second(): void
    {
        $user = $this->persistUser();
        $this->storage->create($user, 'session');
        $before = $this->version('session');

        self::assertTrue($this->storage->extend($user, 'session'));
        self::assertTrue($this->storage->extend($user, 'session'));

        self::assertSame($before + 2, $this->version('session'));
    }

    public function test_an_ended_expired_unknown_or_other_users_session_is_never_extended(): void
    {
        $user = $this->persistUser();
        $other = $this->persistUser('other');
        $this->persistRefreshToken($user, 'expired', '-1 second');
        $this->storage->create($user, 'ended');
        $this->storage->expire($user, 'ended');
        $this->storage->create($other, 'others');

        foreach (['expired', 'ended', 'others', 'unknown', ''] as $sessionId) {
            self::assertFalse($this->storage->extend($user, $sessionId), $sessionId);
        }
        $this->assertLive(['others']);
    }

    public function test_a_row_from_before_sessions_belongs_to_no_session(): void
    {
        $user = $this->persistUser();
        $row = new RefreshToken();
        $row->setUser($user)->setCreatedAt(new \DateTimeImmutable())->setExpiresAt(new \DateTimeImmutable('+1 hour'));
        $this->entityManager->persist($row);
        $this->entityManager->flush();

        self::assertFalse($this->storage->extend($user, ''));
    }

    public function test_expiring_one_session_ends_it_only_for_its_own_user_and_leaves_the_others(): void
    {
        $user = $this->persistUser();
        $other = $this->persistUser('other');
        $this->storage->create($user, 'laptop');
        $this->storage->create($user, 'phone');
        $this->storage->create($other, 'others');

        $this->storage->expire($user, 'others');
        $this->storage->expire($user, 'laptop');

        $this->assertLive(['others', 'phone']);
    }

    public function test_an_ended_session_is_dated_a_day_back_so_a_server_whose_clock_is_behind_cannot_extend_it(): void
    {
        $user = $this->persistUser();
        $this->storage->create($user, 'one');
        $this->storage->create($user, 'all');

        $this->storage->expire($user, 'one');
        $this->storage->expireAll($user);

        foreach (['one', 'all'] as $sessionId) {
            self::assertEqualsWithDelta(time() - 86400, $this->storedSession($sessionId)->getExpiresAt()?->getTimestamp(), 3700);
        }
    }

    public function test_expiring_a_users_sessions_flushes_nothing_else(): void
    {
        $user = $this->persistUser();
        $this->storage->create($user, 'session');
        $this->entityManager->persist(new User('unflushed', 'unflushed@example.com'));

        $this->storage->expireAll($user);

        self::assertSame(1, (int) $this->entityManager->getConnection()->fetchOne(\sprintf('SELECT COUNT(*) FROM %s', $this->entityManager->getClassMetadata(User::class)->getTableName())));
        $this->assertLive([]);
    }

    public function test_expiring_every_users_sessions_leaves_none_live(): void
    {
        $this->storage->create($this->persistUser(), 'session');
        $this->storage->create($this->persistUser('other'), 'others');

        $this->storage->expireAllUsers();

        $this->assertLive([]);
    }

    private function storedSession(string $sessionId): RefreshToken
    {
        $this->entityManager->clear();
        $stored = $this->entityManager->createQuery(\sprintf('SELECT rt FROM %s rt WHERE rt.sessionId = :id', RefreshToken::class))->setParameter('id', $sessionId)->getSingleResult();
        self::assertInstanceOf(RefreshToken::class, $stored);

        return $stored;
    }

    private function version(string $sessionId): int
    {
        return (int) $this->entityManager->createQuery(\sprintf('SELECT rt.version FROM %s rt WHERE rt.sessionId = :id', RefreshToken::class))->setParameter('id', $sessionId)->getSingleScalarResult();
    }

    /**
     * @param list<string> $sessionIds
     */
    private function assertLive(array $sessionIds): void
    {
        self::assertSame($sessionIds, array_keys(array_filter($this->sessions(), static fn (array $session): bool => !$session['expired'])));
    }
}
