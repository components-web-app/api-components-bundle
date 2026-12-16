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

use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\GetCollection;
use ApiPlatform\State\ProviderInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Silverback\ApiComponentsBundle\DataProvider\StateProvider\TwoFactorMethodsStateProvider;
use Silverback\ApiComponentsBundle\Entity\Core\Page;
use Silverback\ApiComponentsBundle\Entity\TwoFactor\TwoFactorRecoveryCode;
use Silverback\ApiComponentsBundle\Helper\TwoFactor\Passkeys;
use Silverback\ApiComponentsBundle\Helper\TwoFactor\TwoFactorMethods;
use Silverback\ApiComponentsBundle\Repository\TwoFactor\TwoFactorPasskeyRepository;
use Silverback\ApiComponentsBundle\Repository\TwoFactor\TwoFactorRecoveryCodeRepository;
use Silverback\ApiComponentsBundle\Tests\Functional\TestBundle\Entity\User;
use Silverback\ApiComponentsBundle\Tests\Security\AttemptCounterDatabase;

#[CoversClass(TwoFactorMethods::class)]
#[CoversClass(TwoFactorPasskeyRepository::class)]
#[CoversClass(TwoFactorRecoveryCodeRepository::class)]
#[CoversClass(TwoFactorMethodsStateProvider::class)]
final class TwoFactorMethodsTest extends TestCase
{
    use TwoFactorHarnessTrait;

    protected function setUp(): void
    {
        $this->setUpTwoFactor();
    }

    public function test_a_prefetch_answers_every_user_of_a_page_from_two_queries(): void
    {
        [$withCodes] = $this->enrolledUser('codes');
        [$withPasskey] = $this->enrolledUser('passkey');
        $this->addPasskey($withPasskey);
        $this->deleteRecoveryCodes($withPasskey);
        $plain = $this->persistUser('plain');
        $methods = $this->methods();

        $methods->prefetch([$withCodes, $withPasskey, $plain, 'not a user']);
        $this->deleteRecoveryCodes($withCodes);

        self::assertSame(['totp', 'recovery'], $methods->of($withCodes));
        self::assertSame(['totp', 'passkey'], $methods->of($withPasskey));
        self::assertSame([], $methods->of($plain));
        $methods->reset();
        self::assertSame(['totp'], $methods->of($withCodes));
    }

    public function test_an_authenticator_app_is_listed_only_once_confirmed(): void
    {
        $passkeyOnly = $this->persistUser('passkey')->setTwoFactorEnabled(true);
        $this->addPasskey($passkeyOnly);
        $this->store->replaceRecoveryCodes($passkeyOnly);
        $pending = $this->persistUser('pending')->setTwoFactorEnabled(true);
        $this->store->startEnrolment($pending);
        $this->store->replaceRecoveryCodes($pending);
        $methods = $this->methods();

        $methods->prefetch([$passkeyOnly, $pending]);

        self::assertSame(['passkey', 'recovery'], $methods->of($passkeyOnly));
        self::assertSame(['recovery'], $methods->of($pending));
        self::assertSame(['passkey', 'recovery'], $this->store->methods($passkeyOnly, true));
        self::assertSame(['recovery'], $this->store->methods($pending, true));
    }

    public function test_a_user_already_prefetched_is_not_looked_up_again(): void
    {
        [$user] = $this->enrolledUser();
        $methods = $this->methods();
        $methods->prefetch([$user]);
        $this->deleteRecoveryCodes($user);

        $methods->prefetch([$user]);

        self::assertSame(['totp', 'recovery'], $methods->of($user));
    }

    public function test_passkeys_are_left_out_when_passkeys_are_off(): void
    {
        [$user] = $this->enrolledUser();
        $this->addPasskey($user);
        $methods = new TwoFactorMethods(new TwoFactorPasskeyRepository(AttemptCounterDatabase::registry($this->entityManager)), new TwoFactorRecoveryCodeRepository(AttemptCounterDatabase::registry($this->entityManager)), $this->store, new Passkeys(null, 'New Website', [], $this->tokens, $this->store, $this->clock));

        $methods->prefetch([$user]);

        self::assertSame(['totp', 'recovery'], $methods->of($user));
    }

    public function test_without_a_prefetch_each_user_is_looked_up(): void
    {
        [$user] = $this->enrolledUser();

        self::assertSame(['totp', 'recovery'], $this->methods()->of($user));
    }

    public function test_only_a_user_collection_is_prefetched(): void
    {
        [$user] = $this->enrolledUser();
        $inner = $this->createStub(ProviderInterface::class);
        $inner->method('provide')->willReturn([$user]);

        foreach ([[new Get(class: User::class), true], [new GetCollection(class: Page::class), true], [new GetCollection(class: User::class), false]] as [$operation, $isLookedUp]) {
            $methods = $this->methods();
            self::assertSame([$user], (new TwoFactorMethodsStateProvider($inner, $methods))->provide($operation));
            $this->deleteRecoveryCodes($user);
            self::assertSame($isLookedUp ? ['totp'] : ['totp', 'recovery'], $methods->of($user));
            $this->store->replaceRecoveryCodes($user);
        }
    }

    private function methods(): TwoFactorMethods
    {
        return new TwoFactorMethods(new TwoFactorPasskeyRepository(AttemptCounterDatabase::registry($this->entityManager)), new TwoFactorRecoveryCodeRepository(AttemptCounterDatabase::registry($this->entityManager)), $this->store, $this->passkeys);
    }

    private function deleteRecoveryCodes(User $user): void
    {
        $this->entityManager->createQuery(\sprintf('DELETE FROM %s e WHERE e.user = :user', TwoFactorRecoveryCode::class))->setParameter('user', $user->getId(), 'uuid')->execute();
    }

    private function addPasskey(User $user): void
    {
        $options = $this->passkeys->creationOptions($user, 'session:s');
        $passkey = $this->passkeys->register($user, (new SoftwareAuthenticator())->register($options, self::FRONT_END), 'session:s', 'Laptop');
        self::assertNotNull($passkey);
    }
}
