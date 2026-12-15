<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

/*
 * @author Daniel West <daniel@silverback.is>
 */

use ApiPlatform\State\SerializerContextBuilderInterface;
use Silverback\ApiComponentsBundle\ApiPlatform\Api\MercureIriConverter;
use Silverback\ApiComponentsBundle\DataCollector\CwaCollectorData;
use Silverback\ApiComponentsBundle\Helper\Publishable\PublishableStatusChecker;
use Silverback\ApiComponentsBundle\Helper\SubRequest\SubRequestKernel;
use Silverback\ApiComponentsBundle\Mercure\AnonymousResourceReader;
use Silverback\ApiComponentsBundle\Mercure\MercureResourcePublisher;
use Silverback\ApiComponentsBundle\Mercure\WriterResourceReader;
use Silverback\ApiComponentsBundle\Message\PublishMercureUpdatesMessage;
use Silverback\ApiComponentsBundle\MessageHandler\PublishMercureUpdatesHandler;
use Symfony\Component\DependencyInjection\Argument\TaggedIteratorArgument;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Mercure\HubRegistry;

return static function (ContainerConfigurator $configurator) {
    $services = $configurator->services();

    $services
        ->set('silverback.api_components.mercure.anonymous_resource_reader')
        ->class(AnonymousResourceReader::class)
        ->args([
            '$subRequestKernel' => new Reference(SubRequestKernel::class),
            '$tokenStorage' => new Reference('security.token_storage'),
            '$callerScopedStates' => new TaggedIteratorArgument('silverback.api_components.caller_scoped_state'),
        ]);
    $services->alias(AnonymousResourceReader::class, 'silverback.api_components.mercure.anonymous_resource_reader');

    $services
        ->set('silverback.api_components.mercure.writer_resource_reader')
        ->class(WriterResourceReader::class)
        ->args([
            '$serializer' => new Reference('serializer'),
            '$serializerContextBuilder' => new Reference(SerializerContextBuilderInterface::class),
            '$resourceMetadataFactory' => new Reference('api_platform.metadata.resource.metadata_collection_factory'),
            '$registry' => new Reference('doctrine'),
            '$tokenStorage' => new Reference('security.token_storage'),
            '$callerScopedStates' => new TaggedIteratorArgument('silverback.api_components.caller_scoped_state'),
            '$formats' => '%api_platform.formats%',
        ]);
    $services->alias(WriterResourceReader::class, 'silverback.api_components.mercure.writer_resource_reader');

    $services
        ->set('silverback.api_components.message_handler.publish_mercure_updates')
        ->class(PublishMercureUpdatesHandler::class)
        ->args([
            '$hubRegistry' => new Reference(HubRegistry::class),
            '$anonymousResourceReader' => new Reference('silverback.api_components.mercure.anonymous_resource_reader'),
            '$writerResourceReader' => new Reference('silverback.api_components.mercure.writer_resource_reader'),
            '$formats' => '%api_platform.formats%',
            '$logger' => new Reference('logger', ContainerInterface::NULL_ON_INVALID_REFERENCE),
        ])
        ->tag('messenger.message_handler', ['handles' => PublishMercureUpdatesMessage::class]);
    $services->alias(PublishMercureUpdatesHandler::class, 'silverback.api_components.message_handler.publish_mercure_updates');

    $services
        ->set('silverback.api_components.mercure.resource_publisher')
        ->class(MercureResourcePublisher::class)
        ->args([
            '$iriConverter' => new Reference(MercureIriConverter::class),
            '$requestStack' => new Reference('request_stack'),
            '$publishableStatusChecker' => new Reference(PublishableStatusChecker::class),
            '$registry' => new Reference('doctrine'),
            '$publishUpdatesHandler' => new Reference('silverback.api_components.message_handler.publish_mercure_updates'),
            '$resourceMetadataFactory' => new Reference('api_platform.metadata.resource.metadata_collection_factory'),
            '$resourceClassResolver' => new Reference('api_platform.resource_class_resolver'),
            '$messageBus' => new Reference('messenger.default_bus', ContainerInterface::NULL_ON_INVALID_REFERENCE),
            '$sendersLocator' => new Reference('messenger.senders_locator', ContainerInterface::NULL_ON_INVALID_REFERENCE),
            '$tokenStorage' => new Reference('security.token_storage', ContainerInterface::NULL_ON_INVALID_REFERENCE),
            '$collectorData' => new Reference(CwaCollectorData::class, ContainerInterface::NULL_ON_INVALID_REFERENCE),
            '$logger' => new Reference('logger', ContainerInterface::NULL_ON_INVALID_REFERENCE),
            '$lastWriteResolver' => new Reference('silverback.api_components.helper.realtime.last_write_resolver'),
        ])
        ->tag('silverback_api_components.resource_changed_propagator')
        ->tag('kernel.event_listener', ['event' => KernelEvents::TERMINATE, 'method' => 'onKernelTerminate'])
        ->tag('kernel.reset', ['method' => 'reset']);
    $services->alias(MercureResourcePublisher::class, 'silverback.api_components.mercure.resource_publisher');
};
