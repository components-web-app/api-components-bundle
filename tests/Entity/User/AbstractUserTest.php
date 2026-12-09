<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Tests\Entity\User;

use PHPUnit\Framework\TestCase;
use Ramsey\Uuid\Uuid;
use Silverback\ApiComponentsBundle\Entity\User\AbstractUser;
use Silverback\ApiComponentsBundle\Tests\Functional\TestBundle\Entity\User;
use Symfony\Component\Security\Core\Exception\UserNotFoundException;

class AbstractUserTest extends TestCase
{
    public function test_a_user_is_made_from_a_complete_token_payload(): void
    {
        $id = Uuid::uuid4();

        $user = User::createFromPayload('alice', ['id' => (string) $id, 'emailAddress' => 'alice@example.com', 'emailAddressVerified' => true, 'roles' => ['ROLE_X'], 'newEmailAddress' => 'new@example.com']);

        self::assertInstanceOf(User::class, $user);
        self::assertSame(['alice', 'alice@example.com', true, ['ROLE_X'], 'new@example.com', (string) $id], [$user->getUsername(), $user->getEmailAddress(), $user->isEmailAddressVerified(), $user->getRoles(), $user->getNewEmailAddress(), (string) $user->getId()]);
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function incompletePayloads(): iterable
    {
        $payload = ['id' => '0a5c2f2e-7f39-4a8f-9d36-1d8a2b6e2c11', 'emailAddress' => 'alice@example.com', 'emailAddressVerified' => true, 'roles' => ['ROLE_X'], 'newEmailAddress' => null];
        yield 'none, as a switch to another user asks' => [[]];
        foreach (['id', 'emailAddress', 'emailAddressVerified', 'roles', 'newEmailAddress'] as $key) {
            $missing = $payload;
            unset($missing[$key]);
            yield 'no ' . $key => [$missing];
        }
    }

    /**
     * @param array<string, mixed> $payload
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('incompletePayloads')]
    public function test_a_payload_without_every_claim_is_a_user_not_found_so_another_provider_can_look(array $payload): void
    {
        $this->expectException(UserNotFoundException::class);
        $this->expectExceptionMessage('alice');

        User::createFromPayload('alice', $payload);
    }

    public function test_construct(): void
    {
        $user = new class('username', 'email@address.com', true, ['ROLE_ADMIN'], 'password', false) extends AbstractUser {
        };
        $this->assertEquals('username', $user->getUsername());
        $this->assertEquals('email@address.com', $user->getEmailAddress());
        $this->assertTrue($user->isEmailAddressVerified());
        $this->assertEquals(['ROLE_ADMIN'], $user->getRoles());
        $this->assertEquals('password', $user->getPassword());
        $this->assertFalse($user->isEnabled());

        $user = new class extends AbstractUser {
        };
        $this->assertEquals('', $user->getUsername());
        $this->assertEquals('', $user->getEmailAddress());
        $this->assertFalse($user->isEmailAddressVerified());
        $this->assertEquals(['ROLE_USER'], $user->getRoles());
        $this->assertEquals('', $user->getPassword());
        $this->assertTrue($user->isEnabled());
    }

    public function test_admin_preferences_default_to_null_and_an_empty_object_is_stored_as_null(): void
    {
        $user = new User();
        self::assertNull($user->getAdminPreferences());

        self::assertSame($user, $user->setAdminPreferences(['topBar' => ['pages']]));
        self::assertSame(['topBar' => ['pages']], $user->getAdminPreferences());

        $user->setAdminPreferences([]);
        self::assertNull($user->getAdminPreferences());
    }

    public function test_getters_and_setters(): void
    {
        $user = new class extends AbstractUser {
        };

        $this->assertEquals($user, $user->setUsername('username'));
        $this->assertEquals('username', $user->getUsername());

        $this->assertEquals($user, $user->setEmailAddress('email'));
        $this->assertEquals('email', $user->getEmailAddress());

        $this->assertEquals($user, $user->setRoles([]));
        $this->assertEquals([], $user->getRoles());

        $this->assertEquals($user, $user->setEnabled(false));
        $this->assertFalse($user->isEnabled());

        $this->assertEquals($user, $user->setPassword('password123'));
        $this->assertEquals('password123', $user->getPassword());

        $this->assertEquals($user, $user->setPlainPassword('password123'));
        $this->assertEquals('password123', $user->getPlainPassword());

        $this->assertEquals($user, $user->setNewPasswordConfirmationToken('pwtoken'));
        $this->assertEquals('pwtoken', $user->getNewPasswordConfirmationToken());

        $this->assertEquals($user, $user->setPasswordRequestedAt($dateTime = new \DateTime()));
        $this->assertEquals($dateTime, $user->getPasswordRequestedAt());

        $this->assertEquals($user, $user->setPasswordRequestedAt(null));
        $this->assertNull($user->getPasswordRequestedAt());

        $this->assertEquals($user, $user->setOldPassword('old_pw'));
        $this->assertEquals('old_pw', $user->getOldPassword());

        $this->assertEquals($user, $user->setNewEmailAddress('new@email'));
        $this->assertEquals('new@email', $user->getNewEmailAddress());

        $this->assertEquals($user, $user->setNewEmailConfirmationToken('emtoken'));
        $this->assertEquals('emtoken', $user->getNewEmailConfirmationToken());

        $this->assertEquals($user, $user->setEmailAddressVerified(true));
        $this->assertTrue($user->isEmailAddressVerified());

        $this->assertEquals($user, $user->setEmailAddressVerified(true));
        $this->assertTrue($user->isEmailAddressVerified());

        $user->setPlainPassword('plain_password');
        $user->eraseCredentials();
        $this->assertNull($user->getPlainPassword());
    }

    public function test_is_password_request_limit_reached(): void
    {
        $user = new class extends AbstractUser {
        };
        $dateTime = new \DateTime();
        $user->setPasswordRequestedAt($dateTime);
        $this->assertFalse($user->isPasswordRequestLimitReached(0));

        $dateTime->modify('-1 seconds');
        $user->setPasswordRequestedAt($dateTime);

        $this->assertTrue($user->isPasswordRequestLimitReached(2));
        $this->assertFalse($user->isPasswordRequestLimitReached(1));
    }

    public function test_user_serialization(): void
    {
        $user = new class('username', 'email@address', true, ['ROLE_USER']) extends AbstractUser {
        };
        $user->setPassword('password_encoded');
        $original = [
            '253e0f90-8842-4731-91dd-0191816e6a28',
            'username',
            'email@address',
            'password_encoded',
            true,
            ['ROLE_USER'],
        ];
        $serialized = serialize($original);
        $this->assertEquals($user, $user->unserialize($serialized));
        $this->assertEquals($serialized, $user->serialize());

        $user->unserialize(
            serialize(
                [
                    $newId = '253e0f90-8842-4731-91dd-0191816e6a28',
                    'new_user',
                    'new@email',
                    'new_pass',
                    false,
                    ['ROLE_ADMIN'],
                ]
            )
        );

        $this->assertEquals(Uuid::fromString($newId), $user->getId());
        $this->assertEquals('new_user', $user->getUsername());
        $this->assertEquals('new@email', $user->getEmailAddress());
        $this->assertEquals('new_pass', $user->getPassword());
        $this->assertFalse($user->isEnabled());
        $this->assertEquals(['ROLE_ADMIN'], $user->getRoles());
    }

    public function test_set_roles_re_indexes_non_sequential_array(): void
    {
        $user = new class extends AbstractUser {
        };
        $user->setRoles(['a' => 'ROLE_ADMIN', 'b' => 'ROLE_USER']);
        $this->assertSame([0 => 'ROLE_ADMIN', 1 => 'ROLE_USER'], $user->getRoles());
    }

    public function test_set_plain_password_updates_password_updated_at_only_for_non_null(): void
    {
        $user = new class extends AbstractUser {
            public function getPasswordUpdatedAt(): ?\DateTime
            {
                return $this->passwordUpdatedAt;
            }
        };
        $user->setPlainPassword('new_password');
        $this->assertNotNull($user->getPasswordUpdatedAt());

        $user2 = new class extends AbstractUser {
            public function getPasswordUpdatedAt(): ?\DateTime
            {
                return $this->passwordUpdatedAt;
            }
        };
        $user2->setPlainPassword(null);
        $this->assertNull($user2->getPasswordUpdatedAt());
    }

    public function test_password_request_limit_not_reached_when_no_request_at(): void
    {
        $user = new class extends AbstractUser {
        };
        $this->assertFalse($user->isPasswordRequestLimitReached(0));
        $this->assertFalse($user->isPasswordRequestLimitReached(100));
    }

    public function test_unserialize_object_throws_exception(): void
    {
        $user = new class extends AbstractUser {
        };
        $original = [
            '253e0f90-8842-4731-91dd-0191816e6a28',
            'new_user',
            'new@email',
            'new_pass',
            false,
            [new User()],
        ];
        $serialized = serialize($original);
        $this->assertEquals($user, $user->unserialize($serialized));
        $this->assertInstanceOf(\__PHP_Incomplete_Class::class, $user->getRoles()[0]);

        $this->assertEquals($user->getId(), (string) $user);
    }

    public function test_set_email_address_updates_email_last_updated_at_when_non_null(): void
    {
        $user = new class extends AbstractUser {
            public function getEmailLastUpdatedAt(): ?\DateTime
            {
                return $this->emailLastUpdatedAt;
            }
        };

        $before = new \DateTime();
        $user->setEmailAddress('test@example.com');
        $after = new \DateTime();

        $updatedAt = $user->getEmailLastUpdatedAt();
        $this->assertNotNull($updatedAt);
        $this->assertGreaterThanOrEqual($before, $updatedAt);
        $this->assertLessThanOrEqual($after, $updatedAt);
    }

    public function test_set_email_address_does_not_update_email_last_updated_at_when_null(): void
    {
        $user = new class extends AbstractUser {
            public function getEmailLastUpdatedAt(): ?\DateTime
            {
                return $this->emailLastUpdatedAt;
            }
        };

        $user->setEmailAddress(null);

        $this->assertNull($user->getEmailLastUpdatedAt());
    }

    public function test_set_email_address_updates_timestamp_only_for_truthy_value(): void
    {
        $user = new class extends AbstractUser {
            public function getEmailLastUpdatedAt(): ?\DateTime
            {
                return $this->emailLastUpdatedAt;
            }
        };

        $user->setEmailAddress('user@example.com');
        $this->assertNotNull($user->getEmailLastUpdatedAt());
        $firstTimestamp = $user->getEmailLastUpdatedAt();

        $user->setEmailAddress(null);
        $this->assertSame($firstTimestamp, $user->getEmailLastUpdatedAt());
    }
}
