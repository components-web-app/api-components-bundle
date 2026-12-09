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

use Mcp\Schema\JsonRpc\Error;
use Mcp\Schema\JsonRpc\Response;
use Mcp\Schema\Request\CallToolRequest;
use Mcp\Schema\Result\CallToolResult;
use Mcp\Server\Handler\Request\RequestHandlerInterface;
use Mcp\Server\Session\SessionInterface;
use Monolog\Handler\TestHandler;
use Monolog\Logger;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Silverback\ApiComponentsBundle\Mcp\LoggedToolHandler;
use Silverback\ApiComponentsBundle\Mcp\State\ToolStateProcessor;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorage;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\User\InMemoryUser;

#[CoversClass(LoggedToolHandler::class)]
final class LoggedToolHandlerTest extends TestCase
{
    private TestHandler $log;

    protected function setUp(): void
    {
        $this->log = new TestHandler();
    }

    public function test_a_result_is_logged_with_its_status_and_iri(): void
    {
        $response = new Response('1', new CallToolResult([], false, null, [ToolStateProcessor::STATUS_META => 201, ToolStateProcessor::IRI_META => '/page/1']));

        self::assertSame($response, $this->handle('create_page', static fn () => $response));

        $this->assertLogged(['user' => 'admin', 'tool' => 'create_page', 'iri' => '/page/1', 'status' => 201]);
    }

    public function test_a_call_refused_before_the_tool_runs_is_logged(): void
    {
        $this->handle('create_page', static fn () => Error::forInternalError('Access Denied.', '1'));

        $this->assertLogged(['user' => 'admin', 'tool' => 'create_page', 'iri' => null, 'status' => 'refused']);
    }

    public function test_a_call_that_throws_is_logged(): void
    {
        try {
            $this->handle('create_page', static fn () => throw new \LogicException('Broken'));
            self::fail('The exception was swallowed.');
        } catch (\LogicException $exception) {
            self::assertSame('Broken', $exception->getMessage());
        }

        $this->assertLogged(['user' => 'admin', 'tool' => 'create_page', 'iri' => null, 'status' => 'failed']);
    }

    public function test_a_tool_of_the_application_is_not_logged(): void
    {
        $this->handle('application_tool', static fn () => Error::forInternalError('x', '1'));

        self::assertSame([], $this->log->getRecords());
    }

    private function handle(string $tool, \Closure $answer): Response|Error
    {
        $decorated = self::createStub(RequestHandlerInterface::class);
        $decorated->method('handle')->willReturnCallback($answer);
        $decorated->method('supports')->willReturn(true);
        $tokenStorage = new TokenStorage();
        $tokenStorage->setToken(new UsernamePasswordToken(new InMemoryUser('admin', null), 'main'));
        $handler = new LoggedToolHandler($decorated, $tokenStorage, new Logger('test', [$this->log]));
        $request = new CallToolRequest($tool, ['secret' => 'x']);
        self::assertTrue($handler->supports($request));

        return $handler->handle($request, self::createStub(SessionInterface::class));
    }

    /**
     * @param array<string, mixed> $context
     */
    private function assertLogged(array $context): void
    {
        self::assertCount(1, $this->log->getRecords());
        self::assertSame(['MCP tool call', 'Info', $context], [$this->log->getRecords()[0]->message, $this->log->getRecords()[0]->level->name, $this->log->getRecords()[0]->context]);
    }
}
