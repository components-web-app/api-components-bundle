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
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Silverback\ApiComponentsBundle\Entity\TwoFactor\TwoFactorPasskey;
use Silverback\ApiComponentsBundle\Entity\TwoFactor\TwoFactorRecoveryCode;
use Silverback\ApiComponentsBundle\Helper\TwoFactor\Passkeys;
use Silverback\ApiComponentsBundle\Helper\TwoFactor\SecretBox;
use Silverback\ApiComponentsBundle\Helper\TwoFactor\SignedTokens;
use Silverback\ApiComponentsBundle\Helper\TwoFactor\TwoFactorStore;
use Silverback\ApiComponentsBundle\Repository\TwoFactor\TwoFactorPasskeyRepository;
use Silverback\ApiComponentsBundle\Repository\TwoFactor\TwoFactorRecoveryCodeRepository;
use Silverback\ApiComponentsBundle\Tests\Functional\TestBundle\Entity\User;
use Silverback\ApiComponentsBundle\Tests\Security\AttemptCounterDatabase;
use Symfony\Component\Clock\MockClock;

#[CoversClass(Passkeys::class)]
#[CoversClass(TwoFactorPasskeyRepository::class)]
#[CoversClass(TwoFactorRecoveryCodeRepository::class)]
final class PasskeysTest extends TestCase
{
    use TwoFactorDatabaseTrait;

    private const string RP_ID = 'example.com';
    private const string FRONT_END = 'https://app.example.com';
    private const string BINDING = 'challenge:abc';

    private EntityManager $entityManager;
    private MockClock $clock;
    private TwoFactorStore $store;
    private User $user;

    protected function setUp(): void
    {
        $this->entityManager = self::entityManager(['driver' => 'pdo_sqlite', 'memory' => true]);
        (new SchemaTool($this->entityManager))->createSchema(array_map($this->entityManager->getClassMetadata(...), [User::class, TwoFactorRecoveryCode::class, TwoFactorPasskey::class]));
        $this->clock = new MockClock('2026-12-09 12:00:00');
        $this->store = new TwoFactorStore($this->entityManager, new TwoFactorRecoveryCodeRepository(AttemptCounterDatabase::registry($this->entityManager)), new TwoFactorPasskeyRepository(AttemptCounterDatabase::registry($this->entityManager)), new SecretBox('secret'), $this->clock, 'secret');
        $this->user = $this->persistUser();
    }

    public function test_passkeys_are_off_until_the_rp_id_and_an_origin_are_configured(): void
    {
        self::assertTrue($this->passkeys()->isEnabled());
        self::assertFalse($this->passkeys(rpId: null)->isEnabled());
        self::assertFalse($this->passkeys(origins: [])->isEnabled());
        self::assertNull($this->passkeys(origins: [])->register($this->user, [], self::BINDING, 'Laptop'));
        self::assertFalse($this->passkeys(origins: [])->verifyAssertion($this->user, [], self::BINDING));
    }

    public function test_passkeys_default_to_the_email_link_default_origin_and_its_host(): void
    {
        $passkeys = $this->passkeys(rpId: null, origins: [], defaultOrigin: 'https://www.example.com/');
        $options = $passkeys->creationOptions($this->user, self::BINDING);
        $authenticator = new SoftwareAuthenticator();

        self::assertTrue($passkeys->isEnabled());
        self::assertSame('www.example.com', $options['rp']['id']);
        self::assertNull($passkeys->register($this->user, $authenticator->register($options, self::FRONT_END), self::BINDING, 'Laptop'));
        self::assertNotNull($passkeys->register($this->user, $authenticator->register($options, 'https://www.example.com'), self::BINDING, 'Laptop'));
        self::assertSame('www.example.com', $passkeys->requestOptions($this->user, self::BINDING)['rpId']);
    }

