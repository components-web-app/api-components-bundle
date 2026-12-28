<?php

/*
 * This file is part of the CWA API Bundle
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Cwa\ApiBundle\Tests\Functional\ChangeHistory;

use ApiPlatform\Test\Client;
use Cwa\ApiBundle\Exception\ContributorsClaimRefusedException;
use Cwa\ApiBundle\Helper\ChangeHistory\ContributorsClaim;
use Cwa\ApiBundle\Helper\Idempotency\IdempotencyKeys;
use Cwa\ApiBundle\Tests\Functional\FunctionalTestCase;
use Cwa\ApiBundle\Tests\Functional\TestBundle\Entity\DummyHtmlContent;
use Cwa\ApiBundle\Tests\Functional\TestBundle\Entity\User;
use Cwa\ApiBundle\Tests\Functional\Trait\ApiRequestTrait;
use Cwa\ApiBundle\Tests\Functional\Trait\AuthenticationTrait;
use Cwa\ApiBundle\Tests\Functional\Trait\ResourceTrait;
use Cwa\ApiBundle\Tests\Functional\Trait\SiteTrait;
use Cwa\ApiBundle\Tests\Helper\ChangeHistory\ContributorsClaimSigner;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Contracts\HttpClient\ResponseInterface;

final class ChangeHistoryContributorsTest extends FunctionalTestCase
{
    use ApiRequestTrait;
    use AuthenticationTrait;
    use ChangeHistoryTrait;
    use ResourceTrait;
    use SiteTrait;

    private const string BODY = '{"html":"<p>Typed together</p>"}';

    public function test_a_save_vouched_for_by_the_co_editing_service_records_who_typed_it(): void
    {
        $client = self::createHistoryClient();
        $saver = self::loginAsAdmin($client);
        [$bea, $cal] = [self::createUser(['ROLE_CMS_EDITOR'], 'bea', 'bea@example.com'), self::createUser(['ROLE_CMS_EDITOR'], 'cal', 'cal@example.com')];
        $component = self::component();

        $response = self::save($client, $component, self::sign($component, $saver, [$cal, $bea]));

        self::assertSame(200, $response->getStatusCode(), $response->getContent(false));
        self::assertSame('<p>Typed together</p>', $response->toArray()['html']);
        [$entry] = self::entriesFor($client, $component);
        self::assertSame([['@id' => self::iriOf($bea), 'username' => 'bea'], ['@id' => self::iriOf($cal), 'username' => 'cal']], $entry['contributors']);
        self::assertSame(['@id' => self::iriOf($saver), 'username' => $saver->getUsername()], $entry['user']);
    }

    public function test_a_claim_naming_the_idempotency_key_of_its_request_is_accepted(): void
    {
        $client = self::createHistoryClient();
        $saver = self::loginAsAdmin($client);
        $bea = self::createUser(['ROLE_CMS_EDITOR'], 'bea', 'bea@example.com');
        $component = self::component();
        $key = '6f1c2d3e-4b5a-4c6d-8e7f-9a0b1c2d3e4f';

        $response = self::requestJsonLd($client, 'PATCH', $component, self::BODY, ['If-Match' => '"1"', IdempotencyKeys::HEADER => $key, ContributorsClaim::HEADER => self::sign($component, $saver, [$bea], extra: ['idk' => strtoupper($key)])]);

        self::assertSame(200, $response->getStatusCode(), $response->getContent(false));
        self::assertSame([['@id' => self::iriOf($bea), 'username' => 'bea']], self::entriesFor($client, $component)[0]['contributors']);
    }

    public function test_a_claim_naming_another_idempotency_key_or_one_the_request_lacks_is_refused(): void
    {
        $client = self::createHistoryClient();
        $saver = self::loginAsAdmin($client);
        $bea = self::createUser(['ROLE_CMS_EDITOR'], 'bea', 'bea@example.com');
        $component = self::component();
        $claim = self::sign($component, $saver, [$bea], extra: ['idk' => '6f1c2d3e-4b5a-4c6d-8e7f-9a0b1c2d3e4f']);

        $other = self::requestJsonLd($client, 'PATCH', $component, self::BODY, ['If-Match' => '"1"', IdempotencyKeys::HEADER => '0a1b2c3d-4e5f-4a6b-8c7d-9e0f1a2b3c4d', ContributorsClaim::HEADER => $claim]);
        $none = self::save($client, $component, $claim);

        self::assertSame([400, 400], [$other->getStatusCode(), $none->getStatusCode()]);
        self::assertSame(ContributorsClaimRefusedException::REASON, $other->toArray(false)['reason']);
        self::assertStringContainsString('another idempotency key', $none->toArray(false)['detail']);
        self::assertSame('<p>Before</p>', self::findByIri($component)->html);
    }

    public function test_the_claim_is_checked_against_the_path_the_api_is_mounted_under(): void
    {
        static::bootKernel(['routePrefix' => '/_api']);
        $client = static::createClient();
        $saver = self::loginAsAdmin($client);
        $bea = self::createUser(['ROLE_CMS_EDITOR'], 'bea', 'bea@example.com');
        $component = self::component();
        self::assertStringStartsWith('/_api/component/', $component);

        $response = self::save($client, $component, self::sign($component, $saver, [$bea]));

        self::assertSame(200, $response->getStatusCode(), $response->getContent(false));
        self::assertSame(400, self::save($client, $component, self::sign(substr($component, \strlen('/_api')), $saver, [$bea], '"2"'), '"2"')->getStatusCode());
    }

    public function test_a_contributor_deleted_before_the_save_is_left_out_and_the_save_goes_through(): void
    {
        $client = self::createHistoryClient();
        $saver = self::loginAsAdmin($client);
        $bea = self::createUser(['ROLE_CMS_EDITOR'], 'bea', 'bea@example.com');
        $component = self::component();

        $response = self::save($client, $component, self::sign($component, $saver, [$bea], iris: ['/users/00000000-0000-4000-8000-000000000000', self::iriOf($bea)]));

        self::assertSame(200, $response->getStatusCode(), $response->getContent(false));
        self::assertSame(['bea'], array_column(self::entriesFor($client, $component)[0]['contributors'], 'username'));
    }

    public function test_a_save_without_a_claim_records_no_contributors(): void
    {
        $client = self::createHistoryClient();
        self::loginAsAdmin($client);
        $component = self::component();

        self::assertSame(200, self::save($client, $component, null)->getStatusCode());

        self::assertSame([], self::entriesFor($client, $component)[0]['contributors']);
    }

    public function test_saves_merged_into_one_entry_keep_every_contributor_once(): void
    {
        $client = self::createHistoryClient();
        $saver = self::loginAsAdmin($client);
        [$bea, $cal] = [self::createUser(['ROLE_CMS_EDITOR'], 'bea', 'bea@example.com'), self::createUser(['ROLE_CMS_EDITOR'], 'cal', 'cal@example.com')];
        $component = self::component();

        self::assertSame(200, self::save($client, $component, self::sign($component, $saver, [$bea]))->getStatusCode());
        $second = '{"html":"<p>And again</p>"}';
        self::assertSame(200, self::save($client, $component, self::sign($component, $saver, [$cal, $bea], '"2"', $second), '"2"', $second)->getStatusCode());

        $entries = self::entriesFor($client, $component);
        self::assertCount(1, $entries);
        self::assertSame(['bea', 'cal'], array_column($entries[0]['contributors'], 'username'));
    }

    /**
     * @return iterable<string, array{\Closure(string, User, list<User>): string}>
     */
    public static function refusedClaims(): iterable
    {
        yield 'a claim for another body' => [static fn (string $component, User $saver, array $contributors): string => self::sign($component, $saver, $contributors, body: '{"html":"<p>Other</p>"}')];
        yield 'a claim for another path' => [static fn (string $component, User $saver, array $contributors): string => self::sign($component . '/x', $saver, $contributors)];
        yield 'a claim for another method' => [static fn (string $component, User $saver, array $contributors): string => self::sign($component, $saver, $contributors, method: 'PUT')];
        yield 'a claim for another user' => [static fn (string $component, User $saver, array $contributors): string => self::sign($component, $contributors[0], $contributors)];
        yield 'a claim for another If-Match' => [static fn (string $component, User $saver, array $contributors): string => self::sign($component, $saver, $contributors, '"2"')];
        yield 'an expired claim' => [static fn (string $component, User $saver, array $contributors): string => self::sign($component, $saver, $contributors, issuedAt: time() - 200, expiresAt: time() - 100)];
        yield 'a claim signed with another key' => [static fn (string $component, User $saver, array $contributors): string => self::sign($component, $saver, $contributors, key: 'other-private.pem')];
        yield 'a claim naming something that is not a user' => [static fn (string $component, User $saver, array $contributors): string => self::sign($component, $saver, [], iris: [$component])];
        yield 'a claim naming no one' => [static fn (string $component, User $saver, array $contributors): string => self::sign($component, $saver, [])];
        yield 'a header that is not a token' => [static fn (string $component, User $saver, array $contributors): string => 'not-a-token'];
    }

    /**
     * @param \Closure(string, User, list<User>): string $header
     */
    #[DataProvider('refusedClaims')]
    public function test_a_refused_claim_is_a_400_and_writes_and_records_nothing(\Closure $header): void
    {
        $client = self::createHistoryClient();
        $saver = self::loginAsAdmin($client);
        $bea = self::createUser(['ROLE_CMS_EDITOR'], 'bea', 'bea@example.com');
        $component = self::component();

        $response = self::save($client, $component, $header($component, $saver, [$bea]));

        self::assertSame(400, $response->getStatusCode(), $response->getContent(false));
        self::assertStringStartsWith('application/problem+json', $response->getHeaders(false)['content-type'][0]);
        self::assertStringStartsWith('The contributors claim was refused: ', $response->toArray(false)['detail']);
        self::assertSame('contributors_claim_refused', $response->toArray(false)['reason']);
        self::assertStringContainsString('no-store', $response->getHeaders(false)['cache-control'][0]);
        self::assertSame('<p>Before</p>', self::findByIri($component)?->html);
        self::assertSame([], self::entriesFor($client, $component));
    }

    public function test_a_claim_without_if_match_is_refused(): void
    {
        $client = self::createHistoryClient();
        $saver = self::loginAsAdmin($client);
        $bea = self::createUser(['ROLE_CMS_EDITOR'], 'bea', 'bea@example.com');
        $component = self::component();

        $response = self::requestJsonLd($client, 'PATCH', $component, self::BODY, [ContributorsClaim::HEADER => self::sign($component, $saver, [$bea])]);

        self::assertSame(400, $response->getStatusCode());
        self::assertSame([], self::entriesFor($client, $component));
    }

    public function test_a_stale_if_match_is_still_a_412_whatever_the_claim(): void
    {
        $client = self::createHistoryClient();
        $saver = self::loginAsAdmin($client);
        $component = self::component();

        self::assertSame(412, self::save($client, $component, 'not-a-token', '"9"')->getStatusCode());
    }

    public function test_a_caller_who_may_not_write_is_refused_before_the_claim_is_read(): void
    {
        $client = self::createHistoryClient();
        $component = self::component();

        self::assertSame(401, self::save($client, $component, 'not-a-token')->getStatusCode());
        self::loginAsUser($client);
        self::assertSame(403, self::save($client, $component, 'not-a-token')->getStatusCode());
    }

    public function test_without_a_configured_key_the_header_is_ignored(): void
    {
        $client = self::createHistoryClient(['change_history' => ['contributors' => ['public_key' => null]]]);
        self::loginAsAdmin($client);
        $component = self::component();

        self::assertSame(200, self::save($client, $component, 'not-a-token')->getStatusCode());
        self::assertSame([], self::entriesFor($client, $component)[0]['contributors']);
    }

    private static function component(): string
    {
        $component = new DummyHtmlContent();
        $component->html = '<p>Before</p>';
        self::persistAndFlush($component);
        $iri = self::iriOf($component);
        self::clearHistory();
        static::rebootKernel();

        return $iri;
    }

    private static function save(Client $client, string $component, ?string $claim, string $ifMatch = '"1"', string $body = self::BODY): ResponseInterface
    {
        return self::requestJsonLd($client, 'PATCH', $component, $body, ['If-Match' => $ifMatch] + (null === $claim ? [] : [ContributorsClaim::HEADER => $claim]));
    }

    /**
     * @param list<User>           $contributors
     * @param list<string>|null    $iris
     * @param array<string, mixed> $extra
     */
    private static function sign(string $path, User $saver, array $contributors, string $ifMatch = '"1"', string $body = self::BODY, string $method = 'PATCH', ?int $issuedAt = null, ?int $expiresAt = null, string $key = 'private.pem', ?array $iris = null, array $extra = []): string
    {
        return ContributorsClaimSigner::sign([
            'htm' => $method,
            'htu' => $path,
            'body_sha256' => hash('sha256', $body),
            'if_match' => $ifMatch,
            'sub' => self::iriOf($saver),
            'contributors' => $iris ?? array_map(self::iriOf(...), $contributors),
        ] + $extra, $issuedAt ?? time(), $expiresAt ?? time() + 60, $key);
    }
}
