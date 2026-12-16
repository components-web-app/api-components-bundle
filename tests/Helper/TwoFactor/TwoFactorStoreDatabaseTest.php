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
use Doctrine\ORM\Tools\SchemaTool;
use PHPUnit\Framework\TestCase;
use Silverback\ApiComponentsBundle\Entity\TwoFactor\TwoFactorPasskey;
use Silverback\ApiComponentsBundle\Entity\TwoFactor\TwoFactorRecoveryCode;
use Silverback\ApiComponentsBundle\Helper\TwoFactor\SecretBox;
use Silverback\ApiComponentsBundle\Helper\TwoFactor\TwoFactorStore;
use Silverback\ApiComponentsBundle\Repository\TwoFactor\TwoFactorPasskeyRepository;
use Silverback\ApiComponentsBundle\Repository\TwoFactor\TwoFactorRecoveryCodeRepository;
use Silverback\ApiComponentsBundle\Tests\Doctrine\Extension\ORM\RouteDatabaseTrait;
use Silverback\ApiComponentsBundle\Tests\Functional\TestBundle\Entity\User;
use Silverback\ApiComponentsBundle\Tests\Security\AttemptCounterDatabase;
use Symfony\Component\Clock\MockClock;

final class TwoFactorStoreDatabaseTest extends TestCase
{
    use RouteDatabaseTrait;
    use TwoFactorDatabaseTrait;

    private const string SECRET = 'kernel-secret';

    private EntityManager $entityManager;
    private EntityManager $otherEntityManager;

    protected function setUp(): void
    {
        $parameters = self::connectionParameters();
        $this->entityManager = self::entityManager($parameters);
        $schemaTool = new SchemaTool($this->entityManager);
        if (!($parameters['memory'] ?? false)) {
            $schemaTool->dropDatabase();
        }
        $schemaTool->createSchema(array_map($this->entityManager->getClassMetadata(...), [User::class, TwoFactorRecoveryCode::class, TwoFactorPasskey::class]));
        $this->otherEntityManager = ($parameters['memory'] ?? false) ? $this->entityManager : self::entityManager($parameters);
    }

    public function test_the_tables_carry_the_bundle_prefix(): void
    {
        self::assertSame(['_acb_two_factor_recovery_code', '_acb_two_factor_passkey'], [
            $this->entityManager->getClassMetadata(TwoFactorRecoveryCode::class)->getTableName(),
            $this->entityManager->getClassMetadata(TwoFactorPasskey::class)->getTableName(),
        ]);
    }

    public function test_a_passkey_id_that_is_not_a_uuid_finds_nothing(): void
    {
        $user = $this->persistUser();

        self::assertNull($this->store($this->entityManager)->passkey($user, 'not-a-uuid'));
    }

    public function test_two_claims_of_one_totp_step_have_exactly_one_winner(): void
    {
        $user = $this->persistUser();
        $other = $this->otherEntityManager->find(User::class, $user->getId());

        $first = $this->store($this->entityManager)->claimTotpStep($user, 1000);
        $second = $this->store($this->otherEntityManager)->claimTotpStep($other, 1000);

        self::assertSame([true, false], [$first, $second]);
        self::assertSame(1000, $this->storedLastStep($user));
    }

    public function test_an_earlier_step_cannot_be_claimed_after_a_later_one(): void
    {
        $user = $this->persistUser();
        $store = $this->store($this->entityManager);

        self::assertTrue($store->claimTotpStep($user, 1001));
        self::assertFalse($store->claimTotpStep($user, 1000));
        self::assertTrue($store->claimTotpStep($user, 1002));
        self::assertSame(1002, $this->storedLastStep($user));
    }

    public function test_two_uses_of_one_recovery_code_have_exactly_one_winner(): void
    {
        $user = $this->persistUser();
        $codes = $this->store($this->entityManager)->replaceRecoveryCodes($user);
        $other = $this->otherEntityManager->find(User::class, $user->getId());

        $first = $this->store($this->entityManager)->useRecoveryCode($user, $codes[0]);
        $second = $this->store($this->otherEntityManager)->useRecoveryCode($other, $codes[0]);

        self::assertSame([true, false], [$first, $second]);
        self::assertSame(9, $this->store($this->entityManager)->recoveryCodeCount($user));
    }

