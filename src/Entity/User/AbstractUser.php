<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Entity\User;

use ApiPlatform\Metadata\ApiProperty;
use Doctrine\ORM\Mapping as ORM;
use Lexik\Bundle\JWTAuthenticationBundle\Security\User\JWTUserInterface;
use Ramsey\Uuid\Uuid;
use Silverback\ApiComponentsBundle\Annotation as Silverback;
use Silverback\ApiComponentsBundle\Entity\Utility\IdTrait;
use Silverback\ApiComponentsBundle\Entity\Utility\TimestampedTrait;
use Silverback\ApiComponentsBundle\Helper\Session\IdleTimeout;
use Silverback\ApiComponentsBundle\Repository\User\UserRepositoryInterface;
use Silverback\ApiComponentsBundle\Validator\Constraints as AcbAssert;
use Silverback\ApiComponentsBundle\Validator\Constraints\PasswordPolicy;
use Symfony\Bridge\Doctrine\Validator\Constraints\UniqueEntity;
use Symfony\Component\Security\Core\Exception\UserNotFoundException;
use Symfony\Component\Security\Core\User\PasswordAuthenticatedUserInterface;
use Symfony\Component\Security\Core\User\UserInterface as SymfonyUserInterface;
use Symfony\Component\Security\Core\Validator\Constraints\UserPassword;
use Symfony\Component\Serializer\Attribute\Groups;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * @author Daniel West <daniel@silverback.is>
 */
#[ORM\MappedSuperclass(repositoryClass: UserRepositoryInterface::class)]
#[ORM\UniqueConstraint(name: 'user_username', fields: ['username'])]
#[ORM\UniqueConstraint(name: 'user_email_address', fields: ['emailAddress'])]
#[Silverback\Timestamped]
#[UniqueEntity(fields: ['username'], message: 'Sorry, that user already exists in the database.', errorPath: 'username')]
#[UniqueEntity(fields: ['emailAddress'], message: 'Sorry, that email address already exists in the database.', errorPath: 'emailAddress')]
#[AcbAssert\NewEmailAddress(groups: ['User:emailAddress', 'Default'])]
#[AcbAssert\NewEmailAddressRequiresPassword(groups: ['User:emailAddress', 'Default'])]
#[AcbAssert\AssignableRoles]
#[AcbAssert\SsoOnlyRequiresIdentity]
#[AcbAssert\AllowedIdleTimeout]
#[AcbAssert\UniqueUserIdentifiers(groups: ['User:emailAddress', 'Default'])]
abstract class AbstractUser implements SymfonyUserInterface, PasswordAuthenticatedUserInterface, JWTUserInterface
{
    use IdTrait;
    use TimestampedTrait;

    public const string SELF_GROUP = 'User:self';
    private const array PAYLOAD_CLAIMS = ['id', 'emailAddress', 'emailAddressVerified', 'roles', 'newEmailAddress'];

    #[ORM\Column(length: 255)]
    #[Assert\NotBlank(message: 'Please enter a username.', allowNull: false, groups: ['Default'])]
    #[Groups(['User:superAdmin', 'User:output', 'Form:cwa_resource:read'])]
    #[Assert\Length(max: 255)]
    protected ?string $username;

    #[ORM\Column(name: 'email_address', length: 255)]
    #[Assert\NotBlank(message: 'Please enter your email address.', allowNull: false, groups: ['Default'])]
    #[Assert\Email]
    #[Groups(['User:superAdmin', 'User:output', 'Form:cwa_resource:read'])]
    #[Assert\Length(max: 255)]
    protected ?string $emailAddress;

    /** @var list<string> */
    #[ORM\Column(type: 'json')]
    #[Groups(['User:superAdmin', 'User:output', 'Form:cwa_resource:read'])]
    protected array $roles;

    #[ORM\Column(type: 'boolean')]
    #[Groups(['User:superAdmin'])]
    protected bool $enabled;

    #[ORM\Column(length: 255)]
    #[ApiProperty(readable: false, writable: false)]
    protected string $password;

