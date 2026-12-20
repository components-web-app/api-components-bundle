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

use Cwa\ApiBundle\Helper\AuditLog\AuditLog;
use Cwa\ApiBundle\Helper\AuditLog\AuditLogRecord;
use Cwa\ApiBundle\Tests\Functional\FunctionalTestCase;
use Cwa\ApiBundle\Tests\Functional\Trait\AuditLogTrait;
use Cwa\ApiBundle\Tests\Functional\Trait\AuthenticationTrait;
use Cwa\ApiBundle\Tests\Functional\Trait\ResourceTrait;
use PHPUnit\Framework\Attributes\DataProvider;

final class AuditLogEndpointTest extends FunctionalTestCase
{
    use AuditLogTrait;
    use AuthenticationTrait;
    use ResourceTrait;

    public function test_a_user_admin_reads_the_newest_entries_first_privately(): void
    {
        $client = static::createClient();
        $admin = self::loginWithRoles($client, ['ROLE_USER_ADMIN']);
        self::write(new AuditLogRecord(AuditLog::SIGN_IN, actorId: (string) $admin->getId(), actorUsername: 'new_user', targetIri: self::iriOf($admin), targetType: 'User', clientAddress: '192.0.2.10', userAgent: 'Browser', targetLabel: 'new_user', source: AuditLog::SOURCE_USER));
        self::write(new AuditLogRecord(AuditLog::SIGN_OUT, actorId: (string) $admin->getId(), actorUsername: 'new_user'));

        $response = $client->request('GET', '/_/audit_log_entries');

        self::assertResponseStatusCodeSame(200);
        self::assertResponseHeaderSame('Cache-Control', 'no-store, private');
        $body = $response->toArray();
        self::assertSame('/_/audit_log_entries', $body['@id']);
        self::assertSame('AuditLog', $body['@type']);
        self::assertSame(50, $body['itemsPerPage']);
        self::assertSame(1, $body['page']);
        self::assertSame(['sign_out', 'sign_in'], \array_slice(array_column($body['entries'], 'event'), 0, 2));
        $signIn = $body['entries'][1];
        self::assertSame(['@id' => self::iriOf($admin), 'username' => 'new_user'], $signIn['actor']);
        self::assertSame(['@id' => self::iriOf($admin), 'type' => 'User', 'label' => 'new_user'], $signIn['target']);
        self::assertSame('user', $signIn['source']);
        self::assertSame('192.0.2.10', $signIn['clientAddress']);
        self::assertSame('Browser', $signIn['userAgent']);
        self::assertSame('success', $signIn['outcome']);
        self::assertMatchesRegularExpression('/\A\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}[+-]\d{2}:\d{2}\z/', $signIn['createdAt']);
    }

    /**
     * @return iterable<string, array{list<string>, int}>
     */
    public static function callers(): iterable
    {
        yield 'a user admin' => [['ROLE_USER_ADMIN'], 200];
        yield 'a super admin' => [['ROLE_SUPER_ADMIN'], 200];
        yield 'an admin' => [['ROLE_ADMIN'], 403];
        yield 'a cms admin' => [['ROLE_CMS_ADMIN'], 403];
        yield 'a plain user' => [['ROLE_USER'], 403];
    }

    /**
     * @param list<string> $roles
     */
    #[DataProvider('callers')]
    public function test_only_a_user_admin_reads_the_audit_log(array $roles, int $status): void
    {
        $client = static::createClient();
        self::loginWithRoles($client, $roles);

        $client->request('GET', '/_/audit_log_entries');

        self::assertResponseStatusCodeSame($status);
    }

    public function test_an_anonymous_caller_is_refused(): void
    {
        $client = static::createClient();

        $client->request('GET', '/_/audit_log_entries');

        self::assertResponseStatusCodeSame(401);
    }

    public function test_the_filters_narrow_the_list(): void
    {
        $client = static::createClient();
        $admin = self::loginWithRoles($client, ['ROLE_USER_ADMIN']);
        self::deleteAuditRows();
        self::write(new AuditLogRecord(AuditLog::SIGN_IN, actorId: (string) $admin->getId(), targetIri: '/users/a'));
        self::write(new AuditLogRecord(AuditLog::SIGN_IN, AuditLog::FAILURE, targetIri: '/users/b'));
        self::write(new AuditLogRecord(AuditLog::PASSWORD_CHANGED, actorId: (string) $admin->getId(), targetIri: '/users/b'));

        $events = static fn (string $query): array => array_column($client->request('GET', '/_/audit_log_entries?' . $query)->toArray()['entries'], 'event');

        self::assertSame(['password_changed', 'sign_in'], $events('actor=' . urlencode(self::iriOf($admin))));
        self::assertSame(['sign_in', 'sign_in'], $events('event=sign_in'));
        self::assertSame(['password_changed', 'sign_in'], $events('target=' . urlencode('/users/b')));
        self::assertSame(['sign_in'], $events('outcome=failure'));
        self::assertSame([], $events('createdAt[before]=2000-01-01T00:00:00Z'));
        self::assertCount(3, $events('createdAt[after]=2000-01-01T00:00:00Z'));
    }

