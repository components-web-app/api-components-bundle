<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Tests\Functional\Sso;

use Silverback\ApiComponentsBundle\Tests\Functional\FunctionalTestCase;
use Silverback\ApiComponentsBundle\Tests\Functional\Trait\ApiRequestTrait;
use Silverback\ApiComponentsBundle\Tests\Functional\Trait\AuthenticationTrait;
use Silverback\ApiComponentsBundle\Tests\Functional\Trait\ResourceTrait;
use Silverback\ApiComponentsBundle\Tests\Functional\TwoFactor\TwoFactorTrait;
use Silverback\ApiComponentsBundle\Validator\Constraints\SsoOnlyRequiresIdentity;

final class SsoOnlyTest extends FunctionalTestCase
{
    use ApiRequestTrait;
    use AuthenticationTrait;
    use ResourceTrait;
    use SsoTrait;
    use TwoFactorTrait;

    public function test_a_user_admin_makes_a_user_with_a_linked_account_sso_only(): void
    {
        $client = self::ssoClient();
        $user = self::createUser(['ROLE_USER'], 'member', 'member@example.com');
        self::linkIdentity($user, 'google', 'google-subject');
        self::loginWithRoles($client, ['ROLE_USER_ADMIN']);

        self::requestJsonLd($client, 'PATCH', self::iriOf($user), ['ssoOnly' => true]);

        self::assertResponseIsSuccessful();
        self::assertTrue($client->getResponse()->toArray()['ssoOnly']);
        self::assertTrue(self::reloadUser($user)->isSsoOnly());
    }

    public function test_a_user_with_no_linked_account_cannot_be_made_sso_only(): void
    {
        $client = self::ssoClient();
        $user = self::createUser(['ROLE_USER'], 'member', 'member@example.com');
        self::loginWithRoles($client, ['ROLE_USER_ADMIN']);

        self::requestJsonLd($client, 'PATCH', self::iriOf($user), ['ssoOnly' => true]);

        self::assertResponseStatusCodeSame(422);
        $violation = $client->getResponse()->toArray(false)['violations'][0];
        self::assertSame('ssoOnly', $violation['propertyPath']);
        self::assertSame(SsoOnlyRequiresIdentity::CODE, $violation['code']);
        self::assertFalse(self::reloadUser($user)->isSsoOnly());
    }

    public function test_a_plain_user_cannot_make_themselves_sso_only(): void
    {
        $client = self::ssoClient();
        $user = self::createUser(['ROLE_USER']);
        self::addBearerToken($client, $user);
        self::linkIdentity($user, 'google', 'google-subject');

        self::requestJsonLd($client, 'PATCH', self::iriOf($user), ['ssoOnly' => true]);

        self::assertFalse(self::reloadUser($user)->isSsoOnly());
    }

    public function test_turning_sso_only_on_signs_out_every_password_session(): void
    {
        $client = self::ssoClient();
        $user = self::createUser(['ROLE_USER'], 'member', 'member@example.com');
        self::linkIdentity($user, 'google', 'google-subject');
        self::signIn($client, 'member');
        self::assertResponseIsSuccessful();
        self::assertSame(1, self::refreshSessions($user));
        $admin = self::ssoClient();
        self::loginWithRoles($admin, ['ROLE_USER_ADMIN']);

        self::requestJsonLd($admin, 'PATCH', self::iriOf($user), ['ssoOnly' => true]);

        self::assertResponseIsSuccessful();
        self::assertSame(0, self::refreshSessions($user));
    }

    public function test_an_unrelated_change_to_an_sso_only_user_keeps_their_sessions(): void
    {
        $client = self::ssoClient();
        $user = self::createUser(['ROLE_USER'], 'member', 'member@example.com');
        self::linkIdentity($user, 'google', 'google-subject');
        self::updateUser($user, ['ssoOnly' => true]);
        self::signInWith($client, 'google');
        self::assertSame(1, self::refreshSessions($user));
        $admin = self::ssoClient();
        self::loginWithRoles($admin, ['ROLE_USER_ADMIN']);

        self::requestJsonLd($admin, 'PATCH', self::iriOf($user), ['username' => 'renamed']);

        self::assertResponseIsSuccessful();
        self::assertSame(1, self::refreshSessions($user));
    }

    public function test_turning_sso_only_on_makes_the_old_password_unusable_even_after_it_is_turned_off_again(): void
    {
        $client = self::ssoClient();
        $user = self::createUser(['ROLE_USER'], 'member', 'member@example.com');
        self::linkIdentity($user, 'google', 'google-subject');
        $admin = self::ssoClient();
        self::loginWithRoles($admin, ['ROLE_USER_ADMIN']);

        self::requestJsonLd($admin, 'PATCH', self::iriOf($user), ['ssoOnly' => true]);
        self::assertResponseIsSuccessful();
        self::requestJsonLd($admin, 'PATCH', self::iriOf($user), ['ssoOnly' => false]);
        self::assertResponseIsSuccessful();

        self::signIn($client, 'member');
        self::assertSame(401, $client->getResponse()->getStatusCode());
        self::assertFalse(self::reloadUser($user)->isSsoOnly());
    }
}
