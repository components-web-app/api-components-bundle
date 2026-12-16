<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Cwa\ApiBundle\Resources\config;

use ApiPlatform\Metadata\IriConverterInterface;
use Cwa\ApiBundle\AttributeReader\PublishableAttributeReader;
use Cwa\ApiBundle\Maker\MakeApiComponent;
use Cwa\ApiBundle\Maker\MakeCwaScaffold;
use Cwa\ApiBundle\Maker\MakePageData;
use Cwa\ApiBundle\Maker\MakeRenameComponent;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\DependencyInjection\Reference;

return static function (ContainerConfigurator $container): void {
    $services = $container->services();

    $services->set('silverback.api_components.maker.make_api_component', MakeApiComponent::class)
        ->tag('maker.command')
        ->public();

    $services->alias(MakeApiComponent::class, 'silverback.api_components.maker.make_api_component');

    $services->set('silverback.api_components.maker.make_page_data', MakePageData::class)
        ->tag('maker.command')
        ->public();

    $services->alias(MakePageData::class, 'silverback.api_components.maker.make_page_data');

    $services->set('silverback.api_components.maker.make_cwa_scaffold', MakeCwaScaffold::class)
        ->args([new Reference(PublishableAttributeReader::class)])
        ->tag('maker.command')
        ->public();

    $services->alias(MakeCwaScaffold::class, 'silverback.api_components.maker.make_cwa_scaffold');

    $services->set('silverback.api_components.maker.make_rename_component', MakeRenameComponent::class)
        ->args([
            new Reference(IriConverterInterface::class),
            new Reference(ManagerRegistry::class),
            new Reference('doctrine.migrations.dependency_factory', ContainerInterface::NULL_ON_INVALID_REFERENCE),
        ])
        ->tag('maker.command')
        ->public();

    $services->alias(MakeRenameComponent::class, 'silverback.api_components.maker.make_rename_component');
};
