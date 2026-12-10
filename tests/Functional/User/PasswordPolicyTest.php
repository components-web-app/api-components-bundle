<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Tests\Functional\User;

use ApiPlatform\Test\Client;
use Monolog\LogRecord;
use Silverback\ApiComponentsBundle\Factory\User\UserFactory;
use Silverback\ApiComponentsBundle\Tests\Functional\FunctionalTestCase;
use Silverback\ApiComponentsBundle\Tests\Functional\MockClientCallback;
use Silverback\ApiComponentsBundle\Tests\Functional\Trait\ConsoleTrait;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Validator\Constraints\Length;
use Symfony\Component\Validator\Constraints\NotCompromisedPassword;

final class PasswordPolicyTest extends FunctionalTestCase
{
    use ConsoleTrait;
    use UserTrait;

    private static ?string $breached = null;

    public function test_a_new_password_needs_fifteen_characters(): void
    {
        $client = static::createClient();
        self::loginAsSuperAdmin($client);

        self::createUserThroughTheApi($client, 'short_user', str_repeat('a', 14));
        self::assertResponseStatusCodeSame(422);
        self::assertJsonNodeSame('violations[0].propertyPath', 'plainPassword');
        self::assertJsonNodeSame('violations[0].code', Length::TOO_SHORT_ERROR);
        self::assertJsonNodeSame('violations[0].message', 'Use at least 15 characters.');

        self::createUserThroughTheApi($client, 'long_enough_user', str_repeat('a', 15));
        self::assertResponseStatusCodeSame(201);
    }

    public function test_a_password_found_in_a_breach_is_refused_and_only_a_hash_prefix_is_sent(): void
    {
        $client = static::createClient();
        self::loginAsSuperAdmin($client);
        MockClientCallback::breachPassword(self::breached());

        self::createUserThroughTheApi($client, 'breached_user', self::breached());

        self::assertResponseStatusCodeSame(422);
        self::assertJsonNodeSame('violations[0].code', NotCompromisedPassword::COMPROMISED_PASSWORD_ERROR);
        self::assertSame([MockClientCallback::BREACH_RANGE_URL . substr(strtoupper(sha1(self::breached())), 0, 5)], MockClientCallback::breachRequests());
    }

    public function test_an_unreachable_breach_check_lets_the_password_through_and_is_logged(): void
    {
        $client = static::createClient();
        self::loginAsSuperAdmin($client);
        MockClientCallback::breachPassword(self::breached());
        MockClientCallback::setBreachServiceDown(true);

        self::createUserThroughTheApi($client, 'breached_user', self::breached());

        self::assertResponseStatusCodeSame(201);
        self::assertLogged('a skipped breach check', static fn (LogRecord $record): bool => 'WARNING' === $record->level->getName() && str_starts_with($record->message, 'The breached password check could not be made'));
    }

    public function test_with_the_breach_check_off_no_request_is_made(): void
    {
        static::bootKernel(['bundleConfig' => ['user' => ['password_policy' => ['not_compromised' => false]]]]);
        $client = static::createClient();
        self::loginAsSuperAdmin($client);
        MockClientCallback::breachPassword(self::breached());

        self::createUserThroughTheApi($client, 'breached_user', self::breached());

        self::assertResponseStatusCodeSame(201);
        self::assertSame([], MockClientCallback::breachRequests());
    }

    public function test_a_password_reset_is_held_to_the_policy(): void
    {
        $client = static::createClient();
        $token = self::generatedSecret();
        $user = self::createUserWithRole('username', self::generatedSecret(), 'ROLE_USER');
        self::givePasswordResetToken($user, $token, 'now');
        MockClientCallback::breachPassword(self::breached());

        self::requestJsonLd($client, 'POST', '/component/forms/password_reset/submit', ['password_update' => ['username' => 'username', 'plainNewPasswordConfirmationToken' => $token, 'plainPassword' => ['first' => self::breached(), 'second' => self::breached()]]], ['referer' => 'http://www.website.com']);

        self::assertResponseStatusCodeSame(422);
        self::assertNoEmailSent();
        $errors = self::fieldErrors($client->getResponse()->toArray(false)['formView']);
        self::assertSame([[[(new NotCompromisedPassword())->message], [NotCompromisedPassword::COMPROMISED_PASSWORD_ERROR]]], $errors);
    }

