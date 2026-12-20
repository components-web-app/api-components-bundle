<?php

/*
 * This file is part of the CWA API Bundle
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\DependencyInjection\Loader\Configurator;

use ApiPlatform\Metadata\IriConverterInterface;
use Cwa\ApiBundle\Action\ChangeHistory\ChangeHistoryAction;
use Cwa\ApiBundle\AttributeReader\PublishableAttributeReader;
use Cwa\ApiBundle\AttributeReader\TimestampedAttributeReader;
use Cwa\ApiBundle\AttributeReader\UploadableAttributeReader;
use Cwa\ApiBundle\Command\PurgeChangeHistoryCommand;
use Cwa\ApiBundle\Helper\ChangeHistory\ChangeHistoryPurger;
use Cwa\ApiBundle\Helper\ChangeHistory\ChangeHistoryReader;
use Cwa\ApiBundle\Helper\ChangeHistory\ChangeHistoryRecorder;
use Cwa\ApiBundle\Helper\ChangeHistory\ChangeHistoryRestore;
use Cwa\ApiBundle\Helper\ChangeHistory\ChangeHistoryWriter;
use Cwa\ApiBundle\Helper\ChangeHistory\FieldAccess;
use Cwa\ApiBundle\Helper\ChangeHistory\RecordedFields;
use Cwa\ApiBundle\Helper\ChangeHistory\RequestedDeletions;
use Cwa\ApiBundle\Helper\ChangeHistory\Snapshots;
use Cwa\ApiBundle\Helper\Publishable\PublishableStatusChecker;
use Cwa\ApiBundle\Repository\ChangeHistory\ChangeHistoryEntryRepository;
use Doctrine\ORM\Events;

return static function (ContainerConfigurator $configurator) {
    $services = $configurator->services()->defaults()->autoconfigure(false);
    $id = 'cwa_api.change_history.';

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

    $services->set(ChangeHistoryEntryRepository::class)
        ->args([service('doctrine')])
        ->tag('doctrine.repository_service');
    $services->alias('cwa_api.repository.change_history_entry', ChangeHistoryEntryRepository::class);

    $services->set($id . 'writer', ChangeHistoryWriter::class)
        ->args([service('cwa_api.repository.change_history_entry'), service('clock'), service('logger')->nullOnInvalid()]);

    $services->set($id . 'recorder', ChangeHistoryRecorder::class)
        ->args([
            service($id . 'snapshots'),
            service($id . 'writer'),
            service(PublishableAttributeReader::class),
            service('security.token_storage'),
            service('request_stack'),
            service($id . 'requested_deletions'),
            service('cwa_api.helper.uploadable.file_manager'),
            service('cwa_api.event_listener.console.fixture_load')->nullOnInvalid(),
        ])
        ->tag('doctrine.event_listener', ['event' => Events::onFlush])
        ->tag('doctrine.event_listener', ['event' => Events::postFlush])
        ->tag('kernel.reset', ['method' => 'reset']);

    $services->set($id . 'field_access', FieldAccess::class)
        ->args([service($id . 'recorded_fields'), service('security.authorization_checker')]);

    $services->set($id . 'reader', ChangeHistoryReader::class)
        ->args([
            '$repository' => service('cwa_api.repository.change_history_entry'),
            '$registry' => service('doctrine'),
            '$iriConverter' => service(IriConverterInterface::class),
            '$urlGenerator' => service('router'),
            '$userClass' => abstract_arg('user.class_name'),
            '$fieldAccess' => service($id . 'field_access'),
            '$publishableStatusChecker' => service(PublishableStatusChecker::class),
        ]);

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
            service('cwa_api.helper.access_controlled_sub_request_kernel'),
            service('request_stack'),
            service('event_dispatcher'),
        ]);

    $services->set(ChangeHistoryAction::class)
        ->args([
            '$reader' => service($id . 'reader'),
            '$restore' => service($id . 'restore'),
            '$publishableStatusChecker' => service(PublishableStatusChecker::class),
            '$tokenStorage' => service('security.token_storage'),
            '$urlGenerator' => service('router'),
            '$maxAgeDays' => abstract_arg('change_history.max_age_days'),
        ])
        ->tag('controller.service_arguments');

    $services->set($id . 'purger', ChangeHistoryPurger::class)
        ->args([
            '$repository' => service('cwa_api.repository.change_history_entry'),
            '$clock' => service('clock'),
            '$maxAgeDays' => abstract_arg('change_history.max_age_days'),
            '$maxEntries' => abstract_arg('change_history.max_entries'),
        ]);

    $services->set('cwa_api.command.purge_change_history', PurgeChangeHistoryCommand::class)
        ->args([service($id . 'purger')])
        ->tag('console.command', ['command' => PurgeChangeHistoryCommand::NAME]);
};