    #[Assert\NotBlank(message: 'Please enter your desired password.', groups: ['User:password:create'])]
    #[PasswordPolicy(groups: ['Default', 'User:password:create'])]
    #[ApiProperty(readable: false)]
    #[Groups(['User:input'])]
    protected ?string $plainPassword = null;

    /**
     * Random string sent to the user email address in order to verify it.
     */
    #[ORM\Column(name: 'new_password_confirmation_token', nullable: true)]
    #[ApiProperty(readable: false, writable: false)]
    protected ?string $newPasswordConfirmationToken = null;

    #[ApiProperty(readable: false, writable: false)]
    public ?string $plainNewPasswordConfirmationToken = null;

    #[ORM\Column(name: 'password_requested_at', type: 'datetime', nullable: true)]
    #[ApiProperty(readable: false, writable: false)]
    protected ?\DateTime $passwordRequestedAt = null;

    #[UserPassword(message: 'You have not entered your current password correctly. Please try again.', groups: ['User:password:change'])]
    #[ApiProperty(readable: false)]
    #[Groups(['User:input'])]
    protected ?string $oldPassword = null;

    #[ORM\Column(name: 'password_updated_at', type: 'datetime', nullable: true)]
    #[ApiProperty(readable: false, writable: false)]
    protected ?\DateTime $passwordUpdatedAt = null;

    #[ORM\Column(name: 'new_email_address', length: 255, nullable: true)]
    #[Assert\NotBlank(allowNull: true, groups: ['User:emailAddress', 'Default'])]
    #[Assert\Email]
    #[Groups(['User:input', 'User:output', 'User:emailAddress', 'Form:cwa_resource:read:role_user'])]
    #[Assert\Length(max: 255, groups: ['User:emailAddress', 'Default'])]
    protected ?string $newEmailAddress = null;

    /**
     * Random string sent to the user's new email address in order to verify it.
     */
    #[ORM\Column(name: 'new_email_verification_token', nullable: true)]
    #[ApiProperty(readable: false, writable: false)]
    protected ?string $newEmailConfirmationToken = null;

    #[ORM\Column(name: 'new_email_address_change_requested_at', type: 'datetime', nullable: true)]
    #[ApiProperty(readable: false, writable: false)]
    #[Groups(['User:output'])]
    protected ?\DateTime $newEmailAddressChangeRequestedAt = null;

    #[ApiProperty(readable: false, writable: false)]
    public ?string $plainNewEmailConfirmationToken = null;

    #[ORM\Column(name: 'email_address_verified', type: 'boolean')]
    #[ApiProperty(readable: true, writable: false)]
    #[Groups(['User:output', 'Form:cwa_resource:read'])]
    protected bool $emailAddressVerified = false;

    /**
     * Random string sent to previous email address when email is changed to permit email restore and password change.
     */
    #[ORM\Column(name: 'email_address_verify_token', length: 255, nullable: true)]
    #[ApiProperty(readable: false, writable: false)]
    protected ?string $emailAddressVerifyToken = null;

    #[ApiProperty(readable: false, writable: false)]
    public ?string $plainEmailAddressVerifyToken = null;

    #[ORM\Column(name: 'email_last_updated_at', type: 'datetime', nullable: true)]
    #[ApiProperty(readable: false, writable: false)]
    protected ?\DateTime $emailLastUpdatedAt = null;

    #[ORM\Column(name: 'email_address_verification_requested_at', type: 'datetime', nullable: true)]
    #[ApiProperty(readable: false, writable: false)]
    protected ?\DateTime $emailAddressVerificationRequestedAt = null;

    #[ORM\Column(name: 'admin_preferences', type: 'json', nullable: true)]
    #[AcbAssert\AdminPreferences]
    #[Groups([self::SELF_GROUP])]
    protected mixed $adminPreferences = null;

