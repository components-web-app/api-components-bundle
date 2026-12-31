<?php

/*
 * This file is part of the CWA API Bundle
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Cwa\ApiBundle\Tests\Security\User;

use Cwa\ApiBundle\Security\User\JWTUserProvider;
use Lexik\Bundle\JWTAuthenticationBundle\Security\User\JWTUser;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Security\Core\User\InMemoryUser;

final class JWTUserProviderTest extends TestCase
{
    public function test_each_load_builds_the_user_from_its_own_payload(): void
    {
        $provider = new JWTUserProvider(JWTUser::class);

        $first = $provider->loadUserByIdentifierAndPayload('user', ['roles' => ['ROLE_ADMIN']]);
        $second = $provider->loadUserByIdentifier('user', ['roles' => ['ROLE_USER']]);

        self::assertSame([['user', ['ROLE_ADMIN']], ['user', ['ROLE_USER']]], [[$first->getUserIdentifier(), $first->getRoles()], [$second->getUserIdentifier(), $second->getRoles()]]);
    }

    public function test_it_supports_its_class_and_any_jwt_user_and_refreshes_a_user_as_it_is(): void
    {
        $provider = new JWTUserProvider(JWTUser::class);
        $user = new InMemoryUser('user', null);

        self::assertSame([true, false, $user], [$provider->supportsClass(JWTUser::class), $provider->supportsClass(InMemoryUser::class), $provider->refreshUser($user)]);
    }
}
