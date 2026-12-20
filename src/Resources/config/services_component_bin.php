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
use Cwa\ApiBundle\Action\ComponentBin\ComponentBinAction;
use Cwa\ApiBundle\AttributeReader\PublishableAttributeReader;
use Cwa\ApiBundle\AttributeReader\TimestampedAttributeReader;
use Cwa\ApiBundle\AttributeReader\UploadableAttributeReader;
use Cwa\ApiBundle\Command\PurgeBinCommand;
use Cwa\ApiBundle\DataProcessor\StateProcessor\ComponentPositionBinStateProcessor;
use Cwa\ApiBundle\Doctrine\Extension\ORM\BinnedPositionExtension;
use Cwa\ApiBundle\EventListener\Api\ComponentBinExceptionListener;
use Cwa\ApiBundle\Helper\ChangeHistory\RecordedFields;
use Cwa\ApiBundle\Helper\ChangeHistory\Snapshots;
use Cwa\ApiBundle\Helper\ComponentBin\BinPurger;
use Cwa\ApiBundle\Helper\ComponentBin\BinReader;
use Cwa\ApiBundle\Helper\ComponentBin\BinRetention;
use Cwa\ApiBundle\Helper\ComponentBin\ComponentBin;
use Cwa\ApiBundle\Helper\Publishable\PublishableStatusChecker;
use Cwa\ApiBundle\Repository\Core\ComponentPositionRepository;
use Cwa\ApiBundle\Security\Voter\ComponentPositionVoter;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\Validator\Validator\ValidatorInterface;

return static function (ContainerConfigurator $configurator) {
    $services = $configurator->services()->defaults()->autoconfigure(false);
    $id = 'cwa_api.component_bin.';

    $services->set('cwa_api.change_history.recorded_fields', RecordedFields::class)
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

    $services->set('cwa_api.change_history.snapshots', Snapshots::class)
        ->args([service('doctrine'), service(IriConverterInterface::class), service('cwa_api.change_history.recorded_fields')]);

    $services->set('cwa_api.component_bin', ComponentBin::class)
        ->args([
            service('doctrine'),
            service('cwa_api.helper.component_position_placer'),
            service(ValidatorInterface::class),
            service('cwa_api.helper.timestamped_data_persister'),
            service('clock'),
        ]);

    $services->set(ComponentPositionBinStateProcessor::class)
        ->args([service('cwa_api.component_bin')])
        ->tag('api_platform.state_processor');

    $services->set($id . 'retention', BinRetention::class)
        ->args(['$maxAgeDays' => abstract_arg('bin.max_age_days')]);

    $services->set($id . 'purger', BinPurger::class)
        ->args([
            service('doctrine'),
            service(ComponentPositionRepository::class),
            service('cwa_api.helper.orphaned_resource_helper'),
            service($id . 'retention'),
            service('clock'),
        ]);

    $services->set('cwa_api.command.purge_bin', PurgeBinCommand::class)
        ->args([service($id . 'purger')])
        ->tag('console.command', ['command' => PurgeBinCommand::NAME]);

    $services->set($id . 'reader', BinReader::class)
        ->args([
            service('doctrine'),
            service(ComponentPositionRepository::class),
            service(IriConverterInterface::class),
            service('api_platform.metadata.resource.metadata_collection_factory'),
            service('cwa_api.helper.component_relations'),
            service('cwa_api.helper.component_usage_locator'),
            service('cwa_api.change_history.snapshots'),
            service(PublishableStatusChecker::class),
            service($id . 'retention'),
            service('cwa_api.change_history.authors')->nullOnInvalid(),
        ]);

    $services->set(ComponentBinAction::class)
        ->args([service($id . 'reader'), service(PublishableStatusChecker::class), service('security.token_storage'), service('router')])
        ->tag('controller.service_arguments');

    $services->set('cwa_api.event_listener.api.component_bin_exception', ComponentBinExceptionListener::class)
        ->tag('kernel.event_listener', ['event' => ExceptionEvent::class, 'priority' => 11, 'method' => 'onKernelException']);

    $services->set('cwa_api.security.voter.component_position', ComponentPositionVoter::class)
        ->args([service(PublishableStatusChecker::class)])
        ->tag('security.voter');

    $services->set('cwa_api.doctrine.orm.extension.binned_position', BinnedPositionExtension::class)
        ->tag('api_platform.doctrine.orm.query_extension.collection');
};
