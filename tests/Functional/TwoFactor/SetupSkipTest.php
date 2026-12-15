<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Tests\Functional\TwoFactor;

use ApiPlatform\Test\Client;
use Lexik\Bundle\JWTAuthenticationBundle\Encoder\JWTEncoderInterface;
use Silverback\ApiComponentsBundle\Command\UserResetTwoFactorCommand;
use Silverback\ApiComponentsBundle\Entity\Core\SiteConfigParameter;
use Silverback\ApiComponentsBundle\Helper\AuditLog\AuditLog;
use Silverback\ApiComponentsBundle\Helper\TwoFactor\TwoFactorCookies;
use Silverback\ApiComponentsBundle\Helper\TwoFactor\TwoFactorProof;
use Silverback\ApiComponentsBundle\Helper\TwoFactor\TwoFactorSetupSkip;
use Silverback\ApiComponentsBundle\Security\Http\ProblemResponses;
use Silverback\ApiComponentsBundle\Tests\Functional\FunctionalTestCase;
use Silverback\ApiComponentsBundle\Tests\Functional\TestBundle\Entity\User;
use Silverback\ApiComponentsBundle\Tests\Functional\Trait\AuditLogTrait;
use Silverback\ApiComponentsBundle\Tests\Functional\Trait\AuthenticationTrait;
use Silverback\ApiComponentsBundle\Tests\Functional\Trait\ConsoleTrait;
use Silverback\ApiComponentsBundle\Tests\Functional\Trait\CookieTrait;
use Silverback\ApiComponentsBundle\Tests\Functional\Trait\ResourceTrait;
use Symfony\Component\BrowserKit\Cookie;

final class SetupSkipTest extends FunctionalTestCase
{
    use AuditLogTrait;
    use AuthenticationTrait;
    use ConsoleTrait;
    use CookieTrait;
    use ResourceTrait;
    use TwoFactorTrait;

    private const array REQUIRED = ['bundleConfig' => ['two_factor' => ['required_roles' => ['ROLE_CMS_ADMIN']]]];
    private const array DEADLINE = ['bundleConfig' => ['two_factor' => ['required_roles' => ['ROLE_CMS_ADMIN'], 'enforce_setup_deadline' => true]]];
    private const array NO_SKIP = ['bundleConfig' => ['two_factor' => ['required_roles' => ['ROLE_CMS_ADMIN'], 'setup_skip_days' => 0]]];

    public function test_an_unenrolled_required_user_skips_setting_up_and_gets_a_session_without_the_second_factor(): void
    {
        static::bootKernel(self::REQUIRED);
        $client = static::createClient();
        $user = self::createUser(['ROLE_ADMIN']);
        self::signIn($client);
        self::assertResponseStatusCodeSame(403);

        self::skip($client);

        self::assertResponseStatusCodeSame(204);
        self::assertSame('no-store, private', $client->getResponse()->getHeaders(false)['cache-control'][0]);
        $jwt = self::responseCookie('api_components')->getValue();
        self::assertArrayNotHasKey(TwoFactorProof::CLAIM, static::getContainer()->get(JWTEncoderInterface::class)->decode((string) $jwt));
        self::assertLessThan(time(), self::responseCookie(TwoFactorCookies::ENROLMENT)->getExpiresTime());
        self::assertSame(1, self::refreshSessions($user));
        self::assertNotNull(self::reloadUser($user)->getTwoFactorSetupSkippedAt());
        $client->request('GET', self::BASE . '/me');
        self::assertResponseIsSuccessful();
        $client->request('GET', self::BASE . '/_/pages');
        self::assertResponseIsSuccessful();
    }

    public function test_a_skip_is_recorded_before_the_sign_in_it_starts(): void
    {
        static::bootKernel(self::REQUIRED);
        $client = static::createClient();
        $user = self::createUser(['ROLE_ADMIN']);
        self::signIn($client);
        self::deleteAuditRows();

        self::skip($client);

        self::assertSame([AuditLog::TWO_FACTOR_SETUP_SKIPPED, AuditLog::SIGN_IN], self::auditEvents());
        $row = self::assertOneAuditRow(AuditLog::TWO_FACTOR_SETUP_SKIPPED);
        self::assertSame([AuditLog::SUCCESS, self::iriOf($user), strtolower((string) $user->getId())], [$row['outcome'], $row['target_iri'], $row['actor_id']]);
    }

    public function test_skipping_needs_the_enrolment_cookie(): void
    {
        static::bootKernel(self::REQUIRED);
        $client = static::createClient();
        self::loginWithRoles($client, ['ROLE_ADMIN']);

        self::skip($client);

        self::assertResponseStatusCodeSame(401);
    }

