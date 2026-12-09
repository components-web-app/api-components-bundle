<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Tests\DependencyInjection\CompilerPass;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Silverback\ApiComponentsBundle\DependencyInjection\CompilerPass\AuthenticationHandlerReferenceCompilerPass;
use Symfony\Component\DependencyInjection\ChildDefinition;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Reference;

class AuthenticationHandlerReferenceCompilerPassTest extends TestCase
{
    #[DataProvider('customHandlers')]
    public function test_a_firewalls_copy_of_its_custom_handler_becomes_a_reference_so_decorators_apply(string $template): void
    {
        $container = new ContainerBuilder();
        $handler = $container->setDefinition('firewall.handler', new ChildDefinition($template));
        $handler->setArguments([new ChildDefinition('app.handler'), [], 'main']);

        (new AuthenticationHandlerReferenceCompilerPass())->process($container);

        self::assertEquals([new Reference('app.handler'), [], 'main'], $container->getDefinition('firewall.handler')->getArguments());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function customHandlers(): iterable
    {
        yield 'a success handler' => [AuthenticationHandlerReferenceCompilerPass::CUSTOM_SUCCESS_HANDLER];
        yield 'a failure handler' => [AuthenticationHandlerReferenceCompilerPass::CUSTOM_FAILURE_HANDLER];
    }

    public function test_a_copy_that_changes_the_handler_is_left_alone(): void
    {
        $container = new ContainerBuilder();
        $copy = (new ChildDefinition('app.handler'))->setArguments(['changed']);
        $container->setDefinition('firewall.handler', new ChildDefinition(AuthenticationHandlerReferenceCompilerPass::CUSTOM_SUCCESS_HANDLER))->setArguments([$copy]);

        (new AuthenticationHandlerReferenceCompilerPass())->process($container);

        self::assertSame($copy, $container->getDefinition('firewall.handler')->getArgument(0));
    }

    public function test_other_definitions_are_left_alone(): void
    {
        $container = new ContainerBuilder();
        $copy = new ChildDefinition('app.handler');
        $container->setDefinition('other', new ChildDefinition('app.other'))->setArguments([$copy]);
        $container->setDefinition('plain', new Definition(\stdClass::class, [$copy]));

        (new AuthenticationHandlerReferenceCompilerPass())->process($container);

        self::assertSame($copy, $container->getDefinition('other')->getArgument(0));
        self::assertSame($copy, $container->getDefinition('plain')->getArgument(0));
    }

    public function test_the_decorator_of_a_custom_success_handler_is_used_by_the_firewall(): void
    {
        $container = new ContainerBuilder();
        $container->setDefinition('app.handler', new Definition(\ArrayObject::class, [[]]));
        $container->setDefinition('app.decorator', (new Definition(\ArrayIterator::class, [[]]))->setDecoratedService('app.handler'));
        $container->setDefinition(AuthenticationHandlerReferenceCompilerPass::CUSTOM_SUCCESS_HANDLER, new Definition(\ReflectionObject::class, [null]))->setAbstract(true);
        $container->setDefinition('firewall.handler', new ChildDefinition(AuthenticationHandlerReferenceCompilerPass::CUSTOM_SUCCESS_HANDLER))
            ->replaceArgument(0, new ChildDefinition('app.handler'))
            ->setPublic(true);
        $container->addCompilerPass(new AuthenticationHandlerReferenceCompilerPass());

        $container->compile();

        $handler = $container->get('firewall.handler');
        self::assertInstanceOf(\ReflectionObject::class, $handler);
        self::assertSame(\ArrayIterator::class, $handler->getName());
    }
}
