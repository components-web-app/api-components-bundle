<?php

/*
 * This file is part of the CWA API Bundle
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Cwa\ApiBundle\Tests\Functional\AuditLog;

use Cwa\ApiBundle\Tests\Functional\FunctionalTestCase;
use Cwa\ApiBundle\Tests\Functional\Trait\CookieTrait;
use Cwa\ApiBundle\Tests\Functional\Trait\MercureTrait;
use Cwa\ApiBundle\Tests\Functional\User\UserTrait;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Mercure\Update;

final class AuditLogUpdateTest extends FunctionalTestCase
{
    use CookieTrait;
    use MercureTrait;
    use UserTrait;

    private const string TOPIC = 'http://example.com/_/audit_log_entries';

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function provideRoles(): iterable
    {
        yield 'a user admin' => ['ROLE_USER_ADMIN', true];
        yield 'a super admin' => ['ROLE_SUPER_ADMIN', true];
        yield 'an admin' => ['ROLE_ADMIN', false];
        yield 'a CMS admin' => ['ROLE_CMS_ADMIN', false];
        yield 'a user' => ['ROLE_USER', false];
    }

    #[DataProvider('provideRoles')]
    public function test_a_sign_in_publishes_one_private_update_that_names_nothing_and_only_a_user_admin_may_receive(string $role, bool $isGranted): void
    {
        $client = static::createClient();
        $secret = self::generatedSecret();
        self::createUser([$role], 'new_user', 'user@example.com', $secret);

        $client->request('POST', '/login', ['json' => ['username' => 'new_user', 'password' => $secret]]);

        self::assertResponseIsSuccessful();
        $isGranted ? self::assertMercureCookieGrantsTopic(self::TOPIC) : self::assertMercureCookieDoesNotGrantTopic(self::TOPIC);
        self::assertSame([[[self::TOPIC], '{"@type":"CwaAuditLogUpdate"}', true]], self::auditLogUpdates());
    }

    public function test_a_burst_publishes_one_update(): void
    {
        $client = static::createClient();
        self::createUser(['ROLE_USER'], 'new_user', 'user@example.com', self::generatedSecret());

        for ($i = 0; $i < 3; ++$i) {
            $client->request('POST', '/login', ['json' => ['username' => 'new_user', 'password' => 'wrong']]);
        }

        self::assertCount(1, self::auditLogUpdates());
    }

    public function test_nothing_is_published_or_granted_with_the_realtime_channel_off(): void
    {
        static::bootKernel(['realtimeEnabled' => false]);
        $client = static::createClient();
        $secret = self::generatedSecret();
        self::createUser(['ROLE_USER_ADMIN'], 'new_user', 'user@example.com', $secret);

        $client->request('POST', '/login', ['json' => ['username' => 'new_user', 'password' => $secret]]);

        self::assertResponseIsSuccessful();
        self::assertMercureCookieDoesNotGrantTopic(self::TOPIC);
        self::assertSame([], self::auditLogUpdates());
    }

    /**
     * @return list<array{list<string>, string, bool}>
     */
    private static function auditLogUpdates(): array
    {
        return array_map(static fn (Update $update): array => [$update->getTopics(), $update->getData(), $update->isPrivate()], self::auditLogMercureUpdates());
    }
}
