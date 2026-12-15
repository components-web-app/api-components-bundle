<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Helper\TwoFactor;

use Doctrine\ORM\EntityManagerInterface;
use ParagonIE\ConstantTime\Base32;
use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use Silverback\ApiComponentsBundle\Entity\TwoFactor\TwoFactorPasskey;
use Silverback\ApiComponentsBundle\Entity\TwoFactor\TwoFactorRecoveryCode;
use Silverback\ApiComponentsBundle\Entity\User\AbstractUser;
use Silverback\ApiComponentsBundle\Security\DerivedKey;

final readonly class TwoFactorStore
{
    public const string RECOVERY_CODE_PURPOSE = 'cwa-two-factor-recovery-code';
    public const int RECOVERY_CODE_COUNT = 10;
    public const int RECOVERY_CODE_LENGTH = 10;
    public const string TOTP = 'totp';
    public const string PASSKEY = 'passkey';
    public const string RECOVERY = 'recovery';

    private string $recoveryKey;

    public function __construct(
        private EntityManagerInterface $entityManager,
        private SecretBox $secretBox,
        private ClockInterface $clock,
        #[\SensitiveParameter]
        string $secret,
        private bool $keepFirstSetupSkip = false,
    ) {
        $this->recoveryKey = DerivedKey::from($secret, self::RECOVERY_CODE_PURPOSE);
    }

    public function secret(AbstractUser $user): ?string
    {
        $stored = $user->getTwoFactorSecret();

        return null === $stored ? null : $this->secretBox->decrypt($stored, self::context($user));
    }

    public function startEnrolment(AbstractUser $user): string
    {
        $secret = TotpAuthenticator::newSecret();
        $user->setTwoFactorSecret($this->secretBox->encrypt($secret, self::context($user)))->setTwoFactorLastTotpStep(null);
        $this->entityManager->flush();

        return $secret;
    }

    public function claimTotpStep(AbstractUser $user, int $step): bool
    {
        $claimed = 1 === $this->entityManager->createQuery(\sprintf('UPDATE %s u SET u.twoFactorLastTotpStep = :step WHERE u.id = :id AND (u.twoFactorLastTotpStep IS NULL OR u.twoFactorLastTotpStep < :step)', $this->rootClass($user)))
            ->setParameter('step', $step)
            ->setParameter('id', $user->getId(), 'uuid')
            ->execute();
        if ($claimed) {
            $user->setTwoFactorLastTotpStep($step);
            $this->entityManager->getUnitOfWork()->setOriginalEntityProperty(spl_object_id($user), 'twoFactorLastTotpStep', $step);
        }

        return $claimed;
    }

    /**
     * @return list<string>
     */
    public function enable(AbstractUser $user): array
    {
        $user->setTwoFactorEnabled(true)->setTwoFactorSetupSkippedAt(null)->bumpTwoFactorStamp();
        $this->entityManager->flush();

        return $this->replaceRecoveryCodes($user);
    }

    public function disable(AbstractUser $user): void
    {
        $user->setTwoFactorEnabled(false)->setTwoFactorSecret(null)->setTwoFactorLastTotpStep(null)->setTwoFactorSetupSkippedAt(null)->bumpTwoFactorStamp();
        $this->entityManager->flush();
        foreach ([TwoFactorRecoveryCode::class, TwoFactorPasskey::class] as $class) {
            $this->entityManager->createQuery(\sprintf('DELETE FROM %s e WHERE e.user = :user', $class))->setParameter('user', $user->getId(), 'uuid')->execute();
        }
    }

    public function skipSetup(AbstractUser $user): void
    {
        if (!$this->keepFirstSetupSkip || null === $user->getTwoFactorSetupSkippedAt()) {
            $user->setTwoFactorSetupSkippedAt($this->clock->now());
        }
        $this->entityManager->flush();
    }

    public function bumpStamp(AbstractUser $user): void
    {
        $user->bumpTwoFactorStamp();
        $this->entityManager->flush();
    }

    /**
     * @return list<string>
     */
    public function replaceRecoveryCodes(AbstractUser $user): array
    {
        $this->entityManager->createQuery(\sprintf('DELETE FROM %s e WHERE e.user = :user', TwoFactorRecoveryCode::class))->setParameter('user', $user->getId(), 'uuid')->execute();
        $codes = [];
        $now = $this->clock->now();
        while (\count($codes) < self::RECOVERY_CODE_COUNT) {
            $code = substr(Base32::encodeUpperUnpadded(random_bytes(7)), 0, self::RECOVERY_CODE_LENGTH);
            $codes[$code] = $code;
        }
        foreach ($codes as $code) {
            $this->entityManager->persist(new TwoFactorRecoveryCode($this->recoveryHash($user, $code), $user, $now));
        }
        $this->entityManager->flush();

        return array_values($codes);
    }

    public static function normaliseRecoveryCode(string $code): ?string
    {
        $normalised = strtoupper(str_replace([' ', '-'], '', $code));

        return 1 === preg_match('/\A[A-Z2-7]{' . self::RECOVERY_CODE_LENGTH . '}\z/', $normalised) ? $normalised : null;
    }

    public function useRecoveryCode(AbstractUser $user, #[\SensitiveParameter] string $code): bool
    {
        $normalised = self::normaliseRecoveryCode($code);
        if (null === $normalised) {
            return false;
        }

        return 1 === $this->entityManager->createQuery(\sprintf('DELETE FROM %s e WHERE e.user = :user AND e.hash = :hash', TwoFactorRecoveryCode::class))
            ->setParameter('user', $user->getId(), 'uuid')
            ->setParameter('hash', $this->recoveryHash($user, $normalised))
            ->execute();
    }

    public function recoveryCodeCount(AbstractUser $user): int
    {
        return (int) $this->entityManager->createQuery(\sprintf('SELECT COUNT(e.hash) FROM %s e WHERE e.user = :user', TwoFactorRecoveryCode::class))->setParameter('user', $user->getId(), 'uuid')->getSingleScalarResult();
    }

    /**
     * @return list<TwoFactorPasskey>
     */
    public function passkeys(AbstractUser $user): array
    {
        return $this->entityManager->getRepository(TwoFactorPasskey::class)->findBy(['user' => $user->getId()], ['createdAt' => 'ASC']);
    }

    public function passkey(AbstractUser $user, string $id): ?TwoFactorPasskey
    {
        if (!Uuid::isValid($id)) {
            return null;
        }

        return $this->entityManager->getRepository(TwoFactorPasskey::class)->findOneBy(['user' => $user->getId(), 'id' => $id]);
    }

    public function addPasskey(TwoFactorPasskey $passkey): void
    {
        $this->entityManager->persist($passkey);
        $this->entityManager->flush();
    }

    public function removePasskey(TwoFactorPasskey $passkey): void
    {
        $this->entityManager->remove($passkey);
        $this->entityManager->flush();
    }

    public function claimPasskeyUse(TwoFactorPasskey $passkey, int $issuedAt, int $signCount, ?bool $backupStatus, ?bool $uvInitialized): bool
    {
        $now = $this->clock->now();
        $claimed = 1 === $this->entityManager->createQuery(\sprintf('UPDATE %s p SET p.lastChallengeAt = :issuedAt, p.signCount = :signCount, p.backupStatus = :backupStatus, p.uvInitialized = :uvInitialized, p.lastUsedAt = :now WHERE p.id = :id AND (p.lastChallengeAt IS NULL OR p.lastChallengeAt < :issuedAt)', TwoFactorPasskey::class))
            ->setParameter('issuedAt', $issuedAt)
            ->setParameter('signCount', $signCount)
            ->setParameter('backupStatus', $backupStatus)
            ->setParameter('uvInitialized', $uvInitialized)
            ->setParameter('now', $now, 'datetime_immutable')
            ->setParameter('id', $passkey->getId(), 'uuid')
            ->execute();
        if ($claimed) {
            $this->entityManager->refresh($passkey);
        }

        return $claimed;
    }

    /**
     * @return list<string>
     */
    public function methods(AbstractUser $user, bool $passkeysEnabled): array
    {
        if (!$user->isTwoFactorEnabled()) {
            return [];
        }
        $methods = self::hasTotp($user) ? [self::TOTP] : [];
        if ($passkeysEnabled && [] !== $this->passkeys($user)) {
            $methods[] = self::PASSKEY;
        }
        if ($this->recoveryCodeCount($user) > 0) {
            $methods[] = self::RECOVERY;
        }

        return $methods;
    }

    /**
     * @return list<string>
     */
    public static function enrolMethods(AbstractUser $user, bool $passkeysEnabled): array
    {
        $methods = $user->isTwoFactorEnabled() && self::hasTotp($user) ? [] : [self::TOTP];
        if ($passkeysEnabled) {
            $methods[] = self::PASSKEY;
        }

        return $methods;
    }

    public static function hasTotp(AbstractUser $user): bool
    {
        return null !== $user->getTwoFactorSecret() && null !== $user->getTwoFactorLastTotpStep();
    }

    private function recoveryHash(AbstractUser $user, string $code): string
    {
        return hash_hmac('sha256', $user->getId() . '|' . $code, $this->recoveryKey);
    }

    private static function context(AbstractUser $user): string
    {
        return 'user:' . $user->getId();
    }

    private function rootClass(AbstractUser $user): string
    {
        return $this->entityManager->getClassMetadata($user::class)->rootEntityName;
    }
}
