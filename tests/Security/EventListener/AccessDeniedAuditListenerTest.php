<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Tests\Security\EventListener;

use ApiPlatform\Metadata\Exception\InvalidArgumentException;
use ApiPlatform\Metadata\IriConverterInterface;
use Lexik\Bundle\JWTAuthenticationBundle\Exception\ExpiredTokenException;
use Lexik\Bundle\JWTAuthenticationBundle\Exception\InvalidTokenException;
use Lexik\Bundle\JWTAuthenticationBundle\Exception\JWTDecodeFailureException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Silverback\ApiComponentsBundle\Exception\SessionEndedException;
use Silverback\ApiComponentsBundle\Helper\AuditLog\AuditLog;
use Silverback\ApiComponentsBundle\Security\AttemptCounter;
use Silverback\ApiComponentsBundle\Security\ClientIpAddressResolver;
use Silverback\ApiComponentsBundle\Security\EventListener\AccessDeniedAuditListener;
use Silverback\ApiComponentsBundle\Tests\Functional\TestBundle\Entity\User;
use Silverback\ApiComponentsBundle\Tests\Helper\AuditLog\AuditLogDatabaseTrait;
use Silverback\ApiComponentsBundle\Tests\Security\AttemptCounterDatabase;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorage;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\Exception\AuthenticationCredentialsNotFoundException;
use Symfony\Component\Security\Core\Exception\AuthenticationException;
use Symfony\Component\Security\Core\Exception\BadCredentialsException;
use Symfony\Component\Security\Core\Exception\UserNotFoundException;
use Symfony\Component\Security\Http\Authenticator\AuthenticatorInterface;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\UserBadge;
use Symfony\Component\Security\Http\Authenticator\Passport\Credentials\PasswordCredentials;
use Symfony\Component\Security\Http\Authenticator\Passport\Passport;
use Symfony\Component\Security\Http\Authenticator\Passport\SelfValidatingPassport;
use Symfony\Component\Security\Http\Event\LoginFailureEvent;

final class AccessDeniedAuditListenerTest extends TestCase
{
    use AuditLogDatabaseTrait;

    private TokenStorage $tokens;
    private AuditLog $auditLog;
    private AttemptCounter $counter;
    private AccessDeniedAuditListener $listener;
    private User $alice;

    protected function setUp(): void
    {
        $this->setUpAuditLogDatabase();
        $this->tokens = new TokenStorage();
        $requests = new RequestStack();
        $requests->push(Request::create('/', server: ['REMOTE_ADDR' => '2001:db8:1:2::7']));
        $iriConverter = $this->createStub(IriConverterInterface::class);
        $iriConverter->method('getIriFromResource')->willReturnCallback(static fn (object $resource): string => $resource instanceof User ? '/users/' . $resource->getUsername() : throw new InvalidArgumentException('Not a resource.'));
        $this->auditLog = new AuditLog($this->writer(), $this->tokens, $requests, new ClientIpAddressResolver(), $iriConverter, bin2hex(random_bytes(16)));
        $entityManager = AttemptCounterDatabase::entityManager(['driver' => 'pdo_sqlite', 'memory' => true]);
        AttemptCounterDatabase::recreateSchema($entityManager, true);
        $this->counter = new AttemptCounter(AttemptCounterDatabase::registry($entityManager), $this->clock);
        $this->listener = new AccessDeniedAuditListener($this->auditLog, $this->tokens, new ClientIpAddressResolver(), $this->counter);
        $this->alice = self::user('alice');
    }

    public function test_a_signed_in_user_refused_a_resource_is_recorded_against_it(): void
    {
        $this->signIn($this->alice);

        $this->listener->onKernelResponse($this->forbidden(data: self::user('bob')));

        self::assertSame([['access_denied', 'failure', 'forbidden', 'alice', '/users/bob', 'User', 'bob', 'user']], $this->summary());
    }

    public function test_a_refusal_whose_data_is_not_a_resource_has_no_target(): void
    {
        $this->signIn($this->alice);

        $this->listener->onKernelResponse($this->forbidden(data: new \stdClass()));
        $this->listener->onKernelResponse($this->forbidden(data: ['/users/bob'], reason: 'other'));

        self::assertSame([['access_denied', 'failure', 'forbidden', 'alice', null, null, null, 'user'], ['access_denied', 'failure', 'other', 'alice', null, null, null, 'user']], $this->summary());
    }

