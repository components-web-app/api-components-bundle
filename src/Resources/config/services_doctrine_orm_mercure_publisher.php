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
use Silverback\ApiComponentsBundle\Message\PublishMercureUpdatesMessage;
use Silverback\ApiComponentsBundle\MessageHandler\PublishMercureUpdatesHandler;
use Symfony\Component\DependencyInjection\Argument\TaggedIteratorArgument;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\Mercure\HubRegistry;

return static function (ContainerConfigurator $configurator) {
    $services = $configurator->services();

    $services
        ->set('silverback.api_components.mercure.anonymous_resource_reader')
        ->class(AnonymousResourceReader::class)
        ->args([
            new Reference(SubRequestKernel::class),
            new Reference('request_stack'),
            new Reference('security.token_storage'),
            new TaggedIteratorArgument('silverback.api_components.caller_scoped_state'),
        ]);
    $services->alias(AnonymousResourceReader::class, 'silverback.api_components.mercure.anonymous_resource_reader');

    $services
        ->set('silverback.api_components.message_handler.publish_mercure_updates')
        ->class(PublishMercureUpdatesHandler::class)
        ->args([new Reference(HubRegistry::class)])
        ->tag('messenger.message_handler', ['handles' => PublishMercureUpdatesMessage::class]);
    $services->alias(PublishMercureUpdatesHandler::class, 'silverback.api_components.message_handler.publish_mercure_updates');

    $services
        ->set('silverback.api_components.mercure.resource_publisher')
        ->class(MercureResourcePublisher::class)
        ->args([
            new Reference(HubRegistry::class),
            new Reference(MercureIriConverter::class),
            new Reference(SerializerContextBuilderInterface::class),
            new Reference('request_stack'),
            '%api_platform.formats%',
            new Reference('silverback.api_components.mercure.anonymous_resource_reader'),
            new Reference(PublishableStatusChecker::class),
            new Reference('doctrine'),
            new Reference('api_platform.metadata.resource.metadata_collection_factory'),
            new Reference('api_platform.resource_class_resolver'),
            new Reference('messenger.default_bus', ContainerInterface::IGNORE_ON_INVALID_REFERENCE),
            new Reference('api_platform.graphql.subscription.subscription_manager', ContainerInterface::IGNORE_ON_INVALID_REFERENCE),
            new Reference('api_platform.graphql.subscription.mercure_iri_generator', ContainerInterface::IGNORE_ON_INVALID_REFERENCE),
            null,
            new Reference(CwaCollectorData::class, ContainerInterface::NULL_ON_INVALID_REFERENCE),
            new Reference('logger', ContainerInterface::NULL_ON_INVALID_REFERENCE),
            new Reference('silverback.api_components.helper.realtime.last_write_resolver'),
        ])
        ->call('setSerializer', [new Reference('serializer')])
        ->tag('silverback_api_components.resource_changed_propagator')
        ->tag('kernel.reset', ['method' => 'reset']);
    $services->alias(MercureResourcePublisher::class, 'silverback.api_components.mercure.resource_publisher');
};
