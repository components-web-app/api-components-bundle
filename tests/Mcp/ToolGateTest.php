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

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Silverback\ApiComponentsBundle\Mcp\AssistantContext;
use Silverback\ApiComponentsBundle\Mcp\SignIn\Security\AssistantToken;
use Silverback\ApiComponentsBundle\Mcp\ToolGate;
use Silverback\ApiComponentsBundle\Mcp\ToolRefusedException;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorage;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\User\InMemoryUser;

#[CoversClass(ToolGate::class)]
#[CoversClass(AssistantContext::class)]
final class ToolGateTest extends TestCase
{
    public static function calls(): iterable
    {
        $user = new InMemoryUser('admin', null, ['ROLE_SUPER_ADMIN']);
        $normal = new UsernamePasswordToken($user, 'main', $user->getRoles());
        $assistant = new AssistantToken($user, 'assistant', $user->getRoles());
        $ours = ToolGate::ENDPOINT_ROUTE;

        yield 'sign-in off, our endpoint' => [false, [$ours], $normal, true];
        yield 'sign-in off, another server' => [false, ['_mcp_endpoint_default'], $normal, false];
        yield 'sign-in off, the console' => [false, [], $normal, false];
        yield 'sign-in off, our route only as a sub-request' => [false, ['_mcp_endpoint_default', $ours], $normal, false];
        yield 'sign-in on, an assistant at our endpoint' => [true, [$ours], $assistant, true];
        yield 'sign-in on, a normal sign-in at our endpoint' => [true, [$ours], $normal, false];
        yield 'sign-in on, nobody at our endpoint' => [true, [$ours], null, false];
        yield 'sign-in on, an assistant at another server' => [true, ['_mcp_endpoint_default'], $assistant, false];
        yield 'sign-in on, the console' => [true, [], $assistant, false];
    }

    /**
     * @param list<string> $routes
     */
    #[DataProvider('calls')]
    public function test_a_tool_runs_only_at_our_endpoint_and_with_sign_in_only_for_an_assistant(bool $isSignInEnabled, array $routes, ?object $token, bool $isOpen): void
    {
        $requestStack = new RequestStack();
        foreach ($routes as $route) {
            $requestStack->push(new Request(attributes: ['_route' => $route]));
        }
        $tokenStorage = new TokenStorage();
        $tokenStorage->setToken($token);
        $status = null;
        try {
            (new ToolGate(new AssistantContext($requestStack, $tokenStorage), $isSignInEnabled))->assertOpen();
        } catch (ToolRefusedException $exception) {
            $status = $exception->status;
        }

        self::assertSame($isOpen ? null : 403, $status);
    }
}