    public function test_a_list_of_values_an_excluded_value_and_a_search_narrow_the_list_and_its_counts_alike(): void
    {
        $client = static::createClient();
        $admin = self::loginWithRoles($client, ['ROLE_USER_ADMIN']);
        self::deleteAuditRows();
        self::write(new AuditLogRecord(AuditLog::SIGN_IN, AuditLog::FAILURE, clientAddress: '203.0.113.77', userAgent: 'Firefox'));
        self::write(new AuditLogRecord(AuditLog::SIGN_IN, actorId: (string) $admin->getId(), actorUsername: 'new_user', userAgent: 'Firefox'));
        self::write(new AuditLogRecord(AuditLog::SIGN_OUT, actorId: (string) $admin->getId(), actorUsername: 'new_user', userAgent: 'Firefox'));
        self::write(new AuditLogRecord(AuditLog::PASSWORD_CHANGED, userAgent: 'Chrome'));
        $query = 'event[]=sign_in&event[]=sign_out&not[clientAddress][]=203.0.113.77&q=firefox';

        self::assertSame(['sign_out', 'sign_in'], array_column($client->request('GET', '/_/audit_log_entries?' . $query)->toArray()['entries'], 'event'));

        $response = $client->request('GET', '/_/audit_log_entries/counts?buckets=1&' . $query);
        self::assertResponseStatusCodeSame(200);
        self::assertResponseHeaderSame('Cache-Control', 'no-store, private');
        $counts = $response->toArray();
        self::assertSame(['/_/audit_log_entries/counts', 'AuditLogCounts', 2, 0], [$counts['@id'], $counts['@type'], $counts['totalItems'], $counts['failures']]);
        self::assertSame([2], array_column($counts['buckets'], 'success'));
        self::assertSame([['value' => self::iriOf($admin), 'label' => 'new_user', 'count' => 2]], $counts['values']['actor']);
    }

    public function test_bad_counts_queries_and_callers_are_refused(): void
    {
        $client = static::createClient();
        self::assertSame(401, $client->request('GET', '/_/audit_log_entries/counts')->getStatusCode());
        self::loginWithRoles($client, ['ROLE_USER_ADMIN']);

        self::assertSame('buckets', $client->request('GET', '/_/audit_log_entries/counts?buckets=61')->toArray(false)['parameter']);
        self::assertResponseStatusCodeSame(400);
        self::assertSame('event', $client->request('GET', '/_/audit_log_entries/counts?event=coffee')->toArray(false)['parameter']);
    }

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function badQueries(): iterable
    {
        yield 'a page of zero' => ['page=0', 'page', 'page must be an integer from 1 to 999999.'];
        yield 'an unknown event' => ['event=coffee', 'event', 'event must be one of'];
        yield 'an unknown outcome' => ['outcome=maybe', 'outcome', 'outcome must be one of success, failure.'];
        yield 'an actor that is not a user' => ['actor=/_/pages/1', 'actor', 'actor must be the IRI of a user.'];
        yield 'a date that is not RFC 3339' => ['createdAt[after]=yesterday', 'createdAt[after]', 'createdAt[after] must be an RFC 3339 date and time.'];
        yield 'an unknown date bound' => ['createdAt[on]=2026-01-01T00:00:00Z', 'createdAt', 'createdAt takes only after and before.'];
        yield 'an unknown value in a list' => ['not[source][]=robot', 'not[source]', 'not[source] must be one of'];
        yield 'a date bound given twice' => ['createdAt[before][]=2026-01-01T00:00:00Z', 'createdAt[before]', 'createdAt[before] must be a single value.'];
    }

    #[DataProvider('badQueries')]
    public function test_a_bad_filter_is_a_problem_naming_the_parameter_with_debug_off(string $query, string $parameter, string $detail): void
    {
        $client = static::createClient();
        self::assertFalse(static::$kernel->isDebug());
        self::loginWithRoles($client, ['ROLE_USER_ADMIN']);

        $response = $client->request('GET', '/_/audit_log_entries?' . $query);

        self::assertResponseStatusCodeSame(400);
        self::assertResponseHeaderSame('Content-Type', 'application/problem+json');
        self::assertResponseHeaderSame('Cache-Control', 'no-store, private');
        $body = $response->toArray(false);
        self::assertSame([400, 'Bad Request', $parameter], [$body['status'], $body['title'], $body['parameter']]);
        self::assertStringStartsWith($detail, $body['detail']);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function writeMethods(): iterable
    {
        yield 'POST' => ['POST'];
        yield 'PUT' => ['PUT'];
        yield 'PATCH' => ['PATCH'];
        yield 'DELETE' => ['DELETE'];
    }

    #[DataProvider('writeMethods')]
    public function test_the_audit_log_cannot_be_written_through_the_api(string $method): void
    {
        $client = static::createClient();
        self::loginWithRoles($client, ['ROLE_SUPER_ADMIN']);

        $client->request($method, '/_/audit_log_entries', ['json' => []]);

        self::assertResponseStatusCodeSame(405);
    }

    private static function write(AuditLogRecord $record): void
    {
        static::getContainer()->get('cwa_api.audit_log.writer')->write($record);
    }
}