    /**
     * @param array<string, mixed> $view
     *
     * @return list<array{list<string>, list<?string>}>
     */
    private static function fieldErrors(array $view): array
    {
        $found = [] === ($view['vars']['errors'] ?? []) ? [] : [[$view['vars']['errors'], $view['vars']['errorCodes']]];
        foreach ($view['children'] ?? [] as $child) {
            $found = [...$found, ...self::fieldErrors($child)];
        }

        return $found;
    }

    public function test_the_console_creates_a_user_with_a_password_outside_the_policy_and_warns(): void
    {
        static::bootKernel();
        $short = substr(self::generatedSecret(), 0, 6);

        $tester = self::runConsoleCommand('silverback:api-components:user:create', ['username' => 'console_user', 'email' => 'console@example.com', 'password' => $short]);

        self::assertSame(Command::SUCCESS, $tester->getStatusCode());
        self::assertStringContainsString('This password does not meet the password policy: Use at least 15 characters.', $tester->getDisplay());
        self::assertSame(1, self::countUsersWithUsername('console_user'));
    }

    public function test_the_console_says_nothing_for_a_password_within_the_policy(): void
    {
        static::bootKernel();

        $tester = self::runConsoleCommand('silverback:api-components:user:create', ['username' => 'console_user', 'email' => 'console@example.com', 'password' => self::generatedSecret()]);

        self::assertSame(Command::SUCCESS, $tester->getStatusCode());
        self::assertStringNotContainsString('password policy', $tester->getDisplay());
    }

    public function test_the_user_factory_used_by_fixtures_creates_a_user_with_any_password(): void
    {
        static::bootKernel();
        $short = substr(self::generatedSecret(), 0, 5);

        static::getContainer()->get(UserFactory::class)->create('demo_user', $short, 'demo@example.com', superAdmin: true);

        self::assertSame(1, self::countUsersWithUsername('demo_user'));
        self::assertPasswordIs($short, 'demo_user');
        self::assertSame([], MockClientCallback::breachRequests());
    }

    public function test_an_existing_short_password_still_signs_in(): void
    {
        $client = static::createClient();
        $short = substr(self::generatedSecret(), 0, 6);
        self::createUserWithRole('old_user', $short, 'ROLE_USER');

        $client->request('POST', '/login', ['json' => ['username' => 'old_user', 'password' => $short]]);

        self::assertResponseStatusCodeSame(204);
    }

    public function test_a_password_stored_under_the_old_twelve_character_minimum_still_signs_in(): void
    {
        $client = static::createClient();
        $stored = substr(self::generatedSecret(), 0, 12);
        self::createUserWithRole('twelve_user', $stored, 'ROLE_USER');

        $client->request('POST', '/login', ['json' => ['username' => 'twelve_user', 'password' => $stored]]);

        self::assertResponseStatusCodeSame(204);
    }

    public function test_the_policy_is_public_and_cacheable(): void
    {
        $client = static::createClient();

        $response = $client->request('GET', '/_/password_policy');

        self::assertResponseStatusCodeSame(200);
        self::assertSame(['minLength' => 15, 'maxLength' => 4096, 'notCompromised' => true], $response->toArray());
        self::assertResponseHeaderSame('Cache-Control', 'max-age=300, public, s-maxage=300');
    }

    private static function createUserThroughTheApi(Client $client, string $username, string $password): void
    {
        self::requestJsonLd($client, 'POST', '/users', ['username' => $username, 'emailAddress' => $username . '@example.com', 'plainPassword' => $password]);
    }

    private static function breached(): string
    {
        return self::$breached ??= bin2hex(random_bytes(10));
    }
}
