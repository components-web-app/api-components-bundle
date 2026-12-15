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

use Monolog\Level;
use Monolog\LogRecord;
use PHPUnit\Framework\Attributes\DataProvider;
use Silverback\ApiComponentsBundle\Command\UserResetTwoFactorCommand;
use Silverback\ApiComponentsBundle\Entity\TwoFactor\TwoFactorPasskey;
use Silverback\ApiComponentsBundle\Entity\TwoFactor\TwoFactorRecoveryCode;
use Silverback\ApiComponentsBundle\Security\Http\ProblemResponses;
use Silverback\ApiComponentsBundle\Tests\Functional\FunctionalTestCase;
use Silverback\ApiComponentsBundle\Tests\Functional\TestBundle\Doctrine\QueryCountingMiddleware;
use Silverback\ApiComponentsBundle\Tests\Functional\TestBundle\Entity\User;
use Silverback\ApiComponentsBundle\Tests\Functional\Trait\ApiRequestTrait;
use Silverback\ApiComponentsBundle\Tests\Functional\Trait\AuthenticationTrait;
use Silverback\ApiComponentsBundle\Tests\Functional\Trait\ConsoleTrait;
use Silverback\ApiComponentsBundle\Tests\Functional\Trait\EmailTrait;
use Silverback\ApiComponentsBundle\Tests\Functional\Trait\LogRecordsTrait;
use Silverback\ApiComponentsBundle\Tests\Functional\Trait\ResourceTrait;

final class TwoFactorAccountTest extends FunctionalTestCase
{
    use ApiRequestTrait;
    use AuthenticationTrait;
    use ConsoleTrait;
    use EmailTrait;
    use LogRecordsTrait;
    use ResourceTrait;
    use TwoFactorTrait;

    public function test_changing_the_email_address_needs_the_second_factor_of_a_user_who_has_one(): void
    {
        $client = static::createClient();
        $user = self::createUser(['ROLE_USER']);
        $secret = self::enableTotp($user)['secret'];
        self::addBearerToken($client, self::reloadUser($user));

        self::requestJsonLd($client, 'PATCH', self::iriOf($user), ['newEmailAddress' => 'changed@example.com', 'oldPassword' => 'password']);
        self::assertResponseStatusCodeSame(422);
        $violation = $client->getResponse()->toArray(false)['violations'][0];
        self::assertSame(ProblemResponses::CODE_PROPERTY, $violation['propertyPath']);
        self::assertSame(ProblemResponses::CODE_REQUIRED, $violation['code']);
        self::assertSame('totp,recovery', $violation['hint']);
        self::assertSame(['methods' => ['totp', 'recovery']], $violation['payload']);

        self::requestJsonLd($client, 'PATCH', self::iriOf($user), ['newEmailAddress' => 'changed@example.com', 'oldPassword' => 'password', ProblemResponses::CODE_PROPERTY => self::totpCode($secret)]);
        self::assertResponseIsSuccessful();
        self::assertSame('changed@example.com', $client->getResponse()->toArray()['newEmailAddress']);
    }

    public function test_the_last_super_admin_changes_their_email_address_with_a_second_factor_counted_outside_the_write_transaction(): void
    {
        $client = static::createClient();
        $user = self::createUser(['ROLE_SUPER_ADMIN'], 'super_admin', 'super@example.com');
        $secret = self::enableTotp($user)['secret'];
        self::addBearerToken($client, self::reloadUser($user));

        self::requestJsonLd($client, 'PATCH', self::iriOf($user), ['newEmailAddress' => 'changed@example.com', 'oldPassword' => 'password', ProblemResponses::CODE_PROPERTY => 'WRONGCODE0']);
        self::assertResponseStatusCodeSame(422);
        self::requestJsonLd($client, 'PATCH', self::iriOf($user), ['newEmailAddress' => 'changed@example.com', 'oldPassword' => 'password', ProblemResponses::CODE_PROPERTY => self::totpCode($secret)]);

        self::assertResponseIsSuccessful();
        self::assertSame('changed@example.com', self::reloadUser($user)->getNewEmailAddress());
    }