    public function test_a_configured_rp_id_or_origin_replaces_only_its_own_default(): void
    {
        $origins = $this->passkeys(rpId: self::RP_ID, origins: [], defaultOrigin: 'https://www.example.com');
        $options = $origins->creationOptions($this->user, self::BINDING);
        self::assertSame(self::RP_ID, $options['rp']['id']);
        self::assertNotNull($origins->register($this->user, (new SoftwareAuthenticator())->register($options, 'https://www.example.com'), self::BINDING, 'Laptop'));

        $rpId = $this->passkeys(rpId: null, defaultOrigin: 'https://www.example.com');
        $options = $rpId->creationOptions($this->user, self::BINDING);
        self::assertSame('www.example.com', $options['rp']['id']);
        self::assertNotNull($rpId->register($this->user, (new SoftwareAuthenticator())->register($options, self::FRONT_END), self::BINDING, 'Phone'));
    }

    #[DataProvider('unusableDefaultOrigins')]
    public function test_passkeys_stay_off_without_a_usable_default_origin(?string $defaultOrigin): void
    {
        self::assertFalse($this->passkeys(rpId: null, origins: [], defaultOrigin: $defaultOrigin)->isEnabled());
        self::assertFalse($this->passkeys(rpId: null, defaultOrigin: $defaultOrigin)->isEnabled());
        self::assertFalse($this->passkeys(origins: [], defaultOrigin: $defaultOrigin)->isEnabled());
    }

    public static function unusableDefaultOrigins(): iterable
    {
        yield 'none' => [null];
        yield 'empty' => [''];
        yield 'not an origin' => ['not an origin'];
        yield 'an origin with a path' => ['https://www.example.com/path'];
    }

    public function test_a_passkey_registered_from_an_allowed_front_end_origin_signs_in(): void
    {
        $authenticator = new SoftwareAuthenticator();
        $passkey = $this->register($authenticator);

        self::assertSame('Laptop', $passkey->name);
        self::assertSame((string) $this->user->getId(), $passkey->userHandle);
        self::assertTrue($this->assertWith($authenticator));
    }

    public function test_the_creation_options_name_the_relying_party_and_the_user(): void
    {
        $options = $this->passkeys()->creationOptions($this->user, self::BINDING);

        self::assertSame(['id' => self::RP_ID, 'name' => 'New Website'], $options['rp']);
        self::assertSame('user', $options['user']['name']);
        self::assertSame([-7, -257], array_column($options['pubKeyCredParams'], 'alg'));
        self::assertSame('none', $options['attestation']);
    }

    public function test_an_origin_outside_the_list_is_refused_even_the_api_host(): void
    {
        $authenticator = new SoftwareAuthenticator();
        $this->register($authenticator);

        self::assertFalse($this->assertWith($authenticator, origin: 'https://example.com'));
        self::assertFalse($this->assertWith($authenticator, origin: 'https://evil.example'));
        self::assertNull($this->passkeys()->register($this->user, (new SoftwareAuthenticator())->register($this->passkeys()->creationOptions($this->user, self::BINDING), 'https://evil.example'), self::BINDING, 'Other'));
    }

    public function test_an_assertion_for_another_relying_party_is_refused(): void
    {
        $authenticator = new SoftwareAuthenticator();
        $this->register($authenticator);

        self::assertFalse($this->assertWith($authenticator, rpId: 'evil.example'));
    }

    public function test_the_sign_count_must_increase(): void
    {
        $authenticator = new SoftwareAuthenticator();
        $this->register($authenticator);
        self::assertTrue($this->assertWith($authenticator, signCount: 5));
        $this->clock->modify('+1 second');

        self::assertFalse($this->assertWith($authenticator, signCount: 5));
        self::assertFalse($this->assertWith($authenticator, signCount: 4));
        self::assertTrue($this->assertWith($authenticator, signCount: 6));
    }