    #[ORM\Column(name: 'idle_timeout_minutes', type: 'integer', nullable: true)]
    #[Assert\Range(min: IdleTimeout::MIN_MINUTES, max: IdleTimeout::MAX_MINUTES)]
    #[ApiProperty(readable: false)]
    #[Groups(['User:input'])]
    protected ?int $idleTimeoutMinutes = null;

    #[ORM\Column(name: 'two_factor_enabled', type: 'boolean', options: ['default' => false])]
    #[ApiProperty(readable: false, writable: false)]
    protected bool $twoFactorEnabled = false;

    #[ORM\Column(name: 'two_factor_secret', length: 255, nullable: true)]
    #[ApiProperty(readable: false, writable: false)]
    protected ?string $twoFactorSecret = null;

    #[ORM\Column(name: 'two_factor_last_totp_step', type: 'integer', nullable: true)]
    #[ApiProperty(readable: false, writable: false)]
    protected ?int $twoFactorLastTotpStep = null;

    #[ORM\Column(name: 'two_factor_stamp', type: 'integer', options: ['default' => 0])]
    #[ApiProperty(readable: false, writable: false)]
    protected int $twoFactorStamp = 0;

    #[ORM\Column(name: 'two_factor_setup_skipped_at', type: 'datetime_immutable', nullable: true)]
    #[ApiProperty(readable: false, writable: false)]
    protected ?\DateTimeImmutable $twoFactorSetupSkippedAt = null;

    #[ApiProperty(readable: false)]
    #[Groups(['User:input'])]
    #[AcbAssert\AccountChangeStepUp(groups: ['User:emailAddress', 'Default'])]
    protected mixed $twoFactorCode = null;

    #[ORM\Column(name: 'sso_only', type: 'boolean', options: ['default' => false])]
    #[Groups(['User:superAdmin'])]
    protected bool $ssoOnly = false;

    /**
     * `final` to make `createFromPayload` safe. Could instead make an interface? Or abstract and force child to define constructor?
     */
    public function __construct(string $username = '', string $emailAddress = '', bool $emailAddressVerified = false, array $roles = ['ROLE_USER'], string $password = '', bool $enabled = true)
    {
        $this->username = $username;
        $this->emailAddress = $emailAddress;
        $this->emailAddressVerified = $emailAddressVerified;
        $this->roles = $roles;
        $this->password = $password;
        $this->enabled = $enabled;
    }

    public function getUsername(): string
    {
        return $this->username;
    }

    public function setUsername(string $username): self
    {
        $this->username = $username;

        return $this;
    }

    public function getEmailAddress(): ?string
    {
        return $this->emailAddress;
    }

    public function setEmailAddress(?string $emailAddress): self
    {
        $this->emailAddress = $emailAddress;
        if ($emailAddress) {
            $this->emailLastUpdatedAt = new \DateTime();
        }

        return $this;
    }

    public function getRoles(): array
    {
        return $this->roles;
    }

    public function setRoles(array $roles): self
    {
        $this->roles = array_values($roles);

        return $this;
    }

    public function isEnabled(): bool
    {
        return $this->enabled;
    }

    public function setEnabled(bool $enabled): self
    {
        $this->enabled = $enabled;

        return $this;
    }

    public function getPassword(): ?string
    {
        return $this->password;
    }

    public function setPassword(string $password): self
    {
        $this->password = $password;

        return $this;
    }

    public function getPlainPassword(): ?string
    {
        return $this->plainPassword;
    }

    public function setPlainPassword(?string $plainPassword): self
    {
        $this->plainPassword = $plainPassword;
        if ($plainPassword) {
            $this->passwordUpdatedAt = new \DateTime();
        }

        return $this;
    }

    public function getNewPasswordConfirmationToken(): ?string
    {
        return $this->newPasswordConfirmationToken;
    }

    public function setNewPasswordConfirmationToken(?string $newPasswordConfirmationToken): self
    {
        $this->newPasswordConfirmationToken = $newPasswordConfirmationToken;

        return $this;
    }

    public function getPasswordUpdatedAt(): ?\DateTime
    {
        return $this->passwordUpdatedAt;
    }