    public function test_a_wrong_second_factor_changes_nothing_and_sends_nothing(): void
    {
        $client = static::createClient();
        $user = self::createUser(['ROLE_USER']);
        self::enableTotp($user);
        self::addBearerToken($client, self::reloadUser($user));

        self::requestJsonLd($client, 'PATCH', self::iriOf($user), ['newEmailAddress' => 'changed@example.com', 'oldPassword' => 'password', ProblemResponses::CODE_PROPERTY => '000000']);

        self::assertResponseStatusCodeSame(422);
        $violations = $client->getResponse()->toArray(false)['violations'];
        self::assertSame([[ProblemResponses::CODE_PROPERTY, ProblemResponses::CODE_REQUIRED, 'totp,recovery', ['methods' => ['totp', 'recovery']]]], array_map(static fn (array $violation): array => [$violation['propertyPath'], $violation['code'], $violation['hint'], $violation['payload']], $violations));
        self::assertNull(self::reloadUser($user)->getNewEmailAddress());
        self::assertNoEmailSent();
    }

    public function test_a_second_factor_is_used_once_so_a_second_write_with_it_is_refused_and_changes_nothing(): void
    {
        $client = static::createClient();
        $user = self::createUser(['ROLE_USER']);
        $secret = self::enableTotp($user)['secret'];
        self::addBearerToken($client, self::reloadUser($user));
        $code = self::totpCode($secret);

        self::requestJsonLd($client, 'PATCH', self::iriOf($user), ['newEmailAddress' => 'first@example.com', 'oldPassword' => 'password', ProblemResponses::CODE_PROPERTY => $code]);
        self::assertResponseIsSuccessful();
        self::requestJsonLd($client, 'PATCH', self::iriOf($user), ['newEmailAddress' => 'second@example.com', 'oldPassword' => 'password', ProblemResponses::CODE_PROPERTY => $code]);

        self::assertResponseStatusCodeSame(422);
        self::assertSame([ProblemResponses::CODE_PROPERTY], array_column($client->getResponse()->toArray(false)['violations'], 'propertyPath'));
        self::assertSame('first@example.com', self::reloadUser($user)->getNewEmailAddress());
    }

    public function test_changing_the_email_address_of_a_user_without_two_factor_needs_only_the_password(): void
    {
        $client = static::createClient();
        $user = self::createUser(['ROLE_USER']);
        self::addBearerToken($client, self::reloadUser($user));

        self::requestJsonLd($client, 'PATCH', self::iriOf($user), ['newEmailAddress' => 'changed@example.com', 'oldPassword' => 'password']);

        self::assertResponseIsSuccessful();
    }

    public function test_the_step_up_is_the_acting_users_second_factor(): void
    {
        $client = static::createClient();
        $admin = self::createUser(['ROLE_USER_ADMIN'], 'user_admin', 'user_admin@example.com');
        $secret = self::enableTotp($admin)['secret'];
        $user = self::createUser(['ROLE_USER']);
        self::addBearerToken($client, self::reloadUser($admin));

        self::requestJsonLd($client, 'PATCH', self::iriOf($user), ['newEmailAddress' => 'changed@example.com', 'oldPassword' => 'password']);
        self::assertResponseStatusCodeSame(422);
        self::assertSame(ProblemResponses::CODE_PROPERTY, $client->getResponse()->toArray(false)['violations'][0]['propertyPath']);

        self::requestJsonLd($client, 'PATCH', self::iriOf($user), ['newEmailAddress' => 'changed@example.com', 'oldPassword' => 'password', ProblemResponses::CODE_PROPERTY => self::totpCode($secret)]);
        self::assertResponseIsSuccessful();
    }

