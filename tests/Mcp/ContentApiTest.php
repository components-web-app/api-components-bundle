<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Tests\Mcp;

use ApiPlatform\Validator\Exception\ValidationException;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Silverback\ApiComponentsBundle\Helper\SubRequest\AccessControlledKernel;
use Silverback\ApiComponentsBundle\Helper\SubRequest\SubRequestKernel;
use Silverback\ApiComponentsBundle\Mcp\ContentApi;
use Silverback\ApiComponentsBundle\Mcp\ToolRefusedException;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestMatcher\PathRequestMatcher;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorage;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\Authorization\AccessDecisionManager;
use Symfony\Component\Security\Core\Authorization\Voter\RoleVoter;
use Symfony\Component\Security\Core\User\InMemoryUser;
use Symfony\Component\Security\Http\AccessMap;
use Symfony\Component\Security\Http\Firewall\AccessListener;
use Symfony\Component\Validator\ConstraintViolation;
use Symfony\Component\Validator\ConstraintViolationList;

#[CoversClass(ContentApi::class)]
#[CoversClass(AccessControlledKernel::class)]
#[CoversClass(ToolRefusedException::class)]
final class ContentApiTest extends TestCase
{
    private ?Request $sent = null;
    /** @var list<string> */
    private array $managers = [];

    protected function tearDown(): void
    {
        Request::setTrustedProxies([], -1);
    }

    public function test_only_the_deployment_and_the_content_reach_the_api(): void
    {
        $main = Request::create('https://api.example.com/mcp?published=true', 'POST', [], ['session' => 'x'], [], ['HTTP_AUTHORIZATION' => 'Bearer x', 'HTTP_X_HTTP_METHOD_OVERRIDE' => 'DELETE', 'HTTP_PATH' => '/x']);

        $this->api($main)->patch('/page/1', ['price' => 1.0]);

        self::assertSame('https://api.example.com/page/1', $this->sent->getUri());
        self::assertSame('PATCH', $this->sent->getMethod());
        self::assertSame('{"price":1.0}', $this->sent->getContent());
        self::assertSame('application/merge-patch+json', $this->sent->headers->get('content-type'));
        self::assertSame('application/ld+json', $this->sent->headers->get('accept'));
        self::assertSame([], $this->sent->cookies->all());
        self::assertSame([null, null, null], [$this->sent->headers->get('authorization'), $this->sent->headers->get('x-http-method-override'), $this->sent->headers->get('path')]);
    }

    public function test_a_post_is_json_ld_and_a_get_has_only_its_query(): void
    {
        $this->api()->post('/pages', []);
        self::assertSame(['POST', '{}', 'application/ld+json'], [$this->sent->getMethod(), $this->sent->getContent(), $this->sent->headers->get('content-type')]);

        $this->api()->get('/pages', ['search' => 'a&b=c', 'page' => 2]);
        self::assertSame(['GET', '/pages', ['search' => 'a&b=c', 'page' => '2']], [$this->sent->getMethod(), $this->sent->getPathInfo(), $this->sent->query->all()]);
    }

    public function test_the_access_control_of_the_application_is_enforced(): void
    {
        $this->api()->get('/editors/1');
        self::assertSame('/editors/1', $this->sent->getPathInfo());
        $this->sent = null;

        $this->assertRefused(403, 'Access Denied.', '/owners/1', fn () => $this->api()->get('/owners/1'));
        self::assertNull($this->sent);
    }

    public function test_the_access_control_sees_the_path_without_a_trusted_forwarded_prefix(): void
    {
        Request::setTrustedProxies(['127.0.0.1'], Request::HEADER_X_FORWARDED_PREFIX);
        $main = Request::create('/mcp', 'POST', [], [], [], ['HTTP_X_FORWARDED_PREFIX' => '/site']);

        $this->api($main)->get('/site/editors/1');
        self::assertSame('/editors/1', $this->sent->getPathInfo());

        $this->assertRefused(403, 'Access Denied.', '/site/owners/1', fn () => $this->api($main)->get('/site/owners/1'));
    }

