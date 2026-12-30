<?php

/*
 * This file is part of the CWA API Bundle
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Cwa\ApiBundle\Tests\Functional\Idempotency;

use Cwa\ApiBundle\Entity\Core\CollaborationState;
use Cwa\ApiBundle\Entity\Security\IdempotencyKey;
use Cwa\ApiBundle\Exception\IdempotencyKeyException;
use Cwa\ApiBundle\Helper\Idempotency\IdempotencyKeys;
use Cwa\ApiBundle\Tests\Functional\FunctionalTestCase;
use Cwa\ApiBundle\Tests\Functional\TestBundle\Doctrine\BeforeTransactionCallback;
use Cwa\ApiBundle\Tests\Functional\TestBundle\Doctrine\QueryCountingMiddleware;
use Cwa\ApiBundle\Tests\Functional\TestBundle\Entity\DummyHtmlContent;
use Cwa\ApiBundle\Tests\Functional\Trait\ApiRequestTrait;
use Cwa\ApiBundle\Tests\Functional\Trait\AuthenticationTrait;
use Cwa\ApiBundle\Tests\Functional\Trait\JsonTrait;
use Cwa\ApiBundle\Tests\Functional\Trait\ResourceTrait;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Contracts\HttpClient\ResponseInterface;

final class IdempotencyKeyTest extends FunctionalTestCase
{
    use ApiRequestTrait;
    use AuthenticationTrait;
    use JsonTrait;
    use ResourceTrait;

    private const string KEY = '6f1c2d3e-4b5a-4c6d-8e7f-9a0b1c2d3e4f';
    private const string BODY = '{"html":"<p>After</p>"}';

    public function test_a_repeated_write_is_answered_with_its_first_response_exactly_without_writing_again_or_a_412(): void
    {
        $client = static::createClient();
        self::loginAsAdmin($client);
        $component = self::component();

        $first = self::patch($client, $component, self::BODY, '"1"', self::KEY);
        self::assertSame(200, $first->getStatusCode());
        self::assertSame('2', $first->getHeaders(false)['x-cwa-idempotent-version'][0] ?? null);
        self::assertArrayNotHasKey('idempotent-replayed', $first->getHeaders(false));
        self::assertSame(200, self::patch($client, $component, '{"html":"<p>Outside</p>"}', '"2"')->getStatusCode());

        $repeat = self::patch($client, $component, self::BODY, '"1"', '"' . self::KEY . '"');

        self::assertSame(200, $repeat->getStatusCode());
        $headers = $repeat->getHeaders(false);
        self::assertSame('true', $headers['idempotent-replayed'][0] ?? null);
        self::assertSame('2', $headers['x-cwa-idempotent-version'][0] ?? null);
        self::assertSame('"2"', $headers['etag'][0] ?? null);
        self::assertSame($first->getHeaders(false)['content-type'], $headers['content-type']);
        self::assertStringContainsString('no-store', $headers['cache-control'][0] ?? '');
        self::assertSame($first->getContent(false), $repeat->getContent(false));
        self::assertJsonNodeSame('html', '<p>After</p>');
        self::assertSame(['<p>Outside</p>', 3], self::stored($component));
    }

    public function test_a_repeated_create_returns_its_first_status_and_resource_and_creates_nothing_more(): void
    {
        $client = static::createClient();
        self::loginAsAdmin($client);
        $component = self::component();
        $body = json_encode(['component' => $component, 'field' => 'html', 'state' => 'AQID', 'htmlHash' => 'hash', 'forVersion' => 1], \JSON_THROW_ON_ERROR);

        $first = self::requestJsonLd($client, 'POST', '/_/collaboration_states', $body, [IdempotencyKeys::HEADER => self::KEY]);
        self::assertSame(201, $first->getStatusCode());
        $iri = $first->toArray()['@id'];

        $repeat = self::requestJsonLd($client, 'POST', '/_/collaboration_states', $body, [IdempotencyKeys::HEADER => self::KEY]);

        self::assertSame(201, $repeat->getStatusCode());
        self::assertSame('true', $repeat->getHeaders(false)['idempotent-replayed'][0] ?? null);
        self::assertSame('1', $repeat->getHeaders(false)['x-cwa-idempotent-version'][0] ?? null);
        self::assertJsonNodeSame('@id', $iri);
        self::assertCount(1, static::getEntityManager()->getRepository(CollaborationState::class)->findAll());
    }

    public function test_the_same_key_with_another_body_is_refused_and_says_the_first_request_landed(): void
    {
        $client = static::createClient();
        self::loginAsAdmin($client);
        $component = self::component();
        self::patch($client, $component, self::BODY, '"1"', self::KEY);

        $response = self::patch($client, $component, '{"html":"<p>Other</p>"}', '"2"', self::KEY);

        self::assertSame(422, $response->getStatusCode());
        self::assertSame('application/problem+json', $response->getHeaders(false)['content-type'][0] ?? null);
        self::assertSame(['status' => 'completed', 'responseStatus' => 200, 'resource' => $component, 'version' => 2], $response->toArray(false)['idempotencyKey']);
        self::assertSame(IdempotencyKeyException::REUSED, $response->toArray(false)['reason']);
        self::assertSame(['<p>After</p>', 2], self::stored($component));
    }

    public function test_a_repeat_while_the_first_request_is_in_progress_is_a_409_with_retry_after(): void
    {
        $client = static::createClient();
        $user = self::loginAsAdmin($client);
        $component = self::component();
        static::getContainer()->get(IdempotencyKeys::class)->reserve(self::KEY, $user, Request::create($component, 'PATCH', content: self::BODY), DummyHtmlContent::class);

        $response = self::patch($client, $component, self::BODY, '"1"', self::KEY);

        self::assertSame(409, $response->getStatusCode());
        self::assertSame(IdempotencyKeyException::IN_PROGRESS, $response->toArray(false)['reason']);
        $retryAfter = (int) ($response->getHeaders(false)['retry-after'][0] ?? 0);
        self::assertGreaterThanOrEqual(1, $retryAfter);
        self::assertLessThanOrEqual(IdempotencyKeys::LEASE_SECONDS, $retryAfter);
        self::assertSame(['<p>Before</p>', 1], self::stored($component));
    }

    public function test_a_key_whose_first_request_was_refused_before_writing_can_be_used_again(): void
    {
        $client = static::createClient();
        self::loginAsAdmin($client);
        $component = self::component();

        self::assertSame(412, self::patch($client, $component, self::BODY, '"9"', self::KEY)->getStatusCode());
        self::assertSame(422, self::patch($client, $component, '{"html":5}', '"1"', self::KEY)->getStatusCode());
        $response = self::patch($client, $component, self::BODY, '"1"', self::KEY);

        self::assertSame(200, $response->getStatusCode());
        self::assertArrayNotHasKey('idempotent-replayed', $response->getHeaders(false));
        self::assertSame(['<p>After</p>', 2], self::stored($component));
    }

    public function test_a_write_that_fails_at_commit_records_no_outcome_for_its_key(): void
    {
        $client = static::createClient();
        self::loginAsAdmin($client);
        $component = self::component();
        $id = (string) self::findByIri($component)->getId();
        BeforeTransactionCallback::once(static function () use ($id): void {
            $manager = static::getEntityManager();
            $manager->getConnection()->insert($manager->getClassMetadata(CollaborationState::class)->getTableName(), ['id' => (string) \Ramsey\Uuid\Uuid::uuid4(), 'component_id' => $id, 'field' => 'html', 'state' => 'THEIRS', 'html_hash' => 'theirs', 'for_version' => 1, 'resource_version' => 1]);
        });
        $body = '{"html":"<p>Mine</p>","collaborationStates":{"html":{"state":"MINE","htmlHash":"mine"}}}';

        self::assertSame(412, self::patch($client, $component, $body, '"1"', self::KEY)->getStatusCode());

        self::assertNull(static::getEntityManager()->find(IdempotencyKey::class, self::KEY));
        self::assertSame(['<p>Before</p>', 1], self::stored($component));
    }

    public function test_a_write_whose_key_was_taken_over_is_rolled_back(): void
    {
        $client = static::createClient();
        self::loginAsAdmin($client);
        $component = self::component();
        BeforeTransactionCallback::once(static function (): void {
            $manager = static::getEntityManager();
            $metadata = $manager->getClassMetadata(IdempotencyKey::class);
            $manager->getConnection()->update($metadata->getTableName(), [$metadata->getColumnName('leaseToken') => 'taken-over'], [$metadata->getColumnName('key') => self::KEY]);
        });

        $response = self::patch($client, $component, self::BODY, '"1"', self::KEY);

        self::assertSame(409, $response->getStatusCode());
        self::assertSame(IdempotencyKeyException::LEASE_LOST, $response->toArray(false)['reason']);
        self::assertSame(['<p>Before</p>', 1], self::stored($component));
    }

    public function test_a_key_another_user_made_is_refused_whatever_the_body_and_only_says_whether_it_landed(): void
    {
        $client = static::createClient();
        self::loginAsAdmin($client);
        $component = self::component();
        self::patch($client, $component, self::BODY, '"1"', self::KEY);
        self::loginWithRoles($client, ['ROLE_ADMIN'], 'other_admin', 'other@example.com');

        $response = self::patch($client, $component, self::BODY, '"2"', self::KEY);

        self::assertSame(422, $response->getStatusCode());
        self::assertSame(IdempotencyKeyException::OTHER_USER, $response->toArray(false)['reason']);
        self::assertSame(['status' => 'completed'], $response->toArray(false)['idempotencyKey']);
        self::assertSame(['<p>After</p>', 2], self::stored($component));
    }

    public function test_the_lookup_answers_any_caller_who_may_edit_drafts_of_the_class_written(): void
    {
        $client = static::createClient();
        self::loginAsAdmin($client);
        $component = self::component();
        self::patch($client, $component, self::BODY, '"1"', self::KEY);
        self::loginWithRoles($client, ['ROLE_CMS_EDITOR'], 'editor', 'editor@example.com');

        $response = $client->request('GET', '/_/idempotency_keys/' . self::KEY);

        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('no-store', $response->getHeaders()['cache-control'][0] ?? '');
        $body = $response->toArray();
        self::assertSame(['@id' => '/_/idempotency_keys/' . self::KEY, 'key' => self::KEY, 'status' => 'completed', 'method' => 'PATCH', 'path' => $component, 'responseStatus' => 200, 'resource' => $component, 'version' => 2, 'leaseExpiresAt' => null], array_diff_key($body, ['createdAt' => true, '@context' => true, '@type' => true]));
        self::assertSame(['/contexts/IdempotencyKey', 'IdempotencyKey', '/_/idempotency_keys/' . self::KEY], [$body['@context'], $body['@type'], $body['@id']]);
        self::assertNotFalse(\DateTimeImmutable::createFromFormat(\DateTimeInterface::RFC3339, $body['createdAt']));
    }

    public function test_the_lookup_is_a_404_for_an_unknown_key_or_a_caller_who_may_not_edit_the_class(): void
    {
        $client = static::createClient();
        self::loginAsAdmin($client);
        $component = self::component();
        self::patch($client, $component, self::BODY, '"1"', self::KEY);

        self::assertSame(404, $client->request('GET', '/_/idempotency_keys/0a1b2c3d-4e5f-4a6b-8c7d-9e0f1a2b3c4d')->getStatusCode());
        self::assertSame(404, $client->request('GET', '/_/idempotency_keys/not-a-key')->getStatusCode());
        self::loginWithRoles($client, ['ROLE_USER'], 'plain', 'plain@example.com');
        self::assertSame(404, $client->request('GET', '/_/idempotency_keys/' . self::KEY)->getStatusCode());
    }

    public function test_the_lookup_needs_a_signed_in_caller(): void
    {
        $client = static::createClient();

        self::assertSame(401, $client->request('GET', '/_/idempotency_keys/' . self::KEY)->getStatusCode());
    }

    public function test_a_key_that_is_not_a_uuid_is_a_400_and_writes_nothing(): void
    {
        $client = static::createClient();
        self::loginAsAdmin($client);
        $component = self::component();

        $response = self::patch($client, $component, self::BODY, '"1"', 'not-a-key');

        self::assertSame(400, $response->getStatusCode());
        self::assertSame(IdempotencyKeyException::INVALID, $response->toArray(false)['reason']);
        self::assertSame(['<p>Before</p>', 1], self::stored($component));
    }

    public function test_a_first_use_costs_one_insert_before_the_write_one_update_with_it_and_one_to_record_its_response(): void
    {
        $client = static::createClient();
        self::loginAsAdmin($client);
        $component = self::component();
        QueryCountingMiddleware::reset();

        self::assertSame(200, self::patch($client, $component, self::BODY, '"1"', self::KEY)->getStatusCode());

        self::assertSame(['INSERT', 'UPDATE', 'UPDATE'], array_map(static fn (string $sql): string => (string) strtok(ltrim($sql), ' '), QueryCountingMiddleware::queriesOnTable(static::getEntityManager()->getClassMetadata(IdempotencyKey::class)->getTableName())));
    }

    public function test_a_write_without_a_key_never_touches_the_key_table(): void
    {
        $client = static::createClient();
        self::loginAsAdmin($client);
        $component = self::component();
        QueryCountingMiddleware::reset();

        $response = self::patch($client, $component, self::BODY, '"1"');

        self::assertSame(200, $response->getStatusCode());
        self::assertArrayNotHasKey('x-cwa-idempotent-version', $response->getHeaders(false));
        self::assertSame([], QueryCountingMiddleware::queriesOnTable(static::getEntityManager()->getClassMetadata(IdempotencyKey::class)->getTableName()));
    }

    public function test_a_key_on_a_safe_request_or_from_an_anonymous_caller_is_ignored(): void
    {
        $client = static::createClient();
        $component = self::component();
        QueryCountingMiddleware::reset();

        self::assertSame(200, $client->request('GET', $component, ['headers' => [IdempotencyKeys::HEADER => 'not-a-key']])->getStatusCode());

        self::assertSame([], QueryCountingMiddleware::queriesOnTable(static::getEntityManager()->getClassMetadata(IdempotencyKey::class)->getTableName()));
    }

    private static function component(): string
    {
        $component = new DummyHtmlContent();
        $component->html = '<p>Before</p>';
        self::persistAndFlush($component);

        return self::iriOf($component);
    }

    private static function patch(\ApiPlatform\Test\Client $client, string $component, string $body, string $ifMatch, ?string $key = null): ResponseInterface
    {
        return self::requestJsonLd($client, 'PATCH', $component, $body, ['If-Match' => $ifMatch] + (null === $key ? [] : [IdempotencyKeys::HEADER => $key]));
    }

    /**
     * @return array{?string, int}
     */
    private static function stored(string $component): array
    {
        static::getEntityManager()->clear();
        $stored = self::findByIri($component);
        \assert($stored instanceof DummyHtmlContent);

        return [$stored->html, $stored->getResourceVersion()];
    }
}
