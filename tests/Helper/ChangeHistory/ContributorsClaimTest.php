<?php

/*
 * This file is part of the CWA API Bundle
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Cwa\ApiBundle\Tests\Helper\ChangeHistory;

use ApiPlatform\Metadata\Exception\InvalidArgumentException;
use ApiPlatform\Metadata\IriConverterInterface;
use Cwa\ApiBundle\Exception\ContributorsClaimRefusedException;
use Cwa\ApiBundle\Helper\ChangeHistory\ContributorsClaim;
use Cwa\ApiBundle\Tests\Functional\TestBundle\Entity\User;
use Doctrine\Persistence\ManagerRegistry;
use Lcobucci\JWT\Signer\Hmac\Sha256 as HmacSha256;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Ramsey\Uuid\Uuid;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorage;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;

final class ContributorsClaimTest extends TestCase
{
    use ChangeHistoryDatabaseTrait;

    private const string PATH = '/component/dummy_html_contents/1';
    private const string BODY = '{"html":"<p>Co-edited</p>"}';
    private const string IF_MATCH = '"3"';

    private User $saver;
    private User $bea;
    private User $cal;
    private TokenStorage $tokenStorage;

    /** @var list<array<string, mixed>> */
    private array $lookups = [];

    protected function setUp(): void
    {
        $this->setUpChangeHistoryDatabase();
        $this->saver = $this->newUser('saver');
        $this->bea = $this->newUser('bea');
        $this->cal = $this->newUser('cal');
        $this->tokenStorage = new TokenStorage();
        $this->tokenStorage->setToken(new UsernamePasswordToken($this->saver, 'main', $this->saver->getRoles()));
    }

    public function test_a_valid_claim_gives_its_contributors_in_its_order_with_their_usernames(): void
    {
        $contributors = $this->claim()->verify($this->request($this->signed()));

        self::assertSame([['id' => strtolower((string) $this->cal->getId()), 'username' => 'cal'], ['id' => strtolower((string) $this->bea->getId()), 'username' => 'bea']], $contributors);
        self::assertSame([['fetch_data' => false], ['fetch_data' => false]], $this->lookups);
    }

    public function test_a_contributor_no_longer_stored_is_left_out(): void
    {
        $contributors = $this->claim()->verify($this->request($this->signed(['contributors' => ['/users/' . Uuid::uuid4(), $this->iri($this->bea)]])));

        self::assertSame([['id' => strtolower((string) $this->bea->getId()), 'username' => 'bea']], $contributors);
    }

    public function test_a_claim_naming_only_contributors_no_longer_stored_has_none(): void
    {
        self::assertSame([], $this->claim()->verify($this->request($this->signed(['contributors' => ['/users/' . Uuid::uuid4()]]))));
    }

    public function test_a_claim_signed_with_an_additional_key_is_accepted_while_rotating(): void
    {
        $header = ContributorsClaimSigner::sign($this->claims(), $this->now(), $this->now() + 60, 'other-private.pem');

        self::assertCount(2, $this->claim(additionalPublicKeys: [(string) file_get_contents(ContributorsClaimSigner::ASSETS . 'other-public.pem')])->verify($this->request($header)) ?? []);
        self::assertCount(2, $this->claim(additionalPublicKeys: [(string) file_get_contents(ContributorsClaimSigner::ASSETS . 'other-public.pem')])->verify($this->request($this->signed())) ?? []);
    }

    public function test_an_additional_key_that_is_not_a_p256_public_key_is_a_configuration_error(): void
    {
        $header = ContributorsClaimSigner::sign($this->claims(), $this->now(), $this->now() + 60, 'other-private.pem');

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('A change_history.contributors key is not a P-256 public key in PEM.');

        $this->claim(additionalPublicKeys: ['not a key'])->verify($this->request($header));
    }

    public function test_a_request_without_the_header_has_no_claim(): void
    {
        self::assertNull($this->claim()->verify(Request::create(self::PATH, 'PATCH', content: self::BODY)));
    }

    /**
     * @return iterable<string, array{?string}>
     */
    public static function unsetKeys(): iterable
    {
        yield 'no key' => [null];
        yield 'an empty key' => [''];
        yield 'a blank key' => ["  \n"];
    }

    #[DataProvider('unsetKeys')]
    public function test_without_a_key_the_header_is_ignored(?string $key): void
    {
        self::assertNull($this->claim($key)->verify($this->request('not a token')));
    }

    /**
     * @return iterable<string, array{\Closure(self): string, string}>
     */
    public static function refusedClaims(): iterable
    {
        yield 'a header that is not a token' => [static fn (self $test): string => 'not-a-token', 'it cannot be read'];
        yield 'a token signed with HS256' => [static fn (self $test): string => ContributorsClaimSigner::sign($test->claims(), $test->now(), $test->now() + 60, str_repeat('k', 32), new HmacSha256()), 'it is not signed with ES256'];
        yield 'a token signed with none' => [static fn (self $test): string => ContributorsClaimSigner::unsigned(['alg' => 'none', 'typ' => 'JWT'], ['iat' => $test->now(), 'exp' => $test->now() + 60] + $test->claims()), 'it is not signed with ES256'];
        yield 'no iat' => [static fn (self $test): string => ContributorsClaimSigner::unsigned(['alg' => 'ES256'], ['exp' => $test->now() + 60] + $test->claims()), 'it needs iat and an exp at most 300 seconds after it'];
        yield 'no exp' => [static fn (self $test): string => ContributorsClaimSigner::unsigned(['alg' => 'ES256'], ['iat' => $test->now()] + $test->claims()), 'it needs iat and an exp at most 300 seconds after it'];
        yield 'an exp at its iat' => [static fn (self $test): string => ContributorsClaimSigner::sign($test->claims(), $test->now(), $test->now()), 'it needs iat and an exp at most 300 seconds after it'];
        yield 'an exp before its iat' => [static fn (self $test): string => ContributorsClaimSigner::sign($test->claims(), $test->now(), $test->now() - 1), 'it needs iat and an exp at most 300 seconds after it'];
        yield 'an exp 301 seconds after its iat' => [static fn (self $test): string => ContributorsClaimSigner::sign($test->claims(), $test->now(), $test->now() + 301), 'it needs iat and an exp at most 300 seconds after it'];
        yield 'another key' => [static fn (self $test): string => ContributorsClaimSigner::sign($test->claims(), $test->now(), $test->now() + 60, 'other-private.pem'), 'its signature or time is not valid'];
        yield 'an exp more than a minute ago' => [static fn (self $test): string => ContributorsClaimSigner::sign($test->claims(), $test->now() - 120, $test->now() - 61), 'its signature or time is not valid'];
        yield 'an iat more than a minute ahead' => [static fn (self $test): string => ContributorsClaimSigner::sign($test->claims(), $test->now() + 61, $test->now() + 120), 'its signature or time is not valid'];
        yield 'another method' => [static fn (self $test): string => $test->signed(['htm' => 'PUT']), 'it is for another method'];
        yield 'no method' => [static fn (self $test): string => $test->signed(['htm' => null]), 'it is for another method'];
        yield 'another path' => [static fn (self $test): string => $test->signed(['htu' => self::PATH . '/x']), 'it is for another path'];
        yield 'another body' => [static fn (self $test): string => $test->signed(['body_sha256' => hash('sha256', self::BODY . ' ')]), 'it is for another body'];
        yield 'the body hash in upper case' => [static fn (self $test): string => $test->signed(['body_sha256' => strtoupper(hash('sha256', self::BODY))]), 'it is for another body'];
        yield 'a body hash that is not a string' => [static fn (self $test): string => $test->signed(['body_sha256' => 1]), 'it is for another body'];
        yield 'another If-Match' => [static fn (self $test): string => $test->signed(['if_match' => '"4"']), 'it needs the If-Match header it was signed for'];
        yield 'another user' => [static fn (self $test): string => $test->signed(['sub' => $test->iri($test->bea)]), 'it is for another user'];
        yield 'no contributors' => [static fn (self $test): string => $test->signed(['contributors' => []]), 'contributors must be a list of 1 to 50 distinct user IRIs'];
        yield 'contributors that are not a list' => [static fn (self $test): string => $test->signed(['contributors' => ['a' => $test->iri($test->bea)]]), 'contributors must be a list of 1 to 50 distinct user IRIs'];
        yield 'contributors that are a string' => [static fn (self $test): string => $test->signed(['contributors' => $test->iri($test->bea)]), 'contributors must be a list of 1 to 50 distinct user IRIs'];
        yield 'a contributor named twice' => [static fn (self $test): string => $test->signed(['contributors' => [$test->iri($test->bea), $test->iri($test->bea)]]), 'contributors must be a list of 1 to 50 distinct user IRIs'];
        yield '51 contributors' => [static fn (self $test): string => $test->signed(['contributors' => array_map(static fn (int $index): string => '/users/' . Uuid::uuid4(), range(1, 51))]), 'contributors must be a list of 1 to 50 distinct user IRIs'];
        yield 'a contributor that is not a string' => [static fn (self $test): string => $test->signed(['contributors' => [1]]), 'a contributor is not a user'];
        yield 'a contributor IRI nothing matches' => [static fn (self $test): string => $test->signed(['contributors' => ['/nothing']]), 'a contributor is not a user'];
        yield 'a contributor that is another resource' => [static fn (self $test): string => $test->signed(['contributors' => [self::PATH]]), 'a contributor is not a user'];
    }

    /**
     * @param \Closure(self): string $header
     */
    #[DataProvider('refusedClaims')]
    public function test_a_claim_that_fails_a_check_is_refused_saying_which(\Closure $header, string $reason): void
    {
        $this->expectException(ContributorsClaimRefusedException::class);
        $this->expectExceptionMessage('The contributors claim was refused: ' . $reason . '.');

        $this->claim()->verify($this->request($header($this)));
    }

    public function test_a_claim_without_the_if_match_header_it_was_signed_for_is_refused(): void
    {
        $request = $this->request($this->signed());
        $request->headers->remove('If-Match');

        $this->expectExceptionMessage('The contributors claim was refused: it needs the If-Match header it was signed for.');

        $this->claim()->verify($request);
    }

    public function test_a_claim_sent_with_no_signed_in_user_is_refused(): void
    {
        $this->tokenStorage->setToken(null);

        $this->expectExceptionMessage('The contributors claim was refused: it is for another user.');

        $this->claim()->verify($this->request($this->signed()));
    }

    /**
     * @return iterable<string, array{int, int}>
     */
    public static function acceptedTimes(): iterable
    {
        yield 'an exp 300 seconds after its iat' => [0, 300];
        yield 'an exp within the minute of leeway' => [-120, -59];
        yield 'an iat within the minute of leeway' => [59, 120];
    }

    #[DataProvider('acceptedTimes')]
    public function test_a_claim_at_the_edge_of_its_times_is_accepted(int $issuedAt, int $expiresAt): void
    {
        $header = ContributorsClaimSigner::sign($this->claims(), $this->now() + $issuedAt, $this->now() + $expiresAt);

        self::assertCount(2, $this->claim()->verify($this->request($header)) ?? []);
    }

    public function test_fifty_contributors_are_accepted(): void
    {
        $users = [$this->bea, $this->cal];
        for ($index = 3; $index <= ContributorsClaim::MAX_CONTRIBUTORS; ++$index) {
            $users[] = $this->newUser('user' . $index);
        }

        $contributors = $this->claim()->verify($this->request($this->signed(['contributors' => array_map($this->iri(...), $users)])));

        self::assertCount(50, $contributors ?? []);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function keysThatAreNotP256(): iterable
    {
        yield 'an RSA key' => [(string) file_get_contents(__DIR__ . '/../../Functional/app/config/jwt/public.pem')];
        yield 'text that is not a key' => ['not a key'];
    }

    #[DataProvider('keysThatAreNotP256')]
    public function test_a_configured_key_that_is_not_a_p256_public_key_is_a_configuration_error(string $key): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('A change_history.contributors key is not a P-256 public key in PEM.');

        $this->claim($key)->verify($this->request($this->signed()));
    }

    public function test_a_signed_in_user_without_an_iri_matches_no_claim(): void
    {
        $iriConverter = $this->createStub(IriConverterInterface::class);
        $iriConverter->method('getIriFromResource')->willThrowException(new InvalidArgumentException('No route matches.'));

        $this->expectExceptionMessage('The contributors claim was refused: it is for another user.');

        (new ContributorsClaim(ContributorsClaimSigner::publicKey(), $this->clock, $iriConverter, $this->registry, $this->tokenStorage, User::class))->verify($this->request($this->signed()));
    }

    public function test_a_user_class_with_no_entity_manager_is_a_configuration_error(): void
    {
        $registry = $this->createStub(ManagerRegistry::class);
        $registry->method('getManagerForClass')->willReturn(null);

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage(User::class . ' has no entity manager.');

        $this->claim(registry: $registry)->verify($this->request($this->signed()));
    }

    public function now(): int
    {
        return $this->clock->now()->getTimestamp();
    }

    public function iri(User $user): string
    {
        return '/users/' . $user->getId();
    }

    /**
     * @return array<string, mixed>
     */
    public function claims(): array
    {
        return [
            'htm' => 'PATCH',
            'htu' => self::PATH,
            'body_sha256' => hash('sha256', self::BODY),
            'if_match' => self::IF_MATCH,
            'sub' => $this->iri($this->saver),
            'contributors' => [$this->iri($this->cal), $this->iri($this->bea)],
        ];
    }

    /**
     * @param array<string, mixed> $overrides
     */
    public function signed(array $overrides = []): string
    {
        return ContributorsClaimSigner::sign(array_filter(array_replace($this->claims(), $overrides), static fn (mixed $value): bool => null !== $value), $this->now(), $this->now() + 60);
    }

    private function request(string $header): Request
    {
        return Request::create(self::PATH, 'PATCH', server: ['HTTP_IF_MATCH' => self::IF_MATCH, 'HTTP_X_CWA_CONTRIBUTORS' => $header], content: self::BODY);
    }

    /**
     * @param list<string> $additionalPublicKeys
     */
    private function claim(?string $publicKey = 'configured', array $additionalPublicKeys = [], ?ManagerRegistry $registry = null): ContributorsClaim
    {
        $iriConverter = $this->createStub(IriConverterInterface::class);
        $iriConverter->method('getIriFromResource')->willReturnCallback(fn (object|string $resource): string => $resource instanceof User ? $this->iri($resource) : self::PATH);
        $iriConverter->method('getResourceFromIri')->willReturnCallback(function (string $iri, array $context): object {
            $this->lookups[] = $context;
            if (1 === preg_match('{\A/users/([0-9a-f-]{36})\z}', $iri, $match)) {
                return $this->entityManager->getReference(User::class, Uuid::fromString($match[1]));
            }
            if (self::PATH === $iri) {
                return new \stdClass();
            }
            throw new InvalidArgumentException('No route matches.');
        });

        return new ContributorsClaim('configured' === $publicKey ? ContributorsClaimSigner::publicKey() : $publicKey, $this->clock, $iriConverter, $registry ?? $this->registry, $this->tokenStorage, User::class, $additionalPublicKeys);
    }

    private function newUser(string $username): User
    {
        $user = new User();
        $user->setUsername($username)->setEmailAddress($username . '@example.com')->setPassword('x');
        $user->setCreatedAt(new \DateTimeImmutable())->setModifiedAt(new \DateTime());
        $this->entityManager->persist($user);
        $this->entityManager->flush();

        return $user;
    }
}