    public function test_changing_roles_needs_no_second_factor(): void
    {
        $client = static::createClient();
        $admin = self::createUser(['ROLE_SUPER_ADMIN'], 'root', 'root@example.com');
        self::enableTotp($admin);
        $user = self::createUser(['ROLE_USER']);
        self::addBearerToken($client, self::reloadUser($admin));

        self::requestJsonLd($client, 'PATCH', self::iriOf($user), ['roles' => ['ROLE_USER', 'ROLE_CMS_ADMIN']]);

        self::assertResponseIsSuccessful();
    }

    public function test_the_user_and_user_admins_see_whether_two_factor_is_on(): void
    {
        $client = static::createClient();
        $user = self::createUser(['ROLE_USER']);
        self::enableTotp($user);
        self::addBearerToken($client, self::reloadUser($user));

        $client->request('GET', self::BASE . '/me');
        self::assertTrue($client->getResponse()->toArray()['twoFactorEnabled']);
        self::assertSame(['totp', 'recovery'], $client->getResponse()->toArray()['twoFactorMethods']);

        self::addBearerToken($client, self::createUser(['ROLE_USER_ADMIN'], 'user_admin', 'user_admin@example.com'));
        $client->request('GET', self::BASE . self::iriOf($user));
        self::assertTrue($client->getResponse()->toArray()['twoFactorEnabled']);
        $client->request('GET', self::BASE . '/me');
        self::assertFalse($client->getResponse()->toArray()['twoFactorEnabled']);
        self::assertSame([], $client->getResponse()->toArray()['twoFactorMethods']);
        self::assertStringNotContainsString('twoFactorSecret', $client->getResponse()->getContent());
        self::assertStringNotContainsString('twoFactorStamp', $client->getResponse()->getContent());
    }

    #[DataProvider('userCounts')]
    public function test_the_user_list_looks_up_two_factor_methods_in_a_constant_number_of_queries(int $users): void
    {
        $client = static::createClient();
        for ($i = 0; $i < $users; ++$i) {
            self::enableTotp(self::createUser(['ROLE_USER'], 'user' . $i, 'user' . $i . '@example.com'));
        }
        self::addBearerToken($client, self::createUser(['ROLE_USER_ADMIN'], 'user_admin', 'user_admin@example.com'));
        static::rebootKernel();
        QueryCountingMiddleware::reset();

        $client->request('GET', self::BASE . '/users');

        self::assertResponseIsSuccessful();
        $methods = array_column(array_filter($client->getResponse()->toArray()['member'], static fn (array $user): bool => $user['twoFactorEnabled']), 'twoFactorMethods');
        self::assertSame(array_fill(0, $users, ['totp', 'recovery']), $methods);
        $manager = static::getEntityManager();
        foreach ([TwoFactorRecoveryCode::class, TwoFactorPasskey::class] as $class) {
            $queries = QueryCountingMiddleware::queriesOnTable($manager->getClassMetadata($class)->getTableName());
            self::assertCount(1, $queries, implode("\n", $queries));
        }
    }

    /**
     * @return iterable<string, array{int}>
     */
    public static function userCounts(): iterable
    {
        yield 'two users with two-factor' => [2];
        yield 'six users with two-factor' => [6];
    }

    public function test_a_user_admin_resets_a_users_two_factor(): void
    {
        $client = static::createClient();
        $user = self::createUser(['ROLE_USER']);
        $secret = self::enableTotp($user)['secret'];
        self::signIn($client);
        self::postJson($client, '/2fa/verify', ['code' => self::totpCode($secret)]);
        self::assertSame(1, self::refreshSessions($user));
        self::addBearerToken($client, self::createUser(['ROLE_USER_ADMIN'], 'user_admin', 'user_admin@example.com'));

        self::postJson($client, '/2fa/reset/' . $user->getId());

        self::assertResponseStatusCodeSame(204);
        self::assertFalse(self::reloadUser($user)->isTwoFactorEnabled());
        self::assertSame(0, self::refreshSessions($user));
        self::assertSame('Two-factor sign-in has been reset', self::assertTemplatedEmailSentTo('user@example.com')->getSubject());
        self::assertSame(['user@example.com', 'user_admin@example.com'], array_map(static fn ($email): string => (string) $email->getHeaders()->get('to')?->getBodyAsString(), self::sentTemplatedEmails()));
        self::assertLogged('a notice of the reset', static fn (LogRecord $record): bool => Level::Notice === $record->level && str_contains($record->message, 'reset'));
    }

