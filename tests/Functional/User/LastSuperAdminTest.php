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

use PHPUnit\Framework\Attributes\DataProvider;
use Silverback\ApiComponentsBundle\Tests\Functional\FunctionalTestCase;
use Silverback\ApiComponentsBundle\Tests\Functional\TestBundle\Doctrine\BeforeTransactionCallback;
use Silverback\ApiComponentsBundle\Tests\Functional\TestBundle\Entity\User;

final class LastSuperAdminTest extends FunctionalTestCase
{
    use UserTrait;

    private const string MESSAGE = 'This is the last super admin account.';

    /**
     * @return iterable<string, array{string, array<string, mixed>|null, string}>
     */
    public static function writesThatRemoveASuperAdmin(): iterable
    {
        yield 'a delete' => ['DELETE', null, ''];
        yield 'a patch that disables' => ['PATCH', ['enabled' => false], 'enabled'];
        yield 'a patch that demotes' => ['PATCH', ['roles' => ['ROLE_ADMIN', 'ROLE_USER_ADMIN']], 'roles'];
        yield 'a put that disables' => ['PUT', ['enabled' => false], 'enabled'];
        yield 'a put that demotes' => ['PUT', ['roles' => ['ROLE_USER']], 'roles'];
    }

    /**
     * @param array<string, mixed>|null $body
     */
    #[DataProvider('writesThatRemoveASuperAdmin')]
    public function test_the_last_super_admin_cannot_remove_themselves(string $method, ?array $body, string $propertyPath): void
    {
        $client = static::createClient();
        $self = self::loginAsSuperAdmin($client);
        self::createUserWithRole('user_admin', self::generatedSecret(), 'ROLE_USER_ADMIN', 'user.admin@example.com');

        self::requestJsonLd($client, $method, self::iriOf($self), $body);

        self::assertRefusedAsLastSuperAdmin($propertyPath);
        self::assertStillActiveSuperAdmin('new_user');
    }

    /**
     * @param array<string, mixed>|null $body
     */
    #[DataProvider('writesThatRemoveASuperAdmin')]
    public function test_a_super_admin_can_be_removed_while_another_is_left(string $method, ?array $body, string $propertyPath): void
    {
        $client = static::createClient();
        self::loginAsSuperAdmin($client);
        $other = self::createUserWithRole('other_user', self::generatedSecret(), 'ROLE_SUPER_ADMIN', 'other@example.com');

        self::requestJsonLd($client, $method, self::iriOf($other), $body);

        self::assertResponseIsSuccessful();
        $stored = self::findUserByUsername('other_user');
        match ($propertyPath) {
            'enabled' => self::assertFalse($stored?->isEnabled()),
            'roles' => self::assertSame($body['roles'] ?? null, $stored?->getRoles()),
            default => self::assertNull($stored),
        };
    }

    /**
     * @param array<string, mixed>|null $body
     */
    #[DataProvider('writesThatRemoveASuperAdmin')]
    public function test_a_super_admin_disabled_by_another_request_just_before_the_write_does_not_count(string $method, ?array $body, string $propertyPath): void
    {
        $client = static::createClient();
        $self = self::loginAsSuperAdmin($client);
        $other = self::createUserWithRole('other_user', self::generatedSecret(), 'ROLE_SUPER_ADMIN', 'other@example.com');
        $iri = self::iriOf($other);
        BeforeTransactionCallback::once(static function () use ($self): void {
            static::getEntityManager()->createQuery(\sprintf('UPDATE %s u SET u.enabled = false WHERE u.id = :id', User::class))->execute(['id' => (string) $self->getId()]);
        });

        self::requestJsonLd($client, $method, $iri, $body);

        self::assertRefusedAsLastSuperAdmin($propertyPath);
        self::assertStillActiveSuperAdmin('other_user');
    }

    public function test_an_unverified_super_admin_does_not_count_while_unverified_login_is_denied(): void
    {
        $client = static::createClient();
        $self = self::loginAsSuperAdmin($client);
        $other = self::createUserWithRole('other_user', self::generatedSecret(), 'ROLE_SUPER_ADMIN', 'other@example.com');
        self::unverifyEmail($other);

        self::requestJsonLd($client, 'PATCH', self::iriOf($self), ['enabled' => false]);
        self::assertRefusedAsLastSuperAdmin('enabled');

        self::requestJsonLd($client, 'DELETE', self::iriOf($other));
        self::assertResponseStatusCodeSame(204);
    }

    public function test_the_last_super_admin_can_still_be_edited(): void
    {
        $client = static::createClient();
        $self = self::loginAsSuperAdmin($client);

        self::requestJsonLd($client, 'PATCH', self::iriOf($self), ['enabled' => true, 'roles' => ['ROLE_USER', 'ROLE_SUPER_ADMIN']]);

        self::assertResponseStatusCodeSame(200);
        self::assertSame(['ROLE_USER', 'ROLE_SUPER_ADMIN'], self::findUserByUsername('new_user')?->getRoles());
    }

    public function test_a_site_with_no_super_admin_still_manages_its_users(): void
    {
        $client = static::createClient();
        $self = self::loginWithRoles($client, ['ROLE_USER_ADMIN']);

        self::requestJsonLd($client, 'PATCH', self::iriOf($self), ['roles' => ['ROLE_USER']]);

        self::assertResponseStatusCodeSame(200);
        self::assertSame(['ROLE_USER'], self::findUserByUsername('new_user')?->getRoles());
    }

    private static function assertRefusedAsLastSuperAdmin(string $propertyPath): void
    {
        self::assertResponseStatusCodeSame(422);
        self::assertJsonNodeSame('violations[0].propertyPath', $propertyPath);
        self::assertJsonNodeSame('violations[0].message', self::MESSAGE);
        self::assertJsonNodeSame('detail', '' === $propertyPath ? self::MESSAGE : $propertyPath . ': ' . self::MESSAGE);
    }

    private static function assertStillActiveSuperAdmin(string $username): void
    {
        $stored = self::findUserByUsername($username);
        self::assertTrue($stored?->isEnabled());
        self::assertSame(['ROLE_SUPER_ADMIN'], $stored->getRoles());
    }
}
