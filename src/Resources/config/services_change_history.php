<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\DependencyInjection\Loader\Configurator;

use ApiPlatform\Metadata\IriConverterInterface;
use Doctrine\ORM\Events;
use Silverback\ApiComponentsBundle\Action\ChangeHistory\ChangeHistoryAction;
use Silverback\ApiComponentsBundle\AttributeReader\PublishableAttributeReader;
use Silverback\ApiComponentsBundle\AttributeReader\TimestampedAttributeReader;
use Silverback\ApiComponentsBundle\AttributeReader\UploadableAttributeReader;
use Silverback\ApiComponentsBundle\Command\PurgeChangeHistoryCommand;
use Silverback\ApiComponentsBundle\Helper\ChangeHistory\ChangeHistoryPurger;
use Silverback\ApiComponentsBundle\Helper\ChangeHistory\ChangeHistoryReader;
use Silverback\ApiComponentsBundle\Helper\ChangeHistory\ChangeHistoryRecorder;
use Silverback\ApiComponentsBundle\Helper\ChangeHistory\ChangeHistoryRestore;
use Silverback\ApiComponentsBundle\Helper\ChangeHistory\ChangeHistoryWriter;
use Silverback\ApiComponentsBundle\Helper\ChangeHistory\FieldAccess;
use Silverback\ApiComponentsBundle\Helper\ChangeHistory\RecordedFields;
use Silverback\ApiComponentsBundle\Helper\ChangeHistory\RequestedDeletions;
use Silverback\ApiComponentsBundle\Helper\ChangeHistory\Snapshots;
use Silverback\ApiComponentsBundle\Helper\Publishable\PublishableStatusChecker;
use Silverback\ApiComponentsBundle\Helper\SubRequest\AccessControlledKernel;
use Silverback\ApiComponentsBundle\Helper\SubRequest\SubRequestKernel;
use Silverback\ApiComponentsBundle\Repository\ChangeHistory\ChangeHistoryEntryRepository;

return static function (ContainerConfigurator $configurator) {
    $services = $configurator->services()->defaults()->autoconfigure(false);
    $id = 'silverback.api_components.change_history.';

    $services->set($id . 'recorded_fields', RecordedFields::class)
        ->args([
            service('doctrine'),
            service('serializer.mapping.class_metadata_factory'),
            service('api_platform.metadata.resource.metadata_collection_factory'),
            service('api_platform.metadata.property.metadata_factory'),
            service('security.role_hierarchy'),
            service(PublishableAttributeReader::class),
            service(UploadableAttributeReader::class),
            service(TimestampedAttributeReader::class),
        ]);

    $services->set($id . 'requested_deletions', RequestedDeletions::class)
        ->tag('kernel.reset', ['method' => 'reset']);

    $services->set($id . 'snapshots', Snapshots::class)
        ->args([service('doctrine'), service(IriConverterInterface::class), service($id . 'recorded_fields')]);

    $services->set('silverback.api_components.repository.change_history_entry', ChangeHistoryEntryRepository::class)
        ->args([service('doctrine')])
        ->tag('doctrine.repository_service');
    $services->alias(ChangeHistoryEntryRepository::class, 'silverback.api_components.repository.change_history_entry');

    $services->set($id . 'writer', ChangeHistoryWriter::class)
        ->args([service('silverback.api_components.repository.change_history_entry'), service('clock'), service('logger')->nullOnInvalid()]);

    $services->set($id . 'recorder', ChangeHistoryRecorder::class)
        ->args([
            service($id . 'snapshots'),
            service($id . 'writer'),
            service(PublishableAttributeReader::class),
            service('security.token_storage'),
            service('request_stack'),
            service($id . 'requested_deletions'),
            service('silverback.api_components.event_listener.console.fixture_load')->nullOnInvalid(),
        ])
        ->tag('doctrine.event_listener', ['event' => Events::onFlush])
        ->tag('doctrine.event_listener', ['event' => Events::postFlush])
        ->tag('kernel.reset', ['method' => 'reset']);

    $services->set($id . 'field_access', FieldAccess::class)
        ->args([service($id . 'recorded_fields'), service('security.authorization_checker')]);

    $services->set($id . 'reader', ChangeHistoryReader::class)
        ->args([service('silverback.api_components.repository.change_history_entry'), service('doctrine'), service(IriConverterInterface::class), service('router'), null, service($id . 'field_access'), service(PublishableStatusChecker::class)]);

    $services->set($id . 'access_controlled_kernel', AccessControlledKernel::class)
        ->args([service('http_kernel'), service('security.access_listener')]);

    $services->set($id . 'sub_request_kernel', SubRequestKernel::class)
        ->args([service($id . 'access_controlled_kernel'), service('debug.stopwatch')->nullOnInvalid()]);

    $services->set($id . 'restore', ChangeHistoryRestore::class)
        ->args([
            service($id . 'reader'),
            service($id . 'snapshots'),
            service($id . 'field_access'),
            service($id . 'recorder'),
            service('doctrine'),
            service(IriConverterInterface::class),
            service(PublishableAttributeReader::class),
            service(UploadableAttributeReader::class),
            service($id . 'sub_request_kernel'),
            service('request_stack'),
            service('event_dispatcher'),
        ]);

    $services->set(ChangeHistoryAction::class)
        ->args([
            service($id . 'reader'),
            service($id . 'restore'),
            service(PublishableStatusChecker::class),
            service('security.token_storage'),
            service('router'),
        ])
        ->tag('controller.service_arguments');

    $services->set($id . 'purger', ChangeHistoryPurger::class)
        ->args([service('silverback.api_components.repository.change_history_entry'), service('clock'), null, null]);

    $services->set('silverback.api_components.command.purge_change_history', PurgeChangeHistoryCommand::class)
        ->args([service($id . 'purger')])
        ->tag('console.command', ['command' => PurgeChangeHistoryCommand::NAME]);
};