    public function test_only_a_forbidden_main_response_to_a_signed_in_user_is_recorded(): void
    {
        $this->listener->onKernelResponse($this->forbidden());
        $this->signIn($this->alice);
        $this->listener->onKernelResponse($this->forbidden(requestType: HttpKernelInterface::SUB_REQUEST));
        $this->listener->onKernelResponse($this->event(new Response('', 401)));
        $this->listener->onKernelResponse($this->event(new Response('', 404)));

        self::assertSame([], $this->rows());
    }

    /**
     * @return iterable<string, array{mixed, string}>
     */
    public static function reasons(): iterable
    {
        yield 'a reason the response names' => ['use_disable', 'use_disable'];
        yield 'a reason of 64 characters' => ['a' . str_repeat('b', 63), 'a' . str_repeat('b', 63)];
        yield 'a reason of 65 characters' => ['a' . str_repeat('b', 64), 'forbidden'];
        yield 'a reason with capitals' => ['Use_disable', 'forbidden'];
        yield 'a reason starting with a digit' => ['1_reason', 'forbidden'];
        yield 'a reason with a space' => ['use disable', 'forbidden'];
        yield 'a reason with a line break after it' => ["use_disable\n", 'forbidden'];
        yield 'a reason with a digit after its first letter' => ['r2', 'r2'];
        yield 'a reason that is not a string' => [7, 'forbidden'];
        yield 'no reason' => [null, 'forbidden'];
    }

    #[DataProvider('reasons')]
    public function test_the_reason_is_the_responses_own_when_it_is_a_short_identifier(mixed $reason, string $recorded): void
    {
        $this->signIn($this->alice);

        $this->listener->onKernelResponse($this->event(new JsonResponse(null === $reason ? ['title' => 'Forbidden'] : ['reason' => $reason], 403)));

        self::assertSame([$recorded], array_column($this->rows(), 'reason'));
    }

