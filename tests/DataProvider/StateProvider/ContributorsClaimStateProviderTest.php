<?php

/*
 * This file is part of the CWA API Bundle
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Cwa\ApiBundle\Tests\DataProvider\StateProvider;

use ApiPlatform\Metadata\GraphQl\Query;
use ApiPlatform\Metadata\IriConverterInterface;
use ApiPlatform\Metadata\Patch;
use ApiPlatform\State\ProviderInterface;
use Cwa\ApiBundle\DataProvider\StateProvider\ContributorsClaimStateProvider;
use Cwa\ApiBundle\Exception\ContributorsClaimRefusedException;
use Cwa\ApiBundle\Helper\ChangeHistory\ContributorsClaim;
use Cwa\ApiBundle\Tests\Functional\TestBundle\Entity\User;
use Cwa\ApiBundle\Tests\Helper\ChangeHistory\ChangeHistoryDatabaseTrait;
use Cwa\ApiBundle\Tests\Helper\ChangeHistory\ContributorsClaimSigner;
use PHPUnit\Framework\TestCase;
use Ramsey\Uuid\Uuid;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorage;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

final class ContributorsClaimStateProviderTest extends TestCase
{
    use ChangeHistoryDatabaseTrait;

    private TokenStorage $tokenStorage;

    protected function setUp(): void
    {
        $this->setUpChangeHistoryDatabase();
        $this->tokenStorage = new TokenStorage();
    }

    public function test_the_contributors_of_a_valid_claim_are_kept_on_the_request_after_the_read(): void
    {
        $saver = $this->newUser('saver');
        $bea = $this->newUser('bea');
        $this->tokenStorage->setToken(new UsernamePasswordToken($saver, 'main', []));
        $header = ContributorsClaimSigner::sign([
            'htm' => 'PATCH',
            'htu' => '/component/x',
            'body_sha256' => hash('sha256', '{}'),
            'if_match' => '"1"',
            'sub' => '/users/' . $saver->getId(),
            'contributors' => ['/users/' . $bea->getId()],
        ], $this->clock->now()->getTimestamp(), $this->clock->now()->getTimestamp() + 60);
        $request = $this->request($header);
        $data = new \stdClass();
        $inner = $this->createMock(ProviderInterface::class);
        $inner->expects(self::once())->method('provide')->with($operation = new Patch(), ['id' => 'x'], ['request' => $request])->willReturn($data);

        self::assertSame($data, $this->provider($inner)->provide($operation, ['id' => 'x'], ['request' => $request]));
        self::assertSame([['id' => strtolower((string) $bea->getId()), 'username' => 'bea']], $request->attributes->get(ContributorsClaim::REQUEST_ATTRIBUTE));
    }

    public function test_a_request_without_a_claim_keeps_no_contributors(): void
    {
        $request = Request::create('/component/x', 'PATCH');

        $this->provider($this->returning(null))->provide(new Patch(), [], ['request' => $request]);

        self::assertFalse($request->attributes->has(ContributorsClaim::REQUEST_ATTRIBUTE));
    }

    public function test_a_refused_claim_fails_the_request_after_the_read(): void
    {
        $request = $this->request('not-a-token');

        $this->expectException(ContributorsClaimRefusedException::class);

        $this->provider($this->returning(new \stdClass()))->provide(new Patch(), [], ['request' => $request]);
    }

    public function test_a_read_refused_by_its_security_checks_no_claim(): void
    {
        $inner = $this->createStub(ProviderInterface::class);
        $inner->method('provide')->willThrowException(new AccessDeniedException());

        $this->expectException(AccessDeniedException::class);

        $this->provider($inner)->provide(new Patch(), [], ['request' => $this->request('not-a-token')]);
    }

    public function test_an_operation_that_is_not_http_or_has_no_request_checks_no_claim(): void
    {
        $data = new \stdClass();
        $request = $this->request('not-a-token');

        self::assertSame($data, $this->provider($this->returning($data))->provide(new Query(), [], ['request' => $request]));
        self::assertSame($data, $this->provider($this->returning($data))->provide(new Patch(), [], ['request' => 'not a request']));
        self::assertFalse($request->attributes->has(ContributorsClaim::REQUEST_ATTRIBUTE));
    }

    public function test_a_read_checks_no_claim(): void
    {
        $request = Request::create('/component/x', 'GET', server: ['HTTP_X_CWA_CONTRIBUTORS' => 'not-a-token']);

        $this->provider($this->returning(null))->provide(new Patch(), [], ['request' => $request]);

        self::assertFalse($request->attributes->has(ContributorsClaim::REQUEST_ATTRIBUTE));
    }

    public function test_the_request_an_error_is_rendered_with_checks_no_claim(): void
    {
        $request = $this->request('not-a-token');
        $request->attributes->set('exception', new \RuntimeException());

        $this->provider($this->returning(null))->provide(new Patch(), [], ['request' => $request]);

        self::assertFalse($request->attributes->has(ContributorsClaim::REQUEST_ATTRIBUTE));
    }

    /**
     * @return ProviderInterface<object>
     */
    private function returning(?object $data): ProviderInterface
    {
        $inner = $this->createStub(ProviderInterface::class);
        $inner->method('provide')->willReturn($data);

        return $inner;
    }

    /**
     * @param ProviderInterface<object> $inner
     */
    private function provider(ProviderInterface $inner): ContributorsClaimStateProvider
    {
        $iriConverter = $this->createStub(IriConverterInterface::class);
        $iriConverter->method('getIriFromResource')->willReturnCallback(static fn (object|string $resource): string => $resource instanceof User ? '/users/' . $resource->getId() : '/x');
        $iriConverter->method('getResourceFromIri')->willReturnCallback(fn (string $iri): object => $this->entityManager->getReference(User::class, Uuid::fromString(substr($iri, \strlen('/users/')))));

        return new ContributorsClaimStateProvider($inner, new ContributorsClaim(ContributorsClaimSigner::publicKey(), $this->clock, $iriConverter, $this->registry, $this->tokenStorage, User::class));
    }

    private function request(string $header): Request
    {
        return Request::create('/component/x', 'PATCH', server: ['HTTP_IF_MATCH' => '"1"', 'HTTP_X_CWA_CONTRIBUTORS' => $header], content: '{}');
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
