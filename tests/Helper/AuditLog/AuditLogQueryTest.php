<?php

/*
 * This file is part of the CWA API Bundle
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Cwa\ApiBundle\Tests\Helper\AuditLog;

use Cwa\ApiBundle\Exception\AuditLogQueryException;
use Cwa\ApiBundle\Helper\AuditLog\AuditLogFilters;
use Cwa\ApiBundle\Helper\AuditLog\AuditLogQuery;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class AuditLogQueryTest extends TestCase
{
    use AuditLogDatabaseTrait;

    private const string ALICE = '0a5c2f2e-7f39-4a8f-9d36-1d8a2b6e2c11';

    protected function setUp(): void
    {
        $this->setUpAuditLogDatabase();
    }

    /**
     * @return iterable<string, array{string, AuditLogFilters}>
     */
    public static function provideQueries(): iterable
    {
        yield 'nothing, or only empty values' => ['event=&source[]=&q=&createdAt=&page=2&other=1', new AuditLogFilters()];
        yield 'one value or a list' => ['event=sign_in&outcome[]=failure&outcome[]=success&source[]=console', new AuditLogFilters(['event' => ['sign_in'], 'outcome' => ['failure', 'success'], 'source' => ['console']])];
        yield 'a repeated value once' => ['clientAddress[]=::1&clientAddress[]=::1', new AuditLogFilters(['clientAddress' => ['::1']])];
        yield 'a user by id, and the rest as sent' => ['actor[]=/users/' . self::ALICE . '&target=/users/a&userAgent=A%20b', new AuditLogFilters(['actorId' => [self::ALICE], 'targetIri' => ['/users/a'], 'userAgent' => ['A b']])];
        yield 'excluded values' => ['not[event][]=sign_in&not[actor]=/users/' . self::ALICE, new AuditLogFilters([], ['event' => ['sign_in'], 'actorId' => [self::ALICE]])];
        yield 'twenty values' => [http_build_query(['userAgent' => range('a', 't')]), new AuditLogFilters(['userAgent' => range('a', 't')])];
        yield 'words' => ['q=%20alice%20%20Firefox%C2%A0alice%20', new AuditLogFilters(words: ['alice', 'Firefox'])];
        yield 'ten words of two hundred characters' => [http_build_query(['q' => implode(' ', range(0, 8)) . ' ' . str_repeat('é', 182)]), new AuditLogFilters(words: [...array_map(strval(...), range(0, 8)), str_repeat('é', 182)])];
        yield 'dates' => ['createdAt[after]=2026-12-01T00:00:00Z&createdAt[before]=2026-12-02T00:00:00.5%2B01:00', new AuditLogFilters(after: new \DateTimeImmutable('2026-12-01T00:00:00Z'), before: new \DateTimeImmutable('2026-12-02T00:00:00.5+01:00'))];
    }

    #[DataProvider('provideQueries')]
    public function test_a_query_becomes_filters(string $query, AuditLogFilters $filters): void
    {
        parse_str($query, $values);

        self::assertEquals($filters, new AuditLogQuery($this->reader())->filters($values));
    }

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function provideRefusals(): iterable
    {
        yield 'an unknown source' => ['source[]=robot', 'source', 'source must be one of console, anonymous, user, assistant.'];
        yield 'an unknown excluded event' => ['not[event][]=coffee', 'not[event]', 'not[event] must be one of sign_in,'];
        yield 'an excluded actor that is not a user' => ['not[actor]=/pages/1', 'not[actor]', 'not[actor] must be the IRI of a user.'];
        yield 'an excluded search' => ['not[q]=a', 'not[q]', 'not takes only event, outcome, source, actor, target, clientAddress, userAgent.'];
        yield 'not with no filter name' => ['not=a', 'not', 'not takes only event,'];
        yield 'a nested list' => ['event[a][b]=sign_in', 'event', 'event must be a value or a list of values.'];
        yield 'twenty-one values' => [http_build_query(['userAgent' => range('a', 'u')]), 'userAgent', 'userAgent takes at most 20 values.'];
        yield 'a null character' => ['target=a%00b', 'target', 'target must be valid text.'];
        yield 'invalid UTF-8' => ['q=%FF', 'q', 'q must be valid text.'];
        yield 'a search given twice' => ['q[]=a', 'q', 'q must be a single value.'];
        yield 'a long search' => ['q=' . str_repeat('a', 201), 'q', 'q must be at most 200 characters.'];
        yield 'eleven words' => ['q=' . implode('+', range('a', 'k')), 'q', 'q must be at most 10 words.'];
    }

    #[DataProvider('provideRefusals')]
    public function test_a_bad_filter_names_its_parameter(string $query, string $parameter, string $message): void
    {
        parse_str($query, $values);

        try {
            new AuditLogQuery($this->reader())->filters($values);
            self::fail('The query was accepted.');
        } catch (AuditLogQueryException $exception) {
            self::assertSame($parameter, $exception->parameter);
            self::assertStringStartsWith($message, $exception->getMessage());
        }
    }

    public function test_an_entry_id_becomes_its_place_in_the_list_and_an_unknown_one_is_refused(): void
    {
        $this->write('sign_in');
        $id = (string) $this->rows()[0]['id'];
        $position = [(int) $this->rows()[0]['sequence'], $id];
        $query = new AuditLogQuery($this->reader());

        self::assertEquals(new AuditLogFilters(upTo: $position, newerThan: $position), $query->filters(['upTo' => $id, 'newerThan' => $id]));
        foreach (['upTo', 'newerThan'] as $name) {
            try {
                $query->filters([$name => 'unknown']);
                self::fail($name . ' was accepted.');
            } catch (AuditLogQueryException $exception) {
                self::assertSame([$name, $name . ' must be the id of an entry in the log.'], [$exception->parameter, $exception->getMessage()]);
            }
        }
    }

    public function test_an_integer_has_a_default_and_a_limit(): void
    {
        self::assertSame([30, 1, 60], [AuditLogQuery::integer([], 'buckets', 30, 60), AuditLogQuery::integer(['buckets' => '1'], 'buckets', 30, 60), AuditLogQuery::integer(['buckets' => '60'], 'buckets', 30, 60)]);
        foreach (['0', '61', '1.5', ' 1', '-1', '9999999'] as $value) {
            try {
                AuditLogQuery::integer(['buckets' => $value], 'buckets', 30, 60);
                self::fail($value . ' was accepted.');
            } catch (AuditLogQueryException $exception) {
                self::assertSame(['buckets', 'buckets must be an integer from 1 to 60.'], [$exception->parameter, $exception->getMessage()]);
            }
        }
    }
}