    public function test_a_response_that_is_not_json_is_recorded_as_forbidden(): void
    {
        $this->signIn($this->alice);
        $file = tempnam(sys_get_temp_dir(), 'cwa');
        \assert(\is_string($file));

        $this->listener->onKernelResponse($this->event(new Response('<html>Forbidden</html>', 403)));
        $this->listener->onKernelResponse($this->event(new BinaryFileResponse($file, 403), data: self::user('bob')));
        unlink($file);

        self::assertSame([['forbidden', null], ['forbidden', '/users/bob']], array_map(static fn (array $row): array => [$row['reason'], $row['target_iri']], $this->rows()));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function expectedReasons(): iterable
    {
        foreach (AccessDeniedAuditListener::EXPECTED_REASONS as $reason) {
            yield $reason => [$reason];
        }
    }

    #[DataProvider('expectedReasons')]
    public function test_a_refusal_the_front_end_expects_is_not_recorded(string $reason): void
    {
        $this->signIn($this->alice);

        $this->listener->onKernelResponse($this->forbidden(reason: $reason));

        self::assertSame([], $this->rows());
    }

    public function test_the_expected_reasons_are_the_enrolment_reauthentication_and_publish_permission_answers(): void
    {
        self::assertSame([
            'two_factor_enrolment_required',
            'sso_reauthentication_required',
            'publish_permission_live_change',
            'publish_permission_publish',
            'publish_permission_published_version',
            'publish_permission_delete',
            'publish_permission_new_draft_only',
            'publish_permission_empty_group',
        ], array_values(AccessDeniedAuditListener::EXPECTED_REASONS));
    }

    public function test_one_refusal_is_recorded_once_per_user_reason_and_target_in_its_window(): void
    {
        $bob = self::user('bob');
        $this->signIn($this->alice);
        $this->listener->onKernelResponse($this->forbidden(data: $bob));
        $this->listener->onKernelResponse($this->forbidden(data: $bob));
        $this->listener->onKernelResponse($this->forbidden(data: self::user('carol')));
        $this->listener->onKernelResponse($this->forbidden(data: $bob, reason: 'other'));
        $this->signIn(self::user('dave'));
        $this->listener->onKernelResponse($this->forbidden(data: $bob));
        $this->signIn($this->alice);
        $this->clock->sleep(299);
        $this->listener->onKernelResponse($this->forbidden(data: $bob));
        $this->clock->sleep(1);
        $this->listener->onKernelResponse($this->forbidden(data: $bob));

        self::assertSame([['alice', 'forbidden', 'bob'], ['alice', 'forbidden', 'carol'], ['alice', 'other', 'bob'], ['dave', 'forbidden', 'bob'], ['alice', 'forbidden', 'bob']], $this->actorReasonTarget());
    }

    public function test_each_refusal_is_counted_under_its_reason_subject_and_target(): void
    {
        $this->signIn($this->alice);
        $this->listener->onKernelResponse($this->forbidden(data: self::user('bob')));
        $this->listener->onKernelResponse($this->forbidden(reason: 'other'));
        $this->listener->onLoginFailure($this->failure(new BadCredentialsException()));
        $this->listener->onLoginFailure($this->failure(SessionEndedException::revoked()->asInvalidToken(), new SelfValidatingPassport(new UserBadge('alice', fn (): User => $this->alice))));

        foreach ([
            "audit_log_access_denied:forbidden\0user:alice\0/users/bob",
            "audit_log_access_denied:other\0user:alice\0",
            "audit_log_access_denied:invalid_token\0network:20010db800010002\0",
            "audit_log_access_denied:session_revoked\0network:20010db800010002\0/users/alice",
        ] as $key) {
            self::assertFalse($this->counter->consume($key, 1, AccessDeniedAuditListener::WINDOW_SECONDS)->isAccepted(), $key);
        }
    }

    public function test_a_counter_that_cannot_count_records_every_refusal(): void
    {
        $entityManager = AttemptCounterDatabase::entityManager(['driver' => 'pdo_sqlite', 'memory' => true]);
        $listener = new AccessDeniedAuditListener($this->auditLog, $this->tokens, new ClientIpAddressResolver(), new AttemptCounter(AttemptCounterDatabase::registry($entityManager), $this->clock));
        $this->signIn($this->alice);

        $listener->onKernelResponse($this->forbidden());
        $listener->onKernelResponse($this->forbidden());
        $listener->onLoginFailure($this->failure(new BadCredentialsException()));
        $listener->onLoginFailure($this->failure(new BadCredentialsException()));

        self::assertSame(['forbidden', 'forbidden', 'invalid_token', 'invalid_token'], array_column($this->rows(), 'reason'));
    }

    public function test_a_counter_inside_a_transaction_records_the_refusal(): void
    {
        $entityManager = AttemptCounterDatabase::entityManager(['driver' => 'pdo_sqlite', 'memory' => true]);
        AttemptCounterDatabase::recreateSchema($entityManager, true);
        $entityManager->getConnection()->beginTransaction();
        $listener = new AccessDeniedAuditListener($this->auditLog, $this->tokens, new ClientIpAddressResolver(), new AttemptCounter(AttemptCounterDatabase::registry($entityManager), $this->clock));
        $this->signIn($this->alice);

        $listener->onKernelResponse($this->forbidden());
        $listener->onKernelResponse($this->forbidden());

        self::assertCount(2, $this->rows());
    }

    /**
     * @return iterable<string, array{AuthenticationException}>
     */
    public static function refusedCredentials(): iterable
    {
        yield 'a bad token' => [new BadCredentialsException()];
        yield 'a JWT that does not decode' => [new InvalidTokenException('Invalid JWT Token', 0, new JWTDecodeFailureException(JWTDecodeFailureException::INVALID_TOKEN, 'Invalid JWT Token'))];
        yield 'a JWT whose user is gone' => [new UserNotFoundException()];
    }

    #[DataProvider('refusedCredentials')]
    public function test_refused_credentials_are_recorded_as_an_invalid_token_from_the_network(AuthenticationException $exception): void
    {
        $this->listener->onLoginFailure($this->failure($exception));

        self::assertSame([['access_denied', 'failure', 'invalid_token', null, null, null, null, 'anonymous']], $this->summary());
    }

    /**
     * @return iterable<string, array{AuthenticationException}>
     */
    public static function routineFailures(): iterable
    {
        yield 'no credentials' => [new AuthenticationCredentialsNotFoundException()];
        yield 'no credentials, wrapped' => [new BadCredentialsException('', 0, new AuthenticationCredentialsNotFoundException())];
        yield 'an expired JWT' => [new ExpiredTokenException()];
        yield 'an expired JWT, wrapped' => [new BadCredentialsException('', 0, new ExpiredTokenException())];
        yield 'an idle session' => [SessionEndedException::idle()->asInvalidToken()];
        yield 'a session past its maximum age' => [SessionEndedException::tooOld()->asInvalidToken()];
        yield 'a refresh of a session past its maximum age' => [new InvalidTokenException('Invalid JWT Token', 0, SessionEndedException::tooOld()->asDecodeFailure())];
        yield 'a refresh already recorded as revoked' => [new InvalidTokenException('Invalid JWT Token', 0, SessionEndedException::revoked(true)->asDecodeFailure())];
    }

    #[DataProvider('routineFailures')]
    public function test_routine_failures_are_not_recorded(AuthenticationException $exception): void
    {
        $this->listener->onLoginFailure($this->failure($exception));

        self::assertSame([], $this->rows());
    }

    public function test_a_password_failure_is_left_to_the_sign_in_entry(): void
    {
        $this->listener->onLoginFailure($this->failure(new BadCredentialsException(), new Passport(new UserBadge('alice', fn (): User => $this->alice), new PasswordCredentials('wrong'))));

        self::assertSame([], $this->rows());
    }

    public function test_a_jwt_whose_session_ended_is_recorded_as_revoked_against_its_user(): void
    {
        $this->listener->onLoginFailure($this->failure(SessionEndedException::revoked()->asInvalidToken(), new SelfValidatingPassport(new UserBadge('alice', fn (): User => $this->alice))));
        $this->listener->onLoginFailure($this->failure(new InvalidTokenException('Invalid JWT Token', 0, SessionEndedException::revoked()->asDecodeFailure()), new SelfValidatingPassport(new UserBadge('bob', static fn (): User => throw new UserNotFoundException()))));

        self::assertSame([['access_denied', 'failure', 'session_revoked', null, '/users/alice', 'User', 'alice', 'anonymous'], ['access_denied', 'failure', 'session_revoked', null, null, null, null, 'anonymous']], $this->summary());
    }

    public function test_refused_credentials_are_recorded_once_per_network_reason_and_target_in_its_window(): void
    {
        $alice = new SelfValidatingPassport(new UserBadge('alice', fn (): User => $this->alice));
        $this->listener->onLoginFailure($this->failure(new BadCredentialsException()));
        $this->listener->onLoginFailure($this->failure(new BadCredentialsException(), address: '2001:db8:1:2::8'));
        $this->listener->onLoginFailure($this->failure(new BadCredentialsException(), address: '2001:db8:1:3::7'));
        $this->listener->onLoginFailure($this->failure(new BadCredentialsException(), address: '192.0.2.1'));
        $this->listener->onLoginFailure($this->failure(new BadCredentialsException(), address: '192.0.2.2'));
        $this->listener->onLoginFailure($this->failure(new BadCredentialsException(), $alice));
        $this->listener->onLoginFailure($this->failure(SessionEndedException::revoked()->asInvalidToken(), $alice));
        $this->clock->sleep(300);
        $this->listener->onLoginFailure($this->failure(new BadCredentialsException()));

        self::assertSame([
            ['invalid_token', null],
            ['invalid_token', null],
            ['invalid_token', null],
            ['invalid_token', null],
            ['invalid_token', '/users/alice'],
            ['session_revoked', '/users/alice'],
            ['invalid_token', null],
        ], array_map(static fn (array $row): array => [$row['reason'], $row['target_iri']], $this->rows()));
    }

    private function signIn(User $user): void
    {
        $this->tokens->setToken(new UsernamePasswordToken($user, 'main', ['ROLE_USER']));
    }

    private function forbidden(mixed $data = null, string $reason = 'forbidden', int $requestType = HttpKernelInterface::MAIN_REQUEST): ResponseEvent
    {
        return $this->event(new JsonResponse(['reason' => $reason], 403), $data, $requestType);
    }

    private function event(Response $response, mixed $data = null, int $requestType = HttpKernelInterface::MAIN_REQUEST): ResponseEvent
    {
        $request = Request::create('/');
        $request->attributes->set('data', $data);

        return new ResponseEvent($this->createStub(HttpKernelInterface::class), $request, $requestType, $response);
    }

    private function failure(AuthenticationException $exception, ?Passport $passport = null, string $address = '2001:db8:1:2::7'): LoginFailureEvent
    {
        return new LoginFailureEvent($exception, $this->createStub(AuthenticatorInterface::class), Request::create('/', server: ['REMOTE_ADDR' => $address]), null, 'main', $passport);
    }

    private static function user(string $username): User
    {
        $user = new User();
        $user->setUsername($username);

        return $user;
    }

    /**
     * @return list<list<mixed>>
     */
    private function summary(): array
    {
        return array_map(static fn (array $row): array => [$row['event'], $row['outcome'], $row['reason'], $row['actor_username'], $row['target_iri'], $row['target_type'], $row['target_label'], $row['source']], $this->rows());
    }

    /**
     * @return list<list<mixed>>
     */
    private function actorReasonTarget(): array
    {
        return array_map(static fn (array $row): array => [$row['actor_username'], $row['reason'], $row['target_label']], $this->rows());
    }
}
