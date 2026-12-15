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

use ApiPlatform\Test\Client;
use PHPUnit\Framework\Attributes\DataProvider;
use Silverback\ApiComponentsBundle\Helper\AuditLog\AuditLog;
use Silverback\ApiComponentsBundle\Helper\Sso\SsoProof;
use Silverback\ApiComponentsBundle\Tests\Functional\FunctionalTestCase;
use Silverback\ApiComponentsBundle\Tests\Functional\TestBundle\Entity\User;
use Silverback\ApiComponentsBundle\Tests\Functional\Trait\ApiRequestTrait;
use Silverback\ApiComponentsBundle\Tests\Functional\Trait\AuditLogTrait;
use Silverback\ApiComponentsBundle\Tests\Functional\Trait\AuthenticationTrait;
use Silverback\ApiComponentsBundle\Tests\Functional\Trait\CookieTrait;
use Silverback\ApiComponentsBundle\Tests\Functional\Trait\ResourceTrait;
use Silverback\ApiComponentsBundle\Tests\Helper\TwoFactor\SoftwareAuthenticator;

final class SsoReauthenticateTest extends FunctionalTestCase
{
    use ApiRequestTrait;
    use AuditLogTrait;
    use AuthenticationTrait;
    use CookieTrait;
    use ResourceTrait;
    use SsoTrait;

    public function test_an_sso_only_user_changes_their_email_address_after_a_fresh_sign_in_at_their_provider(): void
    {
        [$client, $user] = self::ssoOnlyClient();

        self::requestJsonLd($client, 'PATCH', self::API . self::iriOf($user), ['newEmailAddress' => 'changed@example.com', 'oldPassword' => 'password']);
        self::assertResponseStatusCodeSame(422);
        $violation = $client->getResponse()->toArray(false)['violations'][0];
        self::assertSame(['oldPassword', SsoProof::MESSAGE, SsoProof::REQUIRED_CODE], [$violation['propertyPath'], $violation['message'], $violation['code']]);

        self::reauthenticate($client, 'google');
        self::assertResponseStatusCodeSame(302);
        self::assertSame(self::FRONT_END . '/account?sso_reauthenticated=google', self::location());
        $proof = self::responseCookie(SsoProof::COOKIE);
        self::assertSame(['/', true, true], [$proof->getPath(), $proof->isSecure(), $proof->isHttpOnly()]);
        self::assertEqualsWithDelta(time() + 300, $proof->getExpiresTime(), 5);

        self::requestJsonLd($client, 'PATCH', self::API . self::iriOf($user), ['newEmailAddress' => 'changed@example.com']);
        self::assertResponseIsSuccessful();
        self::assertSame('changed@example.com', $client->getResponse()->toArray()['newEmailAddress']);
    }

    public function test_an_sso_only_user_changes_their_own_password_after_a_fresh_sign_in_at_their_provider(): void
    {
        [$client, $user] = self::ssoOnlyClient();
        $write = ['plainPassword' => bin2hex(random_bytes(8))];

        self::requestJsonLd($client, 'PATCH', self::API . self::iriOf($user), $write);
        self::assertResponseStatusCodeSame(422);
        $violations = $client->getResponse()->toArray(false)['violations'];
        self::assertSame([['oldPassword', SsoProof::MESSAGE, SsoProof::REQUIRED_CODE]], array_map(static fn (array $violation): array => [$violation['propertyPath'], $violation['message'], $violation['code']], $violations));

        self::reauthenticate($client, 'google');
        self::assertResponseStatusCodeSame(302);

        self::requestJsonLd($client, 'PATCH', self::API . self::iriOf($user), $write);
        self::assertResponseIsSuccessful();
    }

    public function test_a_sign_in_at_the_provider_more_than_five_minutes_ago_proves_nothing(): void
    {
        [$client] = self::ssoOnlyClient();

        self::reauthenticate($client, 'google', ['auth_time' => time() - 600]);

        self::assertSame(self::FRONT_END . '/account?sso_error=reauthentication_required', self::location());
        self::assertResponseHasNoCookie(SsoProof::COOKIE);
    }

    public function test_another_account_of_the_provider_proves_nothing(): void
    {
        [$client] = self::ssoOnlyClient();

        self::reauthenticate($client, 'google', ['sub' => 'someone-else']);

        self::assertSame(self::FRONT_END . '/account?sso_error=wrong_account', self::location());
        self::assertResponseHasNoCookie(SsoProof::COOKIE);
    }

    /**
     * @return iterable<string, array{array<string, mixed>, int}>
     */
    public static function startRequests(): iterable
    {
        yield 'a cross-site request' => [['headers' => ['Content-Type' => 'application/json', 'Sec-Fetch-Site' => 'cross-site'], 'body' => '{}'], 403];
        yield 'a form' => [['headers' => ['Content-Type' => 'application/x-www-form-urlencoded'], 'body' => ''], 415];
        yield 'no content type' => [['headers' => ['Content-Type' => ''], 'body' => ''], 415];
    }

    /**
     * @param array<string, mixed> $options
     */
    #[DataProvider('startRequests')]
    public function test_a_reauthentication_or_a_link_is_started_only_by_a_json_request_from_the_site_itself(array $options, int $status): void
    {
        [$client] = self::ssoOnlyClient();

        foreach (['reauthenticate', 'link'] as $action) {
            $client->request('POST', self::API . '/sso/google/' . $action, $options);
            self::assertSame($status, $client->getResponse()->getStatusCode(), $action);
        }
    }

    /**
     * @return array{Client, User}
     */
    public function test_an_sso_only_user_sets_up_a_first_passkey_after_a_fresh_sign_in_at_their_provider(): void
    {
        [$client, $user] = self::ssoOnlyClient();

        $client->request('POST', self::API . '/2fa/passkeys/options', ['json' => []]);
        self::assertResponseStatusCodeSame(403);
        self::assertSame(SsoProof::REAUTHENTICATION_REQUIRED, $client->getResponse()->toArray(false)['reason']);
        self::assertSame([], self::auditRows(AuditLog::ACCESS_DENIED));

        self::reauthenticate($client, 'google');
        $client->request('POST', self::API . '/2fa/passkeys/options', ['json' => []]);
        self::assertResponseIsSuccessful();
        $client->request('POST', self::API . '/2fa/passkeys', ['json' => ['credential' => (new SoftwareAuthenticator())->register($client->getResponse()->toArray(), self::FRONT_END)]]);

        self::assertResponseStatusCodeSame(200);
        self::assertCount(10, $client->getResponse()->toArray()['recoveryCodes']);
        self::assertTrue(self::getEntityManager()->find(User::class, $user->getId())->isTwoFactorEnabled());
    }

    private static function ssoOnlyClient(): array
    {
        $client = self::ssoClient();
        $user = self::createUser(['ROLE_USER']);
        self::linkIdentity($user, 'google', 'google-subject');
        self::updateUser($user, ['ssoOnly' => true]);
        self::signInWith($client, 'google');
        self::assertSame(self::FRONT_END . '/', self::location());
        self::useJwtCookieFromResponse($client);

        return [$client, $user];
    }
}
