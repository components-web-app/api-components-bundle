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
use Silverback\ApiComponentsBundle\Entity\TwoFactor\TwoFactorPasskey;
use Silverback\ApiComponentsBundle\Entity\TwoFactor\TwoFactorRecoveryCode;
use Silverback\ApiComponentsBundle\Entity\User\AbstractUser;
use Silverback\ApiComponentsBundle\Repository\TwoFactor\TwoFactorRepository;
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
        private TwoFactorRepository $repository,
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
        return $this->repository->claimTotpStep($user, $step);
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
        $this->repository->deleteRecoveryCodes($user);
        $this->repository->deletePasskeys($user);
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
        $this->repository->deleteRecoveryCodes($user);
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

        return $this->repository->deleteRecoveryCode($user, $this->recoveryHash($user, $normalised));
    }

    public function recoveryCodeCount(AbstractUser $user): int
    {
        return $this->repository->countRecoveryCodes($user);
    }

    /**
     * @return list<TwoFactorPasskey>
     */
    public function passkeys(AbstractUser $user): array
    {
        return $this->repository->findPasskeys($user);
    }

    public function passkey(AbstractUser $user, string $id): ?TwoFactorPasskey
    {
        return $this->repository->findPasskey($user, $id);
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
        return $this->repository->claimPasskeyUse($passkey, $issuedAt, $signCount, $backupStatus, $uvInitialized, $this->clock->now());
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
}