    public function test_a_passkey_that_never_counts_is_accepted(): void
    {
        $authenticator = new SoftwareAuthenticator();
        $this->register($authenticator);

        self::assertTrue($this->assertWith($authenticator, signCount: 0));
        $this->clock->modify('+1 second');
        self::assertTrue($this->assertWith($authenticator, signCount: 0));
    }

    public function test_the_user_handle_must_be_the_users(): void
    {
        $authenticator = new SoftwareAuthenticator();
        $this->register($authenticator);

        self::assertFalse($this->assertWith($authenticator, userHandle: (string) $this->persistUser('other')->getId()));
    }

    public function test_the_options_are_bound_to_the_challenge_and_the_user_and_used_once(): void
    {
        $authenticator = new SoftwareAuthenticator();
        $this->register($authenticator);
        $passkeys = $this->passkeys();
        $options = $passkeys->requestOptions($this->user, self::BINDING);
        $credential = $authenticator->assert($options, self::FRONT_END, (string) $this->user->getId());

        self::assertFalse($passkeys->verifyAssertion($this->user, $credential, 'challenge:another'));
        self::assertFalse($passkeys->verifyAssertion($this->persistUser('other'), $credential, self::BINDING));
        self::assertTrue($passkeys->verifyAssertion($this->user, $credential, self::BINDING));
        self::assertFalse($passkeys->verifyAssertion($this->user, $authenticator->assert($options, self::FRONT_END, (string) $this->user->getId()), self::BINDING));
    }

    public function test_options_expire_after_five_minutes(): void
    {
        $authenticator = new SoftwareAuthenticator();
        $this->register($authenticator);
        $options = $this->passkeys()->requestOptions($this->user, self::BINDING);

        $this->clock->modify('+300 seconds');

        self::assertFalse($this->passkeys()->verifyAssertion($this->user, $authenticator->assert($options, self::FRONT_END, (string) $this->user->getId()), self::BINDING));
    }

    public function test_a_credential_that_is_not_a_passkey_of_the_user_is_refused(): void
    {
        $this->register(new SoftwareAuthenticator());
        $stranger = new SoftwareAuthenticator();

        self::assertFalse($this->assertWith($stranger));
        self::assertFalse($this->passkeys()->verifyAssertion($this->user, ['type' => 'public-key'], self::BINDING));
        self::assertFalse($this->passkeys()->verifyAssertion($this->user, 'not a credential', self::BINDING));
    }

    public function test_one_credential_is_registered_once(): void
    {
        $authenticator = new SoftwareAuthenticator();
        $this->register($authenticator);

        self::assertNull($this->passkeys()->register($this->user, $authenticator->register($this->passkeys()->creationOptions($this->user, self::BINDING), self::FRONT_END), self::BINDING, 'Again'));
    }

    private function register(SoftwareAuthenticator $authenticator): TwoFactorPasskey
    {
        $passkeys = $this->passkeys();
        $passkey = $passkeys->register($this->user, $authenticator->register($passkeys->creationOptions($this->user, self::BINDING), self::FRONT_END), self::BINDING, 'Laptop');
        self::assertNotNull($passkey);

        return $passkey;
    }

    private function assertWith(SoftwareAuthenticator $authenticator, string $origin = self::FRONT_END, ?string $rpId = null, ?int $signCount = null, ?string $userHandle = null): bool
    {
        $passkeys = $this->passkeys();
        $options = $passkeys->requestOptions($this->user, self::BINDING);

        return $passkeys->verifyAssertion($this->user, $authenticator->assert($options, $origin, $userHandle ?? (string) $this->user->getId(), $rpId, $signCount), self::BINDING);
    }

    /**
     * @param list<string> $origins
     */
    private function passkeys(?string $rpId = self::RP_ID, array $origins = [self::FRONT_END], ?string $defaultOrigin = null): Passkeys
    {
        return new Passkeys($rpId, 'New Website', $origins, new SignedTokens('secret', $this->clock), $this->store, $this->clock, $defaultOrigin);
    }
}
