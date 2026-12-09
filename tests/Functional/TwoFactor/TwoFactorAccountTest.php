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
use Silverback\ApiComponentsBundle\Tests\Functional\FunctionalTestCase;
use Silverback\ApiComponentsBundle\Tests\Functional\TestBundle\Doctrine\QueryCountingMiddleware;
use Silverback\ApiComponentsBundle\Tests\Functional\TestBundle\Entity\User;
use Silverback\ApiComponentsBundle\Tests\Functional\Trait\ApiRequestTrait;
use Silverback\ApiComponentsBundle\Tests\Functional\Trait\AuthenticationTrait;
use Silverback\ApiComponentsBundle\Tests\Functional\Trait\ConsoleTrait;
use Silverback\ApiComponentsBundle\Tests\Functional\Trait\EmailTrait;
use Silverback\ApiComponentsBundle\Tests\Functional\Trait\LogRecordsTrait;
use Silverback\ApiComponentsBundle\Tests\Functional\Trait\ResourceTrait;
use Silverback\ApiComponentsBundle\TwoFactor\Entity\TwoFactorPasskey;
use Silverback\ApiComponentsBundle\TwoFactor\Entity\TwoFactorRecoveryCode;
use Silverback\ApiComponentsBundle\TwoFactor\TwoFactorResponses;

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
        self::assertSame(TwoFactorResponses::CODE_PROPERTY, $violation['propertyPath']);
        self::assertSame(TwoFactorResponses::CODE_REQUIRED, $violation['code']);
        self::assertSame('totp,recovery', $violation['hint']);
        self::assertSame(['methods' => ['totp', 'recovery']], $violation['payload']);

        self::requestJsonLd($client, 'PATCH', self::iriOf($user), ['newEmailAddress' => 'changed@example.com', 'oldPassword' => 'password', TwoFactorResponses::CODE_PROPERTY => self::totpCode($secret)]);
        self::assertResponseIsSuccessful();
        self::assertSame('changed@example.com', $client->getResponse()->toArray()['newEmailAddress']);
    }

    public function test_the_last_super_admin_changes_their_email_address_with_a_second_factor_counted_outside_the_write_transaction(): void
    {
        $client = static::createClient();
        $user = self::createUser(['ROLE_SUPER_ADMIN'], 'super_admin', 'super@example.com');
        $secret = self::enableTotp($user)['secret'];
        self::addBearerToken($client, self::reloadUser($user));

        self::requestJsonLd($client, 'PATCH', self::iriOf($user), ['newEmailAddress' => 'changed@example.com', 'oldPassword' => 'password', TwoFactorResponses::CODE_PROPERTY => 'WRONGCODE0']);
        self::assertResponseStatusCodeSame(422);
        self::requestJsonLd($client, 'PATCH', self::iriOf($user), ['newEmailAddress' => 'changed@example.com', 'oldPassword' => 'password', TwoFactorResponses::CODE_PROPERTY => self::totpCode($secret)]);

        self::assertResponseIsSuccessful();
        self::assertSame('changed@example.com', self::reloadUser($user)->getNewEmailAddress());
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
        self::assertSame(TwoFactorResponses::CODE_PROPERTY, $client->getResponse()->toArray(false)['violations'][0]['propertyPath']);

        self::requestJsonLd($client, 'PATCH', self::iriOf($user), ['newEmailAddress' => 'changed@example.com', 'oldPassword' => 'password', TwoFactorResponses::CODE_PROPERTY => self::totpCode($secret)]);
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
        self::assertSame('Two-factor sign-in has been reset', self::assertOneTemplatedEmailSentTo('user@example.com')->getSubject());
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