    public function getEmailLastUpdatedAt(): ?\DateTime
    {
        return $this->emailLastUpdatedAt;
    }

    public function getPasswordRequestedAt(): ?\DateTime
    {
        return $this->passwordRequestedAt;
    }

    public function setPasswordRequestedAt(?\DateTime $passwordRequestedAt): self
    {
        $this->passwordRequestedAt = $passwordRequestedAt;

        return $this;
    }

    public function getOldPassword(): ?string
    {
        return $this->oldPassword;
    }

    public function setOldPassword(?string $oldPassword): self
    {
        $this->oldPassword = $oldPassword;

        return $this;
    }

    public function getNewEmailAddress(): ?string
    {
        return $this->newEmailAddress;
    }

    public function setNewEmailAddress(?string $newEmailAddress): self
    {
        $this->newEmailAddress = $newEmailAddress;

        return $this;
    }

    public function getNewEmailConfirmationToken(): ?string
    {
        return $this->newEmailConfirmationToken;
    }

    public function setNewEmailConfirmationToken(?string $newEmailConfirmationToken): self
    {
        $this->newEmailConfirmationToken = $newEmailConfirmationToken;

        return $this;
    }

    public function getNewEmailAddressChangeRequestedAt(): ?\DateTime
    {
        return $this->newEmailAddressChangeRequestedAt;
    }

    public function setNewEmailAddressChangeRequestedAt(?\DateTime $newEmailAddressChangeRequestedAt): void
    {
        $this->newEmailAddressChangeRequestedAt = $newEmailAddressChangeRequestedAt;
    }

    public function isEmailAddressVerified(): bool
    {
        return $this->emailAddressVerified;
    }

    public function setEmailAddressVerified(bool $emailAddressVerified): self
    {
        $this->emailAddressVerified = $emailAddressVerified;

        return $this;
    }

    public function getEmailAddressVerifyToken(): ?string
    {
        return $this->emailAddressVerifyToken;
    }

    public function setEmailAddressVerifyToken(?string $emailAddressVerifyToken): void
    {
        $this->emailAddressVerifyToken = $emailAddressVerifyToken;
    }

    public function getEmailAddressVerificationRequestedAt(): ?\DateTime
    {
        return $this->emailAddressVerificationRequestedAt;
    }

    public function setEmailAddressVerificationRequestedAt(?\DateTime $emailAddressVerificationRequestedAt): void
    {
        $this->emailAddressVerificationRequestedAt = $emailAddressVerificationRequestedAt;
    }

    public function getAdminPreferences(): mixed
    {
        return $this->adminPreferences;
    }

    public function setAdminPreferences(mixed $adminPreferences): self
    {
        $this->adminPreferences = [] === $adminPreferences ? null : $adminPreferences;

        return $this;
    }

    public function getIdleTimeoutMinutes(): ?int
    {
        return $this->idleTimeoutMinutes;
    }

    public function setIdleTimeoutMinutes(?int $idleTimeoutMinutes): self
    {
        $this->idleTimeoutMinutes = $idleTimeoutMinutes;

        return $this;
    }

    public function isPasswordRequestLimitReached($ttl): bool
    {
        $lastRequest = $this->getPasswordRequestedAt();

        return $lastRequest instanceof \DateTime
            && $lastRequest->getTimestamp() + $ttl > time();
    }

    public function isNewEmailVerifyRequestLimitReached($ttl): bool
    {
        $lastRequest = $this->getNewEmailAddressChangeRequestedAt();

        return $lastRequest instanceof \DateTime
            && $lastRequest->getTimestamp() + $ttl > time();
    }

    public function isEmailVerifyRequestLimitReached($ttl): bool
    {
        $lastRequest = $this->getEmailAddressVerificationRequestedAt();

        return $lastRequest instanceof \DateTime
            && $lastRequest->getTimestamp() + $ttl > time();
    }

    /** @see \Serializable::serialize() */
    public function serialize(): string
    {
        return serialize(
            [
                (string) $this->id,
                $this->username,
                $this->emailAddress,
                $this->password,
                $this->enabled,
                $this->roles,
            ]
        );
    }

