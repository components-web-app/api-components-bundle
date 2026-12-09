<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Tests\TwoFactor;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Silverback\ApiComponentsBundle\Security\AdminRoles;
use Silverback\ApiComponentsBundle\Tests\Functional\TestBundle\Entity\User;
use Silverback\ApiComponentsBundle\TwoFactor\FailedCodeLimiter;
use Silverback\ApiComponentsBundle\TwoFactor\TwoFactorPolicy;
use Silverback\ApiComponentsBundle\TwoFactor\TwoFactorProof;
use Silverback\ApiComponentsBundle\TwoFactor\TwoFactorResponses;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\RateLimiter\Storage\InMemoryStorage;
use Symfony\Component\Security\Core\Role\RoleHierarchy;

#[CoversClass(TwoFactorPolicy::class)]
#[CoversClass(TwoFactorProof::class)]
#[CoversClass(TwoFactorResponses::class)]
#[CoversClass(FailedCodeLimiter::class)]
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

    public function test_a_trusted_device_lasts_the_configured_days_and_is_refused_to_required_users_unless_allowed(): void
    {
        $admin = self::user(['ROLE_ADMIN']);
        $user = self::user(['ROLE_USER']);

        self::assertSame(30 * 86400, self::policy(['ROLE_CMS_ADMIN'])->trustedDeviceLifetime($user));
        self::assertNull(self::policy(['ROLE_CMS_ADMIN'])->trustedDeviceLifetime($admin));
        self::assertSame(7 * 86400, self::policy(['ROLE_CMS_ADMIN'], days: 7, forRequiredRoles: true)->trustedDeviceLifetime($admin));
        self::assertNull(self::policy([], enabled: false)->trustedDeviceLifetime($user));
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
        $body = json_decode((string) TwoFactorResponses::codeViolation(['totp', 'passkey', 'recovery'], false)->getContent(), true);

        self::assertSame([[
            'propertyPath' => 'twoFactorCode',
            'message' => 'Confirm with a code from your authenticator app, a passkey or a recovery code.',
            'code' => TwoFactorResponses::CODE_REQUIRED,
            'hint' => 'totp,passkey,recovery',
        ]], $body['violations']);
        self::assertSame(422, $body['status']);
        self::assertSame('That code is not valid. Confirm with a code from your authenticator app.', TwoFactorResponses::codeMessage(['totp'], true));
    }

    public function test_every_answer_is_private(): void
    {
        foreach ([TwoFactorResponses::challenge(['totp']), TwoFactorResponses::forbidden('reason', 'detail'), TwoFactorResponses::unauthorized('detail'), TwoFactorResponses::violation('code', 'message')] as $response) {
            self::assertSame('no-store, private', $response->headers->get('Cache-Control'));
        }
        self::assertSame(['title' => 'An error occurred', 'status' => 403, 'detail' => 'detail', 'reason' => 'reason'], json_decode((string) TwoFactorResponses::forbidden('reason', 'detail')->getContent(), true));
        self::assertSame(['twoFactor' => ['methods' => ['totp']]], json_decode((string) TwoFactorResponses::challenge(['totp'])->getContent(), true));
    }

    public function test_five_wrong_codes_per_user_in_fifteen_minutes_then_even_a_right_one_is_refused(): void
    {
        $limiter = new FailedCodeLimiter(new RateLimiterFactory(FailedCodeLimiter::CONFIG, new InMemoryStorage()));
        $user = self::user(['ROLE_USER']);
        self::assertTrue($limiter->verify($user, static fn (): bool => true));
        for ($attempt = 0; $attempt < 5; ++$attempt) {
            self::assertFalse($limiter->verify($user, static fn (): bool => false));
        }

        try {
            $limiter->verify($user, static fn (): bool => false);
            self::fail('The sixth code was checked.');
        } catch (TooManyRequestsHttpException $exception) {
            self::assertSame('Too many two-factor attempts. Try again later.', $exception->getMessage());
            self::assertEqualsWithDelta(900, $exception->getHeaders()['Retry-After'], 5);
        }
        $this->expectException(TooManyRequestsHttpException::class);
        $limiter->verify($user, static fn (): bool => true);
    }

    public function test_a_code_is_counted_before_it_is_checked_so_codes_at_the_same_time_share_the_limit(): void
    {
        $limiter = new FailedCodeLimiter(new RateLimiterFactory(FailedCodeLimiter::CONFIG, new InMemoryStorage()));
        $user = self::user(['ROLE_USER']);
        $concurrent = [];

        self::assertTrue($limiter->verify($user, static function () use ($limiter, $user, &$concurrent): bool {
            for ($attempt = 0; $attempt < 5; ++$attempt) {
                try {
                    $concurrent[] = $limiter->verify($user, static fn (): bool => false);
                } catch (TooManyRequestsHttpException) {
                    $concurrent[] = 'refused';
                }
            }

            return true;
        }));

        self::assertSame([false, false, false, false, 'refused'], $concurrent);
        self::assertFalse($limiter->verify($user, static fn (): bool => false));
        $this->expectException(TooManyRequestsHttpException::class);
        $limiter->verify($user, static fn (): bool => false);
    }

    public function test_right_codes_never_count_toward_the_limit(): void
    {
        $limiter = new FailedCodeLimiter(new RateLimiterFactory(FailedCodeLimiter::CONFIG, new InMemoryStorage()));
        $user = self::user(['ROLE_USER']);
        for ($attempt = 0; $attempt < 10; ++$attempt) {
            self::assertTrue($limiter->verify($user, static fn (): bool => true));
        }
        for ($attempt = 0; $attempt < 5; ++$attempt) {
            self::assertFalse($limiter->verify($user, static fn (): bool => false));
        }
        $this->expectException(TooManyRequestsHttpException::class);
        $limiter->verify($user, static fn (): bool => true);
    }

    public function test_the_network_limit_is_thirty_a_minute(): void
    {
        self::assertSame(['id' => 'cwa_two_factor_network', 'policy' => 'fixed_window', 'limit' => 30, 'interval' => '1 minute'], FailedCodeLimiter::NETWORK);
    }

    /**
     * @param list<string> $requiredRoles
     */
    private static function policy(array $requiredRoles, bool $enabled = true, int $days = 30, bool $forRequiredRoles = false): TwoFactorPolicy
    {
        return new TwoFactorPolicy(new RoleHierarchy(AdminRoles::HIERARCHY), $requiredRoles, $enabled, $days, $forRequiredRoles);
    }

    /**
     * @param list<string> $roles
     */
    private static function user(array $roles): User
    {
        return new User('editor', 'editor@example.com', true, $roles);
    }
}
