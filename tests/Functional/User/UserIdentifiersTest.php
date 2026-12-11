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

use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use PHPUnit\Framework\Attributes\DataProvider;
use Silverback\ApiComponentsBundle\Tests\Functional\FunctionalTestCase;

final class UserIdentifiersTest extends FunctionalTestCase
{
    use UserTrait;

    /**
     * @return iterable<string, array{array<string, string>, string, string}>
     */
    public static function refusedChanges(): iterable
    {
        yield 'a username that is another users email address' => [['username' => 'Other@example.com'], 'username', 'Sorry, that user already exists in the database.'];
        yield 'an email address that is another users username' => [['emailAddress' => 'Name@example.com'], 'emailAddress', 'Sorry, that email address already exists in the database.'];
        yield 'a new email address that is another users username' => [['newEmailAddress' => 'Name@example.com', 'oldPassword' => 'password'], 'newEmailAddress', 'Someone else is already registered with that email address.'];
    }

    /**
     * @param array<string, string> $body
     */
    #[DataProvider('refusedChanges')]
    public function test_a_changed_identifier_that_belongs_to_another_user_is_refused_on_its_field(array $body, string $propertyPath, string $message): void
    {
        $client = static::createClient();
        self::loginAsSuperAdmin($client);
        self::createUserWithRole('name@example.com', self::generatedSecret(), 'ROLE_USER', 'other@example.com');
        $user = self::createUserWithRole('subject', self::generatedSecret(), 'ROLE_USER', 'subject@example.com');

        self::requestJsonLd($client, 'PATCH', self::iriOf($user), $body);

        self::assertResponseStatusCodeSame(422);
        self::assertJsonNodeSame('violations[0].propertyPath', $propertyPath);
        self::assertJsonNodeSame('violations[0].message', $message);
        self::assertJsonNodeNotExists('violations[1]');
    }

    /**
     * @return iterable<string, array{array<string, string>, string, string}>
     */
    public static function sameFieldClashesIgnoringCase(): iterable
    {
        yield 'a username in another case' => [['username' => 'Bob'], 'username', 'Sorry, that user already exists in the database.'];
        yield 'a username with surrounding whitespace' => [['username' => ' bob '], 'username', 'Sorry, that user already exists in the database.'];
        yield 'the same username' => [['username' => 'bob'], 'username', 'Sorry, that user already exists in the database.'];
        yield 'an email address in another case' => [['emailAddress' => 'Ann@Example.com'], 'emailAddress', 'Sorry, that email address already exists in the database.'];
        yield 'the same email address' => [['emailAddress' => 'ann@example.com'], 'emailAddress', 'Sorry, that email address already exists in the database.'];
    }

    /**
     * @param array<string, string> $body
     */
    #[DataProvider('sameFieldClashesIgnoringCase')]
    public function test_a_changed_identifier_equal_ignoring_case_to_another_users_same_field_is_refused(array $body, string $propertyPath, string $message): void
    {
        $client = static::createClient();
        self::loginAsSuperAdmin($client);
        self::createUserWithRole('bob', self::generatedSecret(), 'ROLE_USER', 'ann@example.com');
        $user = self::createUserWithRole('subject', self::generatedSecret(), 'ROLE_USER', 'subject@example.com');

        self::requestJsonLd($client, 'PATCH', self::iriOf($user), $body);

        self::assertResponseStatusCodeSame(422);
        self::assertJsonNodeSame('violations[0].propertyPath', $propertyPath);
        self::assertJsonNodeSame('violations[0].message', $message);
        self::assertJsonNodeNotExists('violations[1]');
    }

    /**
     * @param array<string, string> $body
     */
    #[DataProvider('sameFieldClashesIgnoringCase')]
    public function test_a_new_user_whose_identifier_equals_another_users_same_field_ignoring_case_is_refused(array $body, string $propertyPath, string $message): void
    {
        $client = static::createClient();
        self::loginAsSuperAdmin($client);
        self::createUserWithRole('bob', self::generatedSecret(), 'ROLE_USER', 'ann@example.com');

        self::requestJsonLd($client, 'POST', '/users', $body + ['username' => 'new', 'emailAddress' => 'new@example.com', 'plainPassword' => self::generatedSecret()]);

        self::assertResponseStatusCodeSame(422);
        self::assertJsonNodeSame('violations[0].propertyPath', $propertyPath);
        self::assertJsonNodeSame('violations[0].message', $message);
        self::assertJsonNodeNotExists('violations[1]');
    }