    public function test_only_a_user_admin_who_can_manage_the_user_can_reset_it(): void
    {
        $client = static::createClient();
        $admin = self::createUser(['ROLE_ADMIN'], 'admin', 'admin@example.com');
        self::enableTotp($admin);

        self::addBearerToken($client, self::createUser(['ROLE_CMS_ADMIN'], 'cms_admin', 'cms@example.com'));
        self::postJson($client, '/2fa/reset/' . $admin->getId());
        self::assertResponseStatusCodeSame(403);

        self::addBearerToken($client, self::createUser(['ROLE_USER_ADMIN'], 'user_admin', 'user_admin@example.com'));
        self::postJson($client, '/2fa/reset/' . $admin->getId());
        self::assertResponseStatusCodeSame(403);
        self::assertTrue(self::reloadUser($admin)->isTwoFactorEnabled());

        $client->getKernelBrowser()->setServerParameter('HTTP_AUTHORIZATION', '');
        self::postJson($client, '/2fa/reset/' . $admin->getId());
        self::assertResponseStatusCodeSame(401);
    }

    public function test_a_user_admin_cannot_reset_their_own_two_factor(): void
    {
        $client = static::createClient();
        $admin = self::createUser(['ROLE_USER_ADMIN'], 'user_admin', 'user_admin@example.com');
        self::enableTotp($admin);
        self::addBearerToken($client, self::reloadUser($admin));

        self::postJson($client, '/2fa/reset/' . $admin->getId(), ['password' => 'password']);

        self::assertResponseStatusCodeSame(403);
        self::assertSame('use_disable', $client->getResponse()->toArray(false)['reason']);
        self::assertTrue(self::reloadUser($admin)->isTwoFactorEnabled());
    }

    public function test_a_user_admin_with_two_factor_resets_with_their_password_and_second_factor(): void
    {
        $client = static::createClient();
        $admin = self::createUser(['ROLE_USER_ADMIN'], 'user_admin', 'user_admin@example.com');
        $secret = self::enableTotp($admin)['secret'];
        $user = self::createUser(['ROLE_USER']);
        self::enableTotp($user);
        self::addBearerToken($client, self::reloadUser($admin));

        self::postJson($client, '/2fa/reset/' . $user->getId());
        self::assertResponseStatusCodeSame(422);
        self::assertSame('password', $client->getResponse()->toArray(false)['violations'][0]['propertyPath']);

        self::postJson($client, '/2fa/reset/' . $user->getId(), ['password' => 'password']);
        self::assertResponseStatusCodeSame(422);
        $violation = $client->getResponse()->toArray(false)['violations'][0];
        self::assertSame(ProblemResponses::CODE_PROPERTY, $violation['propertyPath']);
        self::assertSame(['methods' => ['totp', 'recovery']], $violation['payload']);
        self::assertTrue(self::reloadUser($user)->isTwoFactorEnabled());

        self::postJson($client, '/2fa/reset/' . $user->getId(), ['password' => 'password', ProblemResponses::CODE_PROPERTY => self::totpCode($secret)]);
        self::assertResponseStatusCodeSame(204);
        self::assertFalse(self::reloadUser($user)->isTwoFactorEnabled());
    }

