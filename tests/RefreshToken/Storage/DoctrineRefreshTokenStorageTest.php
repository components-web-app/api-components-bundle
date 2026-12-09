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

use Doctrine\Persistence\ManagerRegistry;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Silverback\ApiComponentsBundle\RefreshToken\Storage\DoctrineRefreshTokenStorage;
use Silverback\ApiComponentsBundle\RefreshToken\Storage\LiveSession;
use Silverback\ApiComponentsBundle\Tests\Functional\TestBundle\Entity\RefreshToken;
use Silverback\ApiComponentsBundle\Tests\Security\Session\SessionDatabaseTrait;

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
        $this->persistRefreshToken($user, 'live', '+1 hour', '2026-12-01 09:30:00');
        $user->setRoles(['ROLE_USER'])->setIdleTimeoutMinutes(null);

        $session = $this->storage->findLive($user, 'live');

        self::assertEquals(new LiveSession(new \DateTimeImmutable('2026-12-01 09:30:00', new \DateTimeZone('UTC')), ['ROLE_CMS_ADMIN'], 15), $session);
        self::assertSame('UTC', $session?->lastActivityAt?->getTimezone()->getName());
    }

    public function test_a_live_session_with_no_recorded_activity_is_found_without_it(): void
    {
        $user = $this->persistUser();
        $this->persistRefreshToken($user, 'live');

        self::assertEquals(new LiveSession(null, ['ROLE_USER'], null), $this->storage->findLive($user, 'live'));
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
}
