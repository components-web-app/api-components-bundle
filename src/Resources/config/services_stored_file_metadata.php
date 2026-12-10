<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

use Doctrine\Persistence\ManagerRegistry;
use Silverback\ApiComponentsBundle\AttributeReader\UploadableAttributeReader;
use Silverback\ApiComponentsBundle\Command\StoredFileMetadata\SetStoredFileMetadataCommand;
use Silverback\ApiComponentsBundle\Command\StoredFileMetadata\StoredFileMetadataRewriter;
use Silverback\ApiComponentsBundle\Flysystem\FilesystemProvider;
use Silverback\ApiComponentsBundle\Helper\Uploadable\UploadableCacheControl;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\DependencyInjection\Reference;

return static function (ContainerConfigurator $configurator) {
    $services = $configurator->services();

    $services
        ->set('silverback.api_components.stored_file_metadata.rewriter')
        ->class(StoredFileMetadataRewriter::class)
        ->autoconfigure(false)
        ->args([
            new Reference(ManagerRegistry::class),
            new Reference(UploadableAttributeReader::class),
            new Reference(FilesystemProvider::class),
            new Reference(UploadableCacheControl::class),
            new Reference('liip_imagine.cache.manager', ContainerInterface::NULL_ON_INVALID_REFERENCE),
            new Reference('logger', ContainerInterface::NULL_ON_INVALID_REFERENCE),
        ]);
    $services->alias(StoredFileMetadataRewriter::class, 'silverback.api_components.stored_file_metadata.rewriter');

    $services
        ->set('silverback.api_components.command.set_stored_file_metadata')
        ->class(SetStoredFileMetadataCommand::class)
        ->autoconfigure(false)
        ->args([new Reference(StoredFileMetadataRewriter::class)])
        ->tag('console.command', ['command' => SetStoredFileMetadataCommand::NAME]);
    $services->alias(SetStoredFileMetadataCommand::class, 'silverback.api_components.command.set_stored_file_metadata');
};
