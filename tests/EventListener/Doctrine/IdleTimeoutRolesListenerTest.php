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
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Silverback\ApiComponentsBundle\EventListener\Doctrine\IdleTimeoutRolesListener;
use Silverback\ApiComponentsBundle\Security\AdminRoles;
use Silverback\ApiComponentsBundle\Security\Session\IdleTimeout;
use Silverback\ApiComponentsBundle\Tests\Functional\TestBundle\Entity\User;
use Silverback\ApiComponentsBundle\Tests\Security\Session\SessionDatabaseTrait;
use Symfony\Component\Security\Core\Role\RoleHierarchy;

final class IdleTimeoutRolesListenerTest extends TestCase
{
    use SessionDatabaseTrait;

    protected function setUp(): void
    {
        $this->setUpSessionDatabase();
        $this->entityManager->getEventManager()->addEventListener(Events::onFlush, new IdleTimeoutRolesListener(new IdleTimeout(new RoleHierarchy(AdminRoles::HIERARCHY))));
    }

    /**
     * @return iterable<string, array{list<string>, list<string>, ?int}>
     */
    public static function roleChanges(): iterable
    {
        yield 'a plain user made a content admin' => [['ROLE_USER'], ['ROLE_CMS_ADMIN'], null];
        yield 'a content admin made a plain user' => [['ROLE_CMS_ADMIN'], ['ROLE_USER'], null];
        yield 'a content admin made an admin' => [['ROLE_CMS_ADMIN'], ['ROLE_ADMIN'], 1440];
        yield 'a plain user given another role with no default' => [['ROLE_USER'], ['ROLE_USER', 'ROLE_EDITOR'], 1440];
    }

    /**
     * @param list<string> $before
     * @param list<string> $after
     */
    #[DataProvider('roleChanges')]
    public function test_a_stored_limit_is_cleared_when_the_default_that_applies_changes(array $before, array $after, ?int $expected): void
    {
        $user = $this->persistUser('editor', $before);
        $user->setIdleTimeoutMinutes(1440);
        $this->entityManager->flush();

        $user->setRoles($after);
        $this->entityManager->flush();

        self::assertSame($expected, $this->storedLimitOf($user));
    }

    public function test_a_limit_set_by_the_same_write_is_kept(): void
    {
        $user = $this->persistUser('editor');
        $user->setIdleTimeoutMinutes(1440);
        $this->entityManager->flush();

        $user->setRoles(['ROLE_CMS_ADMIN'])->setIdleTimeoutMinutes(60);
        $this->entityManager->flush();

        self::assertSame(60, $this->storedLimitOf($user));
    }

    public function test_a_user_with_no_stored_limit_is_left_alone(): void
    {
        $user = $this->persistUser('editor');

        $user->setRoles(['ROLE_CMS_ADMIN']);
        $this->entityManager->flush();

        self::assertNull($this->storedLimitOf($user));
    }

    public function test_another_change_keeps_the_limit(): void
    {
        $user = $this->persistUser('editor');
        $user->setIdleTimeoutMinutes(1440);
        $this->entityManager->flush();

        $user->setEnabled(false);
        $this->entityManager->flush();

        self::assertSame(1440, $this->storedLimitOf($user));
    }

    public function test_every_user_of_one_flush_is_checked(): void
    {
        $first = $this->persistUser('first');
        $second = $this->persistUser('second');
        $first->setIdleTimeoutMinutes(1440);
        $second->setIdleTimeoutMinutes(1440);
        $this->entityManager->flush();
        $this->persistRefreshToken($first, 'session')->setExpiresAt(new \DateTimeImmutable('+2 hours'));

        $first->setRoles(['ROLE_CMS_ADMIN']);
        $second->setRoles(['ROLE_CMS_ADMIN']);
        $this->entityManager->flush();

        self::assertSame([null, null], [$this->storedLimitOf($first), $this->storedLimitOf($second)]);
    }

    private function storedLimitOf(User $user): ?int
    {
        $value = $this->entityManager->getConnection()->fetchOne('SELECT idle_timeout_minutes FROM _acb_user WHERE id = ?', [(string) $user->getId()]);

        return null === $value || false === $value ? null : (int) $value;
    }
}