    public function test_a_cross_site_skip_must_send_json(): void
    {
        static::bootKernel(self::REQUIRED);
        $client = static::createClient();
        self::createUser(['ROLE_ADMIN']);
        self::signIn($client);

        $client->request('POST', self::BASE . '/2fa/skip', ['headers' => ['Content-Type' => 'text/plain', 'Sec-Fetch-Site' => 'cross-site']]);

        self::assertResponseStatusCodeSame(403);
        self::assertSame(ProblemResponses::CROSS_SITE, $client->getResponse()->toArray(false)['reason']);
    }

    public function test_no_skip_is_allowed_when_the_site_setting_is_zero(): void
    {
        static::bootKernel(self::REQUIRED);
        $client = static::createClient();
        $user = self::createUser(['ROLE_ADMIN']);
        self::persistAndFlush((new SiteConfigParameter())->setKey(TwoFactorSetupSkip::SITE_CONFIG_KEY)->setValue('0'));
        self::signIn($client);

        self::skip($client);

        self::assertSkipRefused($client, $user);
    }

    public function test_no_skip_is_allowed_when_the_configured_days_are_zero(): void
    {
        static::bootKernel(self::NO_SKIP);
        $client = static::createClient();
        $user = self::createUser(['ROLE_ADMIN']);
        self::signIn($client);
        $client->request('GET', self::BASE . '/2fa');
        self::assertSame([0, null, false], self::skipStatus($client));

        self::skip($client);

        self::assertSkipRefused($client, $user);
    }

    public function test_a_user_who_is_not_required_or_already_enrolled_cannot_skip(): void
    {
        static::bootKernel(self::REQUIRED);
        $client = static::createClient();
        $plain = self::createUser(['ROLE_USER'], 'plain_user', 'plain@example.com');
        $enrolled = self::createUser(['ROLE_ADMIN']);
        self::enableTotp($enrolled);

        foreach ([$plain, $enrolled] as $user) {
            self::setEnrolmentCookie($client, self::reloadUser($user));
            self::skip($client);
            self::assertSkipRefused($client, $user);
        }
    }

    public function test_a_skipping_user_signs_in_with_the_password_alone(): void
    {
        static::bootKernel(self::REQUIRED);
        $client = static::createClient();
        $user = self::createUser(['ROLE_ADMIN']);
        self::skipAt($user, new \DateTimeImmutable('-29 days'));

        self::signIn($client);

        self::assertResponseStatusCodeSame(204);
        self::responseCookie('api_components');
        self::assertResponseHasNoCookie(TwoFactorCookies::ENROLMENT);
    }

    public function test_a_session_is_sent_to_set_up_once_the_skip_ends_and_may_skip_again(): void
    {
        static::bootKernel(self::REQUIRED);
        $client = static::createClient();
        $user = self::createUser(['ROLE_ADMIN']);
        self::signIn($client);
        self::skip($client);
        $client->request('GET', self::BASE . '/me');
        self::assertResponseIsSuccessful();

        self::skipAt($user, new \DateTimeImmutable('-31 days'));
        $client->request('GET', self::BASE . '/me');

        self::assertResponseStatusCodeSame(403);
        self::assertSame(ProblemResponses::ENROLMENT_REQUIRED, $client->getResponse()->toArray(false)['reason']);
        self::signIn($client);
        self::assertResponseStatusCodeSame(403);
        self::skip($client);
        self::assertResponseStatusCodeSame(204);
    }

    public function test_a_site_setting_of_zero_ends_every_skip_at_once(): void
    {
        static::bootKernel(self::REQUIRED);
        $client = static::createClient();
        self::createUser(['ROLE_ADMIN']);
        self::signIn($client);
        self::skip($client);

        self::persistAndFlush((new SiteConfigParameter())->setKey(TwoFactorSetupSkip::SITE_CONFIG_KEY)->setValue('0'));
        $client->request('GET', self::BASE . '/me');

        self::assertResponseStatusCodeSame(403);
        self::assertSame(ProblemResponses::ENROLMENT_REQUIRED, $client->getResponse()->toArray(false)['reason']);
        self::assertSame([], self::auditRows(AuditLog::ACCESS_DENIED));
    }

    public function test_a_skip_never_ends_when_the_site_setting_is_never(): void
    {
        static::bootKernel(self::REQUIRED);
        $client = static::createClient();
        $user = self::createUser(['ROLE_ADMIN']);
        self::persistAndFlush((new SiteConfigParameter())->setKey(TwoFactorSetupSkip::SITE_CONFIG_KEY)->setValue('never'));
        self::skipAt($user, new \DateTimeImmutable('-10 years'));

        self::signIn($client);
        self::assertResponseStatusCodeSame(204);
        $client->request('GET', self::BASE . '/2fa');

        self::assertSame([null, ['until' => null], true], self::skipStatus($client));
    }

