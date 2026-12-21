<?php

/*
 * This file is part of the CWA API Bundle
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Cwa\ApiBundle\Resources\config;

use ApiPlatform\Metadata\IriConverterInterface;
use Cwa\ApiBundle\AttributeReader\PublishableAttributeReader;
use Cwa\ApiBundle\Command\GenerateMigrationCommand;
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

    $services->set('cwa_api.maker.make_api_component', MakeApiComponent::class)
        ->tag('maker.command')
        ->public();

    $services->alias(MakeApiComponent::class, 'cwa_api.maker.make_api_component');

    $services->set('cwa_api.maker.make_page_data', MakePageData::class)
        ->tag('maker.command')
        ->public();

    $services->alias(MakePageData::class, 'cwa_api.maker.make_page_data');

    $services->set('cwa_api.maker.make_cwa_scaffold', MakeCwaScaffold::class)
        ->args([new Reference(PublishableAttributeReader::class)])
        ->tag('maker.command')
        ->public();

    $services->alias(MakeCwaScaffold::class, 'cwa_api.maker.make_cwa_scaffold');

    $services->set('cwa_api.maker.make_rename_component', MakeRenameComponent::class)
        ->args([
            new Reference(IriConverterInterface::class),
            new Reference(ManagerRegistry::class),
            new Reference('doctrine.migrations.dependency_factory', ContainerInterface::NULL_ON_INVALID_REFERENCE),
        ])
        ->tag('maker.command')
        ->public();

    $services->alias(MakeRenameComponent::class, 'cwa_api.maker.make_rename_component');

    $services->set('cwa_api.command.generate_migration', GenerateMigrationCommand::class)
        ->args([new Reference('doctrine.migrations.dependency_factory', ContainerInterface::NULL_ON_INVALID_REFERENCE)])
        ->tag('console.command', ['command' => GenerateMigrationCommand::NAME]);
};
