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

use Cwa\ApiBundle\Action\AuditLog\AuditLogExportAction;
use Cwa\ApiBundle\Helper\AuditLog\AuditLog;
use Cwa\ApiBundle\Helper\AuditLog\AuditLogReader;
use Cwa\ApiBundle\Security\Http\ProblemResponses;
use Cwa\ApiBundle\Tests\Functional\FunctionalTestCase;
use Cwa\ApiBundle\Tests\Functional\Trait\AuditLogTrait;
use Cwa\ApiBundle\Tests\Functional\TwoFactor\TwoFactorTrait;
use Cwa\ApiBundle\Tests\Functional\User\UserTrait;
use Symfony\Component\BrowserKit\Cookie;

final class AuditLogExportTest extends FunctionalTestCase
{
    use AuditLogTrait;
    use TwoFactorTrait;
    use UserTrait;

    private const string PATH = '/_/audit_log_entries/export';

    public function test_a_user_admin_exports_the_matching_entries_with_their_password_and_second_factor_and_it_is_recorded(): void
    {
        $client = static::createClient();
        $secret = self::generatedSecret();
        $user = self::createUser(['ROLE_USER_ADMIN'], 'new_user', 'user@example.com', $secret);
        $twoFactor = self::enableTotp($user);
        $client->getKernelBrowser()->getCookieJar()->set(new Cookie('api_components', self::createToken($user)));
        static::getContainer()->get(AuditLog::class)->record(AuditLog::USER_DELETED, targetIri: '/users/1');
        static::rebootKernel();

        $client->request('POST', self::PATH . '?event=user_deleted', ['json' => ['password' => $secret]]);
        self::assertResponseStatusCodeSame(422);
        self::assertSame([], self::auditRows(AuditLog::AUDIT_LOG_EXPORTED));

        $response = $client->request('POST', self::PATH . '?event=user_deleted', ['json' => ['password' => $secret, ProblemResponses::CODE_PROPERTY => self::totpCode($twoFactor['secret'])]]);

        self::assertResponseIsSuccessful();
        $headers = $response->getHeaders();
        self::assertSame(['no-store, private', 'text/csv; charset=utf-8', 'attachment; filename=security-log-' . gmdate('Y-m-d') . '.csv'], [$headers['cache-control'][0], strtolower($headers['content-type'][0]), $headers['content-disposition'][0]]);
        self::assertArrayNotHasKey('x-cwa-export-truncated', $headers);
        self::assertSame(2, substr_count($response->getContent(), "\r\n"));
        self::assertStringContainsString(',user_deleted,success,', $response->getContent());
        $row = self::assertOneAuditRow(AuditLog::AUDIT_LOG_EXPORTED);
        self::assertSame([strtolower((string) $user->getId()), 'AuditLog', '1', null, 'success'], [$row['actor_id'], $row['target_type'], $row['target_label'], $row['target_iri'], $row['outcome']]);
    }

    public function test_an_export_over_the_limit_says_it_was_cut_short(): void
    {
        $client = static::createClient();
        $secret = self::generatedSecret();
        $user = self::createUser(['ROLE_USER_ADMIN'], 'new_user', 'user@example.com', $secret);
        $client->getKernelBrowser()->getCookieJar()->set(new Cookie('api_components', self::createToken($user)));
        [$connection, $table, $columns] = static::getContainer()->get('cwa_api.repository.audit_log_entry')->table();
        $names = implode(', ', array_map(static fn (string $field): string => $columns[$field], ['id', 'sequence', 'createdAt', 'event', 'outcome', 'source']));
        foreach (array_chunk(range(1, AuditLogReader::EXPORT_LIMIT + 1), 1000) as $numbers) {
            $connection->executeStatement(\sprintf('INSERT INTO %s (%s) VALUES %s', $table, $names, implode(', ', array_map(static fn (int $number): string => \sprintf("('%08d-0000-4000-8000-000000000000', %d, '2026-12-01 12:00:00', 'sign_out', 'success', 'user')", $number, $number), $numbers))));
        }
        static::rebootKernel();

        $response = $client->request('POST', self::PATH . '?event=sign_out', ['json' => ['password' => $secret]]);

        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame(AuditLogExportAction::TRUNCATED_HEADER, 'true');
        self::assertStringEndsWith("Use the filters to export the others.\"\r\n", $response->getContent());
        self::assertSame((string) AuditLogReader::EXPORT_LIMIT, self::assertOneAuditRow(AuditLog::AUDIT_LOG_EXPORTED)['target_label']);
    }

    public function test_a_bad_filter_is_refused_before_the_password_is_asked_for(): void
    {
        $client = static::createClient();
        self::loginWithRoles($client, ['ROLE_USER_ADMIN']);

        $response = $client->request('POST', self::PATH . '?upTo=unknown', ['json' => []]);

        self::assertResponseStatusCodeSame(400);
        self::assertSame('upTo', $response->toArray(false)['parameter']);
    }

    public function test_only_a_user_admin_exports_the_log(): void
    {
        $client = static::createClient();
        $client->request('POST', self::PATH, ['json' => []]);
        self::assertResponseStatusCodeSame(401);

        self::loginWithRoles($client, ['ROLE_CMS_ADMIN']);
        $client->request('POST', self::PATH, ['json' => []]);
        self::assertResponseStatusCodeSame(403);
    }
}