    public function test_the_status_shows_the_skip_in_each_state(): void
    {
        static::bootKernel(self::REQUIRED);
        $client = static::createClient();
        $user = self::createUser(['ROLE_ADMIN']);
        self::signIn($client);

        $client->request('GET', self::BASE . '/2fa');
        self::assertSame([30, null, true], self::skipStatus($client));
        self::assertTrue($client->getResponse()->toArray()['required']);

        self::skip($client);
        $client->request('GET', self::BASE . '/2fa');
        $until = self::reloadUser($user)->getTwoFactorSetupSkippedAt()?->modify('+30 days')->format(\DATE_ATOM);
        self::assertSame([30, ['until' => $until], true], self::skipStatus($client));

        self::postJson($client, '/2fa/totp', ['password' => 'password']);
        parse_str((string) parse_url($client->getResponse()->toArray()['otpauthUri'], \PHP_URL_QUERY), $query);
        self::postJson($client, '/2fa/totp/confirm', ['code' => self::totpCode((string) $query['secret'])]);
        self::assertResponseIsSuccessful();
        $client->request('GET', self::BASE . '/2fa');
        self::assertSame([30, null, false], self::skipStatus($client));
        self::assertNull(self::reloadUser($user)->getTwoFactorSetupSkippedAt());
    }

    public function test_the_status_of_a_user_who_is_not_required_offers_no_skip(): void
    {
        static::bootKernel(self::REQUIRED);
        $client = static::createClient();
        self::loginWithRoles($client, ['ROLE_USER']);

        $client->request('GET', self::BASE . '/2fa');

        self::assertSame([30, null, false], self::skipStatus($client));
    }

    public function test_a_two_factor_reset_ends_a_skip(): void
    {
        static::bootKernel(self::REQUIRED);
        $user = self::createUser(['ROLE_ADMIN']);
        self::skipAt($user, new \DateTimeImmutable('-1 day'));

        $tester = self::runConsoleCommand(UserResetTwoFactorCommand::NAME, ['username' => 'new_user']);

        self::assertSame(0, $tester->getStatusCode());
        self::assertNull(self::reloadUser($user)->getTwoFactorSetupSkippedAt());
    }

    public function test_with_the_deadline_enforced_no_skip_is_allowed_once_the_first_skip_ends(): void
    {
        static::bootKernel(self::DEADLINE);
        $client = static::createClient();
        $user = self::createUser(['ROLE_ADMIN']);
        $first = self::skipAt($user, new \DateTimeImmutable('-31 days'));
        self::signIn($client);
        self::assertResponseStatusCodeSame(403);
        self::deleteAuditRows();

        self::skip($client);

        self::assertResponseStatusCodeSame(403);
        self::assertSame(ProblemResponses::SETUP_SKIP_NOT_ALLOWED, $client->getResponse()->toArray(false)['reason']);
        self::assertResponseHasNoCookie('api_components');
        self::assertEquals($first, self::reloadUser($user)->getTwoFactorSetupSkippedAt());
        self::assertSame([], self::auditRows(AuditLog::TWO_FACTOR_SETUP_SKIPPED));
    }

    public function test_with_the_deadline_enforced_the_status_offers_no_skip_once_the_first_skip_ends(): void
    {
        static::bootKernel(self::DEADLINE);
        $client = static::createClient();
        $user = self::createUser(['ROLE_ADMIN']);
        self::skipAt($user, new \DateTimeImmutable('-31 days'));
        self::signIn($client);

        $client->request('GET', self::BASE . '/2fa');

        self::assertSame([30, null, false], self::skipStatus($client));
        self::assertTrue($client->getResponse()->toArray()['setupSkipDeadlineEnforced']);
    }

    public function test_with_the_deadline_enforced_a_skip_before_it_keeps_the_first_date(): void
    {
        static::bootKernel(self::DEADLINE);
        $client = static::createClient();
        $user = self::createUser(['ROLE_ADMIN']);
        $first = self::skipAt($user, new \DateTimeImmutable('-10 days'));
        self::setEnrolmentCookie($client, self::reloadUser($user));
        $client->request('GET', self::BASE . '/2fa');
        $until = $first->modify('+30 days')->format(\DATE_ATOM);
        self::assertSame([30, ['until' => $until], true], self::skipStatus($client));

        self::skip($client);

        self::assertResponseStatusCodeSame(204);
        self::assertEquals($first, self::reloadUser($user)->getTwoFactorSetupSkippedAt());
        $client->request('GET', self::BASE . '/2fa');
        self::assertSame([30, ['until' => $until], true], self::skipStatus($client));
    }