    public function test_a_new_email_address_equal_ignoring_case_to_another_users_email_address_is_refused(): void
    {
        $client = static::createClient();
        $password = self::generatedSecret();
        self::createUserWithRole('bob', self::generatedSecret(), 'ROLE_USER', 'ann@example.com');
        $user = self::createUserWithRole('subject', $password, 'ROLE_USER', 'subject@example.com');
        self::requestJsonLd($client, 'POST', '/login', ['username' => 'subject', 'password' => $password]);

        self::requestJsonLd($client, 'PATCH', self::iriOf($user), ['newEmailAddress' => 'Ann@Example.com', 'oldPassword' => $password]);

        self::assertResponseStatusCodeSame(422);
        self::assertJsonNodeSame('violations[0].propertyPath', 'newEmailAddress');
        self::assertJsonNodeSame('violations[0].message', 'Someone else is already registered with that email address.');
        self::assertJsonNodeNotExists('violations[1]');
    }

    public function test_a_user_may_change_the_case_of_their_own_identifiers(): void
    {
        $client = static::createClient();
        self::loginAsSuperAdmin($client);
        $user = self::createUserWithRole('bob', self::generatedSecret(), 'ROLE_USER', 'ann@example.com');

        self::requestJsonLd($client, 'PATCH', self::iriOf($user), ['username' => 'Bob', 'emailAddress' => 'Ann@Example.com']);

        self::assertResponseStatusCodeSame(200);
    }

    public function test_a_taken_username_that_is_also_the_same_users_email_address_is_one_violation(): void
    {
        $client = static::createClient();
        self::loginAsSuperAdmin($client);
        self::createUserWithRole('same@example.com', self::generatedSecret(), 'ROLE_USER', 'same@example.com');

        self::requestJsonLd($client, 'POST', '/users', ['username' => 'same@example.com', 'emailAddress' => 'new@example.com', 'plainPassword' => self::generatedSecret()]);

        self::assertResponseStatusCodeSame(422);
        self::assertJsonNodeSame('violations[0].propertyPath', 'username');
        self::assertJsonNodeNotExists('violations[1]');
    }

    public function test_a_users_username_may_be_their_own_email_address(): void
    {
        $client = static::createClient();
        self::loginAsSuperAdmin($client);
        $user = self::createUserWithRole('subject', self::generatedSecret(), 'ROLE_USER', 'subject@example.com');

        self::requestJsonLd($client, 'PATCH', self::iriOf($user), ['username' => 'subject@example.com']);
        self::assertResponseStatusCodeSame(200);

        self::requestJsonLd($client, 'POST', '/users', ['username' => 'new@example.com', 'emailAddress' => 'new@example.com', 'plainPassword' => self::generatedSecret()]);
        self::assertResponseStatusCodeSame(201);
    }

    public function test_a_stored_clash_never_blocks_another_edit_of_either_user(): void
    {
        $client = static::createClient();
        self::loginAsSuperAdmin($client);
        $first = self::createUserWithRole('clash@example.com', self::generatedSecret(), 'ROLE_USER', 'first@example.com');
        $second = self::createUserWithRole('second', self::generatedSecret(), 'ROLE_USER', 'clash@example.com');

        foreach ([$first, $second] as $user) {
            self::requestJsonLd($client, 'PATCH', self::iriOf($user), ['enabled' => false, 'username' => $user->getUsername(), 'emailAddress' => $user->getEmailAddress()]);
            self::assertResponseStatusCodeSame(200);
        }
    }

    public function test_a_stored_clash_leaves_both_users_signed_in_as_themselves(): void
    {
        $client = static::createClient();
        $firstPassword = self::generatedSecret();
        $secondPassword = self::generatedSecret();
        self::createUserWithRole('clash@example.com', $firstPassword, 'ROLE_USER', 'first@example.com');
        self::createUserWithRole('second', $secondPassword, 'ROLE_USER', 'clash@example.com');

        foreach (['clash@example.com' => $firstPassword, 'second' => $secondPassword] as $username => $password) {
            self::requestJsonLd($client, 'POST', '/login', ['username' => $username, 'password' => $password]);
            self::assertResponseIsSuccessful();
            self::requestJsonLd($client, 'GET', '/me');
            self::assertResponseStatusCodeSame(200);
            self::assertJsonNodeSame('username', $username);
        }
    }

    /**
     * @return iterable<string, array{string, string, string, string}>
     */
    public static function exactDuplicates(): iterable
    {
        yield 'the same username' => ['taken', 'first@example.com', 'taken', 'second@example.com'];
        yield 'the same email address' => ['first', 'taken@example.com', 'second', 'taken@example.com'];
    }

    #[DataProvider('exactDuplicates')]
    public function test_the_database_refuses_an_exact_duplicate_written_around_validation(string $firstUsername, string $firstEmailAddress, string $secondUsername, string $secondEmailAddress): void
    {
        self::createUserWithRole($firstUsername, self::generatedSecret(), 'ROLE_USER', $firstEmailAddress);

        $this->expectException(UniqueConstraintViolationException::class);
        self::createUserWithRole($secondUsername, self::generatedSecret(), 'ROLE_USER', $secondEmailAddress);
    }
}