    /**
     * @see \Serializable::unserialize()
     */
    public function unserialize(string $serialized): self
    {
        [
            $id,
            $this->username,
            $this->emailAddress,
            $this->password,
            $this->enabled,
            $this->roles,
        ] = unserialize($serialized, ['allowed_classes' => false]);
        $this->id = Uuid::fromString($id);

        return $this;
    }

    /**
     * Not needed - we use bcrypt.
     */
    #[ApiProperty(readable: false, writable: false)]
    public function getSalt(): ?string
    {
        return null;
    }

    /**
     * Remove sensitive data - e.g. plain passwords etc.
     */
    public function eraseCredentials(): void
    {
        $this->plainPassword = null;
        $this->twoFactorCode = null;
    }

    public function __toString()
    {
        return (string) $this->id;
    }

    public static function createFromPayload($username, array $payload): JWTUserInterface
    {
        if ([] !== array_diff(self::PAYLOAD_CLAIMS, array_keys($payload))) {
            $exception = new UserNotFoundException(\sprintf('The token payload for "%s" does not describe a user.', $username));
            $exception->setUserIdentifier((string) $username);

            throw $exception;
        }
        $newUser = new static(
            $username,
            $payload['emailAddress'],
            $payload['emailAddressVerified'],
            $payload['roles']
        );

        $newUser->setNewEmailAddress($payload['newEmailAddress']);

        $reflection = new \ReflectionClass(static::class);
        $idProperty = $reflection->getProperty('id');
        $idProperty->setValue($newUser, Uuid::fromString($payload['id']));

        return $newUser;
    }

    public function getUserIdentifier(): string
    {
        return $this->getUsername();
    }

    public function isTwoFactorEnabled(): bool
    {
        return $this->twoFactorEnabled;
    }

    public function setTwoFactorEnabled(bool $twoFactorEnabled): self
    {
        $this->twoFactorEnabled = $twoFactorEnabled;

        return $this;
    }

    public function getTwoFactorSecret(): ?string
    {
        return $this->twoFactorSecret;
    }

    public function setTwoFactorSecret(?string $twoFactorSecret): self
    {
        $this->twoFactorSecret = $twoFactorSecret;

        return $this;
    }

    public function getTwoFactorLastTotpStep(): ?int
    {
        return $this->twoFactorLastTotpStep;
    }

    public function setTwoFactorLastTotpStep(?int $twoFactorLastTotpStep): self
    {
        $this->twoFactorLastTotpStep = $twoFactorLastTotpStep;

        return $this;
    }

    public function getTwoFactorStamp(): int
    {
        return $this->twoFactorStamp;
    }

    public function bumpTwoFactorStamp(): self
    {
        $this->twoFactorStamp = $this->twoFactorStamp >= 2147483647 ? 1 : $this->twoFactorStamp + 1;

        return $this;
    }

    public function getTwoFactorSetupSkippedAt(): ?\DateTimeImmutable
    {
        return null === $this->twoFactorSetupSkippedAt ? null : new \DateTimeImmutable($this->twoFactorSetupSkippedAt->format('Y-m-d H:i:s'), new \DateTimeZone('UTC'));
    }

    public function setTwoFactorSetupSkippedAt(?\DateTimeImmutable $twoFactorSetupSkippedAt): self
    {
        $this->twoFactorSetupSkippedAt = $twoFactorSetupSkippedAt?->setTimezone(new \DateTimeZone('UTC'));

        return $this;
    }

    public function isSsoOnly(): bool
    {
        return $this->ssoOnly;
    }

    public function setSsoOnly(bool $ssoOnly): self
    {
        $this->ssoOnly = $ssoOnly;

        return $this;
    }

    public function getTwoFactorCode(): mixed
    {
        return $this->twoFactorCode;
    }

    public function setTwoFactorCode(mixed $twoFactorCode): self
    {
        $this->twoFactorCode = $twoFactorCode;

        return $this;
    }
}