    public function test_regenerated_recovery_codes_replace_the_old_ones(): void
    {
        $user = $this->persistUser();
        $store = $this->store($this->entityManager);
        $old = $store->replaceRecoveryCodes($user);

        $new = $store->replaceRecoveryCodes($user);

        self::assertCount(10, $new);
        self::assertFalse($store->useRecoveryCode($user, $old[0]));
        self::assertTrue($store->useRecoveryCode($user, $new[0]));
    }

    public function test_recovery_codes_are_stored_only_as_keyed_hashes(): void
    {
        $user = $this->persistUser();
        $codes = $this->store($this->entityManager)->replaceRecoveryCodes($user);

        $stored = $this->entityManager->getConnection()->fetchFirstColumn('SELECT hash FROM ' . $this->entityManager->getClassMetadata(TwoFactorRecoveryCode::class)->getTableName());

        self::assertCount(10, $stored);
        foreach ($stored as $hash) {
            self::assertMatchesRegularExpression('/\A[0-9a-f]{64}\z/', $hash);
            self::assertNotContains(hash('sha256', $codes[0]), $stored);
        }
    }

    public function test_two_uses_of_one_passkey_challenge_have_exactly_one_winner(): void
    {
        $user = $this->persistUser();
        $passkey = new TwoFactorPasskey($user, 'Laptop', 'credential', 'key', (string) $user->getId(), '00000000-0000-0000-0000-000000000000', [], 0, null, null, null, new \DateTimeImmutable());
        $this->entityManager->persist($passkey);
        $this->entityManager->flush();
        $other = $this->otherEntityManager->find(TwoFactorPasskey::class, $passkey->getId());

        $first = $this->store($this->entityManager)->claimPasskeyUse($passkey, 5000, 1, false, true);
        $second = $this->store($this->otherEntityManager)->claimPasskeyUse($other, 5000, 1, false, true);
        $earlier = $this->store($this->otherEntityManager)->claimPasskeyUse($other, 4000, 2, false, true);

        self::assertSame([true, false, false], [$first, $second, $earlier]);
    }

    public function test_a_skip_sets_the_time_and_keeps_the_first_skip_only_when_asked_to(): void
    {
        $first = new \DateTimeImmutable('2026-12-01 12:00:00', new \DateTimeZone('UTC'));
        $now = new MockClock('2026-12-05 12:00:00', 'UTC');
        $never = $this->persistUser();
        $kept = $this->persistUser('kept')->setTwoFactorSetupSkippedAt($first);
        $moved = $this->persistUser('moved')->setTwoFactorSetupSkippedAt($first);

        $this->store($this->entityManager, $now, true)->skipSetup($never);
        $this->store($this->entityManager, $now, true)->skipSetup($kept);
        $this->store($this->entityManager, $now)->skipSetup($moved);
        $this->entityManager->clear();

        self::assertSame(['2026-12-05 12:00:00', '2026-12-01 12:00:00', '2026-12-05 12:00:00'], array_map(
            fn (User $user): ?string => $this->entityManager->find(User::class, $user->getId())?->getTwoFactorSetupSkippedAt()?->format('Y-m-d H:i:s'),
            [$never, $kept, $moved],
        ));
    }

    private function store(EntityManager $entityManager, ?MockClock $clock = null, bool $keepFirstSetupSkip = false): TwoFactorStore
    {
        return new TwoFactorStore($entityManager, new TwoFactorRecoveryCodeRepository(AttemptCounterDatabase::registry($entityManager)), new TwoFactorPasskeyRepository(AttemptCounterDatabase::registry($entityManager)), new SecretBox(self::SECRET), $clock ?? new MockClock(), self::SECRET, $keepFirstSetupSkip);
    }

    private function storedLastStep(User $user): int
    {
        return (int) $this->entityManager->getConnection()->fetchOne('SELECT two_factor_last_totp_step FROM ' . $this->entityManager->getClassMetadata(User::class)->getTableName() . ' WHERE id = ?', [(string) $user->getId()]);
    }
}
