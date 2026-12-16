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
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorage;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\User\InMemoryUser;

#[CoversClass(AssistantContext::class)]
final class AssistantContextTest extends TestCase
{
    public static function contexts(): iterable
    {
        $user = new InMemoryUser('admin', null, ['ROLE_CMS_ADMIN']);
        $normal = new UsernamePasswordToken($user, 'main', $user->getRoles());
        $assistant = new AssistantToken($user, 'assistant', $user->getRoles());
        $ours = ToolGate::ENDPOINT_ROUTE;

        yield 'an admin in the CMS' => [['api_pages_patch'], $normal, false, false, false];
        yield 'the console' => [[], null, false, false, false];
        yield 'our endpoint with sign-in off' => [[$ours], $normal, true, false, true];
        yield 'an assistant at our endpoint' => [[$ours], $assistant, true, true, true];
        yield 'a sub-request of a tool call' => [[$ours, 'api_pages_patch'], $normal, true, false, true];
        yield 'our route only as a sub-request' => [['_mcp_endpoint_default', $ours], $normal, false, false, false];
        yield 'an assistant token anywhere' => [['api_pages_patch'], $assistant, false, true, true];
    }

    /**
     * @param list<string> $routes
     */
    #[DataProvider('contexts')]
    public function test_an_assistant_is_one_signed_in_as_an_assistant_or_a_call_at_our_endpoint(array $routes, ?object $token, bool $isAtEndpoint, bool $isSignedIn, bool $isActive): void
    {
        $requestStack = new RequestStack();
        foreach ($routes as $route) {
            $requestStack->push(new Request(attributes: ['_route' => $route]));
        }
        $tokenStorage = new TokenStorage();
        $tokenStorage->setToken($token);
        $context = new AssistantContext($requestStack, $tokenStorage);

        self::assertSame([$isAtEndpoint, $isSignedIn, $isActive], [$context->isAtEndpoint(), $context->isSignedIn(), $context->isActive()]);
    }
}
