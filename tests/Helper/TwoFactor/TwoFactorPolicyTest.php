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

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Silverback\ApiComponentsBundle\Helper\TwoFactor\TwoFactorPolicy;
use Silverback\ApiComponentsBundle\Helper\TwoFactor\TwoFactorProof;
use Silverback\ApiComponentsBundle\Security\AdminRoles;
use Silverback\ApiComponentsBundle\Security\Http\ProblemResponses;
use Silverback\ApiComponentsBundle\Tests\Functional\TestBundle\Entity\User;
use Symfony\Component\Security\Core\Role\RoleHierarchy;

#[CoversClass(TwoFactorPolicy::class)]
#[CoversClass(TwoFactorProof::class)]
#[CoversClass(ProblemResponses::class)]
final class TwoFactorPolicyTest extends TestCase
{
    public function test_two_factor_is_required_for_a_role_reached_through_the_hierarchy_and_for_nobody_by_default(): void
    {
        $policy = self::policy(['ROLE_CMS_ADMIN']);

        self::assertTrue($policy->isRequired(self::user(['ROLE_SUPER_ADMIN'])));
        self::assertTrue($policy->isRequiredForRoles(['ROLE_CMS_ADMIN']));
        self::assertFalse($policy->isRequired(self::user(['ROLE_USER_ADMIN'])));
        self::assertFalse(self::policy([])->isRequired(self::user(['ROLE_SUPER_ADMIN'])));
    }

    public function test_required_roles_that_are_not_enforced_require_two_factor_of_nobody(): void
    {
        $policy = self::policy(['ROLE_CMS_ADMIN'], enforced: false);

        self::assertFalse($policy->isRequired(self::user(['ROLE_SUPER_ADMIN'])));
        self::assertFalse($policy->isRequiredForRoles(['ROLE_CMS_ADMIN']));
        self::assertSame(30 * 86400, $policy->trustedDeviceLifetime(self::user(['ROLE_ADMIN'])));
    }

    public function test_a_trusted_device_lasts_the_configured_days_and_is_refused_to_required_users_unless_allowed(): void
    {
        $admin = self::user(['ROLE_ADMIN']);
        $user = self::user(['ROLE_USER']);

        self::assertSame(30 * 86400, self::policy(['ROLE_CMS_ADMIN'])->trustedDeviceLifetime($user));
        self::assertNull(self::policy(['ROLE_CMS_ADMIN'])->trustedDeviceLifetime($admin));
        self::assertSame(7 * 86400, self::policy(['ROLE_CMS_ADMIN'], days: 7, forRequiredRoles: true)->trustedDeviceLifetime($admin));
        self::assertNull(self::policy([], enabled: false)->trustedDeviceLifetime($user));
        self::assertSame(30, self::policy(['ROLE_CMS_ADMIN'])->trustedDeviceDays($user));
        self::assertNull(self::policy(['ROLE_CMS_ADMIN'])->trustedDeviceDays($admin));
        self::assertSame(7, self::policy(['ROLE_CMS_ADMIN'], days: 7, forRequiredRoles: true)->trustedDeviceDays($admin));
        self::assertNull(self::policy([], enabled: false)->trustedDeviceDays($user));
    }

    public function test_the_proof_names_one_user_until_it_is_reset(): void
    {
        $proof = new TwoFactorProof();
        $user = self::user(['ROLE_USER']);
        self::assertFalse($proof->isProven($user));

        $proof->prove($user);

        self::assertTrue($proof->isProven($user));
        self::assertFalse($proof->isProven(new User('other', 'other@example.com')));
        $proof->reset();
        self::assertFalse($proof->isProven($user));
    }

    public function test_a_code_violation_names_the_methods_in_words_and_in_its_hint(): void
    {
        $body = json_decode((string) ProblemResponses::codeViolation(['totp', 'passkey', 'recovery'], false)->getContent(), true);

        self::assertSame([[
            'propertyPath' => 'twoFactorCode',
            'message' => 'Confirm with a code from your authenticator app, a passkey or a recovery code.',
            'code' => ProblemResponses::CODE_REQUIRED,
            'hint' => 'totp,passkey,recovery',
            'payload' => ['methods' => ['totp', 'passkey', 'recovery']],
        ]], $body['violations']);
        self::assertSame(422, $body['status']);
        self::assertSame('That code is not valid. Confirm with a code from your authenticator app.', ProblemResponses::codeMessage(['totp'], true));
    }

    public function test_every_answer_is_private(): void
    {
        foreach ([ProblemResponses::challenge(['totp'], null), ProblemResponses::forbidden('reason', 'detail'), ProblemResponses::unauthorized('detail'), ProblemResponses::violation('code', 'message')] as $response) {
            self::assertSame('no-store, private', $response->headers->get('Cache-Control'));
        }
        self::assertSame(['title' => 'An error occurred', 'status' => 403, 'detail' => 'detail', 'reason' => 'reason'], json_decode((string) ProblemResponses::forbidden('reason', 'detail')->getContent(), true));
        self::assertSame(['twoFactor' => ['methods' => ['totp']]], json_decode((string) ProblemResponses::challenge(['totp'], null)->getContent(), true));
        self::assertSame(['twoFactor' => ['methods' => ['totp'], 'trustedDeviceDays' => 30]], json_decode((string) ProblemResponses::challenge(['totp'], 30)->getContent(), true));
    }

    /**
     * @param list<string> $requiredRoles
     */
    private static function policy(array $requiredRoles, bool $enabled = true, int $days = 30, bool $forRequiredRoles = false, bool $enforced = true): TwoFactorPolicy
    {
        return new TwoFactorPolicy(new RoleHierarchy(AdminRoles::HIERARCHY), $requiredRoles, $enabled, $days, $forRequiredRoles, $enforced);
    }

    /**
     * @param list<string> $roles
     */
    private static function user(array $roles): User
    {
        return new User('editor', 'editor@example.com', true, $roles);
    }
}