    public function test_with_the_deadline_enforced_a_skip_never_ends_when_the_site_setting_is_never(): void
    {
        static::bootKernel(self::DEADLINE);
        $client = static::createClient();
        $user = self::createUser(['ROLE_ADMIN']);
        self::persistAndFlush((new SiteConfigParameter())->setKey(TwoFactorSetupSkip::SITE_CONFIG_KEY)->setValue('never'));
        $first = self::skipAt($user, new \DateTimeImmutable('-10 years'));
        self::setEnrolmentCookie($client, self::reloadUser($user));

        self::skip($client);

        self::assertResponseStatusCodeSame(204);
        self::assertEquals($first, self::reloadUser($user)->getTwoFactorSetupSkippedAt());
        $client->request('GET', self::BASE . '/2fa');
        self::assertSame([null, ['until' => null], true], self::skipStatus($client));
    }

    public function test_with_the_deadline_enforced_turning_two_factor_on_and_a_reset_start_the_skip_again(): void
    {
        static::bootKernel(self::DEADLINE);
        $client = static::createClient();
        $user = self::createUser(['ROLE_ADMIN']);
        self::signIn($client);
        self::skip($client);
        self::assertResponseStatusCodeSame(204);

        self::postJson($client, '/2fa/totp', ['password' => 'password']);
        parse_str((string) parse_url($client->getResponse()->toArray()['otpauthUri'], \PHP_URL_QUERY), $query);
        self::postJson($client, '/2fa/totp/confirm', ['code' => self::totpCode((string) $query['secret'])]);
        self::assertResponseIsSuccessful();
        self::assertNull(self::reloadUser($user)->getTwoFactorSetupSkippedAt());

        self::skipAt($user, new \DateTimeImmutable('-31 days'));
        $tester = self::runConsoleCommand(UserResetTwoFactorCommand::NAME, ['username' => 'new_user']);
        self::assertSame(0, $tester->getStatusCode());
        self::assertNull(self::reloadUser($user)->getTwoFactorSetupSkippedAt());

        $client->getKernelBrowser()->getCookieJar()->clear();
        self::signIn($client);
        self::assertResponseStatusCodeSame(403);
        $before = new \DateTimeImmutable('@' . (time() - 1));
        self::skip($client);
        self::assertResponseStatusCodeSame(204);
        self::assertGreaterThanOrEqual($before, self::reloadUser($user)->getTwoFactorSetupSkippedAt());
    }

    public function test_the_export_holds_when_setting_up_was_skipped(): void
    {
        static::bootKernel(self::REQUIRED);
        $client = static::createClient();
        $user = self::createUser(['ROLE_ADMIN']);
        self::signIn($client);
        self::skip($client);

        self::postJson($client, '/me/export', ['password' => 'password']);

        self::assertResponseIsSuccessful();
        $stored = self::reloadUser($user)->getTwoFactorSetupSkippedAt();
        self::assertSame($stored?->format(\DateTimeInterface::RFC3339_EXTENDED), $client->getResponse()->toArray()['twoFactor']['setupSkippedAt']);
    }

    private static function skip(Client $client): void
    {
        $client->request('POST', self::BASE . '/2fa/skip', ['headers' => ['Content-Type' => 'application/json']]);
    }

    /**
     * @return array{mixed, mixed, mixed}
     */
    private static function skipStatus(Client $client): array
    {
        self::assertResponseIsSuccessful();
        $status = $client->getResponse()->toArray();

        return [$status['setupSkipDays'], $status['setupSkip'], $status['canSkipSetup']];
    }

    private static function assertSkipRefused(Client $client, User $user): void
    {
        self::assertResponseStatusCodeSame(403);
        self::assertSame(ProblemResponses::SETUP_SKIP_NOT_ALLOWED, $client->getResponse()->toArray(false)['reason']);
        self::assertResponseHasNoCookie('api_components');
        self::assertNull(self::reloadUser($user)->getTwoFactorSetupSkippedAt());
        self::assertSame([], self::auditRows(AuditLog::TWO_FACTOR_SETUP_SKIPPED));
    }

    private static function setEnrolmentCookie(Client $client, User $user): void
    {
        $cookie = static::getContainer()->get(TwoFactorCookies::class)->enrolment($user);
        $client->getKernelBrowser()->getCookieJar()->set(new Cookie(TwoFactorCookies::ENROLMENT, (string) $cookie->getValue(), null, '/2fa', 'example.com', true));
    }

    private static function skipAt(User $user, \DateTimeImmutable $at): \DateTimeImmutable
    {
        $manager = static::getEntityManager();
        $manager->find(User::class, $user->getId())?->setTwoFactorSetupSkippedAt($at);
        $manager->flush();
        $manager->clear();
        static::rebootKernel();

        $skippedAt = self::reloadUser($user)->getTwoFactorSetupSkippedAt();
        self::assertNotNull($skippedAt);

        return $skippedAt;
    }
}
