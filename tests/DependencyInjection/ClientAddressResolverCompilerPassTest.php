<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Tests\DependencyInjection;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Silverback\ApiComponentsBundle\DependencyInjection\CompilerPass\ClientAddressResolverCompilerPass;
use Silverback\ApiComponentsBundle\Security\ClientAddressResolverInterface;
use Silverback\ApiComponentsBundle\Security\ClientIpAddressResolver;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Exception\LogicException;

#[CoversClass(ClientAddressResolverCompilerPass::class)]
final class ClientAddressResolverCompilerPassTest extends TestCase
{
    public function test_the_client_address_resolver_must_exist_and_implement_the_interface(): void
    {
        $container = new ContainerBuilder();
        (new ClientAddressResolverCompilerPass())->process($container);
        $container->setParameter('app.resolver_class', ClientIpAddressResolver::class);
        $container->register('app.resolver', '%app.resolver_class%');
        $container->setAlias(ClientAddressResolverInterface::SERVICE_ID, 'app.resolver');
        (new ClientAddressResolverCompilerPass())->process($container);

        $refusals = [];
        foreach (['app.missing' => null, 'app.other' => \stdClass::class, 'app.unknown_class' => 'App\\Missing'] as $id => $class) {
            if (null !== $class) {
                $container->register($id, $class);
            }
            $container->setAlias(ClientAddressResolverInterface::SERVICE_ID, $id);
            try {
                (new ClientAddressResolverCompilerPass())->process($container);
            } catch (LogicException $exception) {
                $refusals[] = $exception->getMessage();
            }
        }

        self::assertSame([
            'silverback_api_components.client_address_resolver names the service "app.missing", which does not exist.',
            'silverback_api_components.client_address_resolver names the service "app.other", which does not implement ' . ClientAddressResolverInterface::class . '.',
            'silverback_api_components.client_address_resolver names the service "app.unknown_class", which does not implement ' . ClientAddressResolverInterface::class . '.',
        ], $refusals);
    }
}
