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

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Silverback\ApiComponentsBundle\DependencyInjection\CompilerPass\RefreshTokenStorageCompilerPass;
use Symfony\Component\DependencyInjection\ContainerBuilder;

#[CoversClass(RefreshTokenStorageCompilerPass::class)]
final class RefreshTokenStorageCompilerPassTest extends TestCase
{
    public function test_the_options_reach_the_applications_own_handler(): void
    {
        $container = self::container(['connection' => 'redis']);
        $container->addCompilerPass(new RefreshTokenStorageCompilerPass());
        $container->compile();

        self::assertSame(['connection' => 'redis'], $container->get('app.storage')->options);
    }

    public function test_with_no_options_the_handler_keeps_its_own_arguments(): void
    {
        $container = self::container([]);
        $container->addCompilerPass(new RefreshTokenStorageCompilerPass());
        $container->compile();

        self::assertSame(['own' => true], $container->get('app.storage')->options);
    }

    /**
     * @param array<string, mixed> $options
     */
    private static function container(array $options): ContainerBuilder
    {
        $storage = new class {
            /**
             * @param array<string, mixed> $options
             */
            public function __construct(public readonly array $options = [])
            {
            }
        };
        $container = new ContainerBuilder();
        $container->setParameter(RefreshTokenStorageCompilerPass::HANDLER_ID_PARAMETER, 'app.storage');
        $container->setParameter(RefreshTokenStorageCompilerPass::OPTIONS_PARAMETER, $options);
        $container->register('app.real_storage', $storage::class)->setArgument('$options', ['own' => true]);
        $container->setAlias('app.storage', 'app.real_storage')->setPublic(true);

        return $container;
    }
}