    /**
     * @param array<string, string> $write
     */
    #[DataProvider('ownAccountWrites')]
    public function test_changing_your_own_password_or_email_address_needs_your_password_and_second_factor(array $write): void
    {
        $client = static::createClient();
        $user = self::createUser(['ROLE_SUPER_ADMIN'], 'root', 'root@example.com');
        $secret = self::enableTotp($user)['secret'];
        self::addBearerToken($client, self::reloadUser($user));

        self::requestJsonLd($client, 'PATCH', self::iriOf($user), $write);
        self::assertResponseStatusCodeSame(422);
        self::assertSame(['oldPassword'], array_column($client->getResponse()->toArray(false)['violations'], 'propertyPath'));

        self::requestJsonLd($client, 'PATCH', self::iriOf($user), $write + ['oldPassword' => 'password']);
        self::assertResponseStatusCodeSame(422);
        self::assertSame([ProblemResponses::CODE_PROPERTY], array_column($client->getResponse()->toArray(false)['violations'], 'propertyPath'));

        self::requestJsonLd($client, 'PATCH', self::iriOf($user), $write + ['oldPassword' => 'password', ProblemResponses::CODE_PROPERTY => self::totpCode($secret)]);
        self::assertResponseIsSuccessful();
    }

    /**
     * @return iterable<string, array{array<string, string>}>
     */
    public static function ownAccountWrites(): iterable
    {
        yield 'the password' => [['plainPassword' => bin2hex(random_bytes(8))]];
        yield 'the email address' => [['emailAddress' => 'changed@example.com']];
    }

    public function test_changing_your_own_password_without_two_factor_needs_your_password_refused_as_with_two_factor(): void
    {
        $client = static::createClient();
        $password = bin2hex(random_bytes(8));
        $user = self::createUser(['ROLE_USER'], password: $password);
        $enrolled = self::createUser(['ROLE_USER'], 'enrolled', 'enrolled@example.com');
        self::enableTotp($enrolled);
        $write = ['plainPassword' => bin2hex(random_bytes(8))];

        self::addBearerToken($client, self::reloadUser($enrolled));
        self::requestJsonLd($client, 'PATCH', self::iriOf($enrolled), $write);
        self::assertResponseStatusCodeSame(422);
        $withTwoFactor = $client->getResponse()->toArray(false)['violations'];

        self::addBearerToken($client, self::reloadUser($user));
        self::requestJsonLd($client, 'PATCH', self::iriOf($user), $write);
        self::assertResponseStatusCodeSame(422);
        self::assertSame($withTwoFactor, $client->getResponse()->toArray(false)['violations']);
        self::assertSame(['oldPassword'], array_column($withTwoFactor, 'propertyPath'));

        self::requestJsonLd($client, 'PATCH', self::iriOf($user), $write + ['oldPassword' => $password]);
        self::assertResponseIsSuccessful();
    }

    public function test_a_user_admin_with_two_factor_changes_another_users_password_with_no_step_up(): void
    {
        $client = static::createClient();
        $admin = self::createUser(['ROLE_USER_ADMIN'], 'user_admin', 'user_admin@example.com');
        self::enableTotp($admin);
        $user = self::createUser(['ROLE_USER']);
        self::addBearerToken($client, self::reloadUser($admin));

        self::requestJsonLd($client, 'PATCH', self::iriOf($user), ['plainPassword' => bin2hex(random_bytes(8))]);

        self::assertResponseIsSuccessful();
    }

    /**
     * @param array<string, string> $invalid
     * @param array<string, string> $valid
     */
    #[DataProvider('writesWithAnotherViolation')]
    public function test_a_right_second_factor_beside_another_violation_is_not_spent(array $invalid, array $valid): void
    {
        $client = static::createClient();
        $user = self::createUser(['ROLE_USER']);
        $secret = self::enableTotp($user)['secret'];
        self::addBearerToken($client, self::reloadUser($user));
        $code = self::totpCode($secret);

        self::requestJsonLd($client, 'PATCH', self::iriOf($user), $invalid + ['oldPassword' => 'password', ProblemResponses::CODE_PROPERTY => $code]);
        self::assertResponseStatusCodeSame(422);
        self::assertSame(array_keys($invalid), array_column($client->getResponse()->toArray(false)['violations'], 'propertyPath'));

        self::requestJsonLd($client, 'PATCH', self::iriOf($user), $valid + ['oldPassword' => 'password', ProblemResponses::CODE_PROPERTY => $code]);
        self::assertResponseIsSuccessful();
    }