    public function test_violations_name_their_fields(): void
    {
        $violations = new ConstraintViolationList([
            new ConstraintViolation('Too long.', null, [], null, 'title', null),
            new ConstraintViolation('Not allowed.', null, [], null, '', null),
        ]);

        $this->assertRefused(422, "title: Too long.\nNot allowed.", '/pages', fn () => $this->api(throws: new ValidationException($violations))->post('/pages', []));
    }

    public function test_a_client_error_is_a_refusal_and_anything_else_stays_an_exception(): void
    {
        $this->assertRefused(404, 'Gone', '/x', fn () => $this->api(throws: new NotFoundHttpException('Gone'))->get('/x'));
        $this->assertRefused(400, 'Mapped', '/x', fn () => $this->api(throws: new \DomainException('Mapped'))->get('/x'));

        foreach ([new \LogicException('Unmapped'), new \OutOfRangeException('Mapped to 500')] as $exception) {
            try {
                $this->api(throws: $exception)->get('/x');
                self::fail('The exception was swallowed.');
            } catch (\LogicException $thrown) {
                self::assertSame($exception, $thrown);
            }
        }
    }

    public function test_nothing_managed_is_left_for_the_next_call_to_flush(): void
    {
        $this->api()->get('/x');
        self::assertSame(['open cleared', 'closed reset'], $this->managers);

        $this->managers = [];
        $this->assertRefused(404, 'Gone', '/x', fn () => $this->api(throws: new NotFoundHttpException('Gone'))->get('/x'));
        self::assertSame(['open cleared', 'closed reset'], $this->managers);
    }

    private function assertRefused(int $status, string $message, string $iri, \Closure $call): void
    {
        try {
            $call();
        } catch (ToolRefusedException $exception) {
            self::assertSame([$status, $iri], [$exception->status, $exception->iri]);
            self::assertStringStartsWith($message, $exception->getMessage() . "\n");

            return;
        }
        self::fail('The call was not refused.');
    }

    private function api(?Request $main = null, ?\Throwable $throws = null): ContentApi
    {
        $kernel = self::createStub(HttpKernelInterface::class);
        $kernel->method('handle')->willReturnCallback(function (Request $request, int $type, bool $catch) use ($throws): Response {
            self::assertSame([HttpKernelInterface::SUB_REQUEST, false], [$type, $catch]);
            $this->sent = $request;

            return null === $throws ? new Response() : throw $throws;
        });
        $tokenStorage = new TokenStorage();
        $tokenStorage->setToken(new UsernamePasswordToken(new InMemoryUser('editor', null), 'main', ['ROLE_EDITOR']));
        $accessMap = new AccessMap();
        $accessMap->add(new PathRequestMatcher('^/editors'), ['ROLE_OTHER', 'ROLE_EDITOR']);
        $accessMap->add(new PathRequestMatcher('^/owners'), ['ROLE_OWNER']);
        $accessListener = new AccessListener($tokenStorage, new AccessDecisionManager([new RoleVoter()]), $accessMap);
        $requestStack = new RequestStack();
        $requestStack->push($main ?? Request::create('/mcp', 'POST'));

        return new ContentApi(
            new SubRequestKernel(new AccessControlledKernel($kernel, $accessListener)),
            $requestStack,
            $this->registry(),
            [\DomainException::class => 400, \OutOfRangeException::class => 500],
        );
    }

    private function registry(): ManagerRegistry
    {
        $open = self::createStub(EntityManagerInterface::class);
        $open->method('isOpen')->willReturn(true);
        $open->method('clear')->willReturnCallback(function (): void {
            $this->managers[] = 'open cleared';
        });
        $closed = self::createStub(EntityManagerInterface::class);
        $closed->method('isOpen')->willReturn(false);
        $registry = self::createStub(ManagerRegistry::class);
        $registry->method('getManagers')->willReturn(['open' => $open, 'closed' => $closed]);
        $registry->method('resetManager')->willReturnCallback(function (string $name) use ($open): EntityManagerInterface {
            $this->managers[] = $name . ' reset';

            return $open;
        });

        return $registry;
    }
}
