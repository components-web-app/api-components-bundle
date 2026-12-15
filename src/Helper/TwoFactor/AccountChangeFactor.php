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
use Doctrine\Persistence\ManagerRegistry;
use Silverback\ApiComponentsBundle\Entity\User\AbstractUser;
use Silverback\ApiComponentsBundle\Security\Http\ProblemResponses;
use Silverback\ApiComponentsBundle\Validator\Constraints\AccountChangeStepUp;
use Symfony\Component\Validator\ConstraintViolation;

final readonly class AccountChangeFactor
{
    public function __construct(private ManagerRegistry $registry, private StepUp $stepUp)
    {
    }

    /**
     * @return array{actingUser: AbstractUser, needsPassword: bool}|null
     */
    public function requirement(AbstractUser $user): ?array
    {
        $actingUser = $this->stepUp->actingUser();
        if (null === $actingUser) {
            return null;
        }
        $original = $this->originalData($user);
        $newEmailAddress = $user->getNewEmailAddress();
        $isNewEmailAddress = null !== $newEmailAddress && '' !== $newEmailAddress && $newEmailAddress !== ($original['newEmailAddress'] ?? null);
        $isOwnAccountChange = (string) $actingUser->getId() === (string) $user->getId()
            && ((null !== $user->getPlainPassword() && '' !== $user->getPlainPassword()) || ($actingUser->isTwoFactorEnabled() && \array_key_exists('emailAddress', $original) && $original['emailAddress'] !== $user->getEmailAddress()));
        if (!$isNewEmailAddress && !$isOwnAccountChange) {
            return null;
        }

        return ['actingUser' => $actingUser, 'needsPassword' => !$isNewEmailAddress];
    }

    public function missing(AbstractUser $actingUser, #[\SensitiveParameter] mixed $factor, mixed $root, string $propertyPath): ?ConstraintViolation
    {
        $methods = $this->stepUp->missingFactor($actingUser, $factor);

        return null === $methods ? null : self::violation($methods, false, $root, $propertyPath, $factor);
    }

    public function spend(AbstractUser $user): ?ConstraintViolation
    {
        $requirement = $this->requirement($user);
        if (null === $requirement) {
            return null;
        }
        $refusal = $this->stepUp->refusal($requirement['actingUser'], $user->getTwoFactorCode());

        return null === $refusal ? null : self::violation($refusal['methods'], $refusal['wasSent'], $user, ProblemResponses::CODE_PROPERTY, null);
    }

    /**
     * @param list<string> $methods
     */
    private static function violation(array $methods, bool $wasSent, mixed $root, string $propertyPath, #[\SensitiveParameter] mixed $invalidValue): ConstraintViolation
    {
        $message = ProblemResponses::codeMessage($methods, $wasSent);

        return new ConstraintViolation($message, $message, ['hint' => implode(',', $methods)], $root, $propertyPath, $invalidValue, null, ProblemResponses::CODE_REQUIRED, new AccountChangeStepUp(payload: [ProblemResponses::METHODS_PAYLOAD => $methods]));
    }

    /**
     * @return array<string, mixed>
     */
    private function originalData(AbstractUser $user): array
    {
        $manager = $this->registry->getManagerForClass($user::class);

        return $manager instanceof EntityManagerInterface ? $manager->getUnitOfWork()->getOriginalEntityData($user) : [];
    }
}