    /**
     * @return iterable<string, array{array<string, string>, array<string, string>}>
     */
    public static function writesWithAnotherViolation(): iterable
    {
        yield 'a password too short' => [['plainPassword' => 'short'], ['plainPassword' => bin2hex(random_bytes(8))]];
        yield 'a new email address that is not one' => [['newEmailAddress' => 'not an email address'], ['newEmailAddress' => 'changed@example.com']];
    }

    #[DataProvider('bodylessTwoFactorPosts')]
    public function test_a_cross_site_two_factor_post_without_a_json_body_is_refused(string $path): void
    {
        $client = static::createClient();
        $admin = self::createUser(['ROLE_USER_ADMIN'], 'user_admin', 'user_admin@example.com');
        $user = self::createUser(['ROLE_USER']);
        self::enableTotp($user);
        self::addBearerToken($client, self::reloadUser($admin));

        $client->request('POST', self::BASE . str_replace('{id}', (string) $user->getId(), $path), ['headers' => ['Sec-Fetch-Site' => 'cross-site', 'Content-Type' => 'text/plain']]);

        self::assertResponseStatusCodeSame(403);
        self::assertSame('cross_site', $client->getResponse()->toArray(false)['reason']);
        self::assertTrue(self::reloadUser($user)->isTwoFactorEnabled());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function bodylessTwoFactorPosts(): iterable
    {
        foreach (['/2fa/reset/{id}', '/2fa/passkey_options', '/2fa/verify', '/2fa/totp', '/2fa/totp/confirm', '/2fa/disable', '/2fa/recovery_codes', '/2fa/passkeys/options', '/2fa/passkeys', '/2fa/passkeys/{id}/delete'] as $path) {
            yield $path => [$path];
        }
    }

    public function test_a_same_site_reset_without_a_body_is_accepted(): void
    {
        $client = static::createClient();
        $user = self::createUser(['ROLE_USER']);
        self::enableTotp($user);
        self::addBearerToken($client, self::createUser(['ROLE_USER_ADMIN'], 'user_admin', 'user_admin@example.com'));

        $client->request('POST', self::BASE . '/2fa/reset/' . $user->getId(), ['headers' => ['Sec-Fetch-Site' => 'same-site']]);

        self::assertResponseStatusCodeSame(204);
    }

    public function test_the_console_resets_a_locked_out_super_admin(): void
    {
        $user = self::createUser(['ROLE_SUPER_ADMIN'], 'root', 'root@example.com');
        self::enableTotp($user);

        $tester = self::runConsoleCommand(UserResetTwoFactorCommand::NAME, ['username' => 'root']);

        self::assertSame(0, $tester->getStatusCode());
        self::assertFalse(self::reloadUser($user)->isTwoFactorEnabled());
        self::assertSame(1, self::runConsoleCommand(UserResetTwoFactorCommand::NAME, ['username' => 'nobody'])->getStatusCode());
    }

    public function test_a_user_created_on_the_console_has_two_factor_off(): void
    {
        self::runConsoleCommand('silverback:api-components:user:create', ['username' => 'console_user', 'email' => 'console@example.com', 'password' => 'a-long-password']);

        $user = static::getEntityManager()->getRepository(User::class)->findOneBy(['username' => 'console_user']);

        self::assertFalse($user->isTwoFactorEnabled());
        self::assertNull($user->getTwoFactorSecret());
    }
}
