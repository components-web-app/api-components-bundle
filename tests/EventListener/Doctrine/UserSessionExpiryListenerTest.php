<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Tests\EventListener\Doctrine;

use Doctrine\ORM\Events;
use PHPUnit\Framework\TestCase;
use Silverback\ApiComponentsBundle\EventListener\Doctrine\UserSessionExpiryListener;
use Silverback\ApiComponentsBundle\Security\JWTManager;
use Silverback\ApiComponentsBundle\Tests\Functional\TestBundle\Entity\User;
use Silverback\ApiComponentsBundle\Tests\Security\Session\SessionDatabaseTrait;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;

final class UserSessionExpiryListenerTest extends TestCase
{
    use SessionDatabaseTrait;

    private User $user;

    protected function setUp(): void
    {
        $this->setUpSessionDatabase();
        $this->user = $this->persistUser('editor');
        $this->persistRefreshToken($this->user, 'own');
        $this->persistRefreshToken($this->user, 'other');
        $this->entityManager->getEventManager()->addEventListener(Events::postUpdate, new UserSessionExpiryListener($this->storage, $this->tokenStorage));
    }

    public function test_changing_your_own_password_keeps_the_session_that_changed_it(): void
    {
        $this->signInAs($this->user, 'own');

        $this->user->setPassword(bin2hex(random_bytes(8)));
        $this->entityManager->flush();

        self::assertSame(['other' => true, 'own' => false], $this->expiredSessions());
    }

    public function test_a_password_changed_by_someone_else_ends_every_session(): void
    {
        $this->signInAs($this->persistUser('admin'), 'own');

        $this->user->setPassword(bin2hex(random_bytes(8)));
        $this->entityManager->flush();

        self::assertSame(['other' => true, 'own' => true], $this->expiredSessions());
    }

    public function test_a_password_changed_with_no_session_in_the_token_ends_every_session(): void
    {
        $this->tokenStorage->setToken(new UsernamePasswordToken($this->user, 'main'));

        $this->user->setPassword(bin2hex(random_bytes(8)));
        $this->entityManager->flush();

        self::assertSame(['other' => true, 'own' => true], $this->expiredSessions());
    }

    public function test_a_password_changed_with_no_one_signed_in_ends_every_session(): void
    {
        $this->user->setPassword(bin2hex(random_bytes(8)));
        $this->entityManager->flush();

        self::assertSame(['other' => true, 'own' => true], $this->expiredSessions());
    }

    public function test_a_password_changed_without_a_token_storage_ends_every_session(): void
    {
        $events = $this->entityManager->getEventManager();
        foreach ($events->getListeners(Events::postUpdate) as $listener) {
            $events->removeEventListener(Events::postUpdate, $listener);
        }
        $events->addEventListener(Events::postUpdate, new UserSessionExpiryListener($this->storage));

        $this->user->setPassword(bin2hex(random_bytes(8)));
        $this->entityManager->flush();

        self::assertSame(['other' => true, 'own' => true], $this->expiredSessions());
    }

    public function test_disabling_the_account_ends_every_session_even_your_own(): void
    {
        $this->signInAs($this->user, 'own');

        $this->user->setEnabled(false)->setPassword(bin2hex(random_bytes(8)));
        $this->entityManager->flush();

        self::assertSame(['other' => true, 'own' => true], $this->expiredSessions());
    }

    public function test_enabling_the_account_or_another_change_ends_nothing(): void
    {
        $this->user->setEnabled(false);
        $this->entityManager->flush();
        $this->persistRefreshToken($this->user, 'new');

        $this->user->setEnabled(true)->setIdleTimeoutMinutes(10);
        $this->entityManager->flush();

        self::assertFalse($this->sessions()['new']['expired']);
    }

    private function signInAs(User $user, string $sessionId): void
    {
        $token = new UsernamePasswordToken($user, 'main');
        $token->setAttribute(JWTManager::SESSION_CLAIM, $sessionId);
        $this->tokenStorage->setToken($token);
    }

    /**
     * @return array<string, bool>
     */
    private function expiredSessions(): array
    {
        return array_map(static fn (array $session): bool => $session['expired'], $this->sessions());
    }
}
