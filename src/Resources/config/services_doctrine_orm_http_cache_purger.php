<?php

/*
 * This file is part of the CWA API Bundle
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

/*
 * @author Daniel West <daniel@silverback.is>
 */

use Cwa\ApiBundle\AttributeReader\PublishableAttributeReader;
use Cwa\ApiBundle\Command\MaintenanceCommand;
use Cwa\ApiBundle\Command\PurgeHttpCacheCommand;
use Cwa\ApiBundle\Command\PurgeRenderedHtmlCommand;
use Cwa\ApiBundle\Command\WarmHttpCacheCommand;
use Cwa\ApiBundle\DataCollector\CwaCollectorData;
use Cwa\ApiBundle\DataProcessor\StateProcessor\HttpCachePurgeStateProcessor;
use Cwa\ApiBundle\DataProcessor\StateProcessor\RenderedHtmlPurgeStateProcessor;
use Cwa\ApiBundle\EventListener\Doctrine\PublicContentPurgeListener;
use Cwa\ApiBundle\HttpCache\CwaTagCollector;
use Cwa\ApiBundle\HttpCache\HttpCachePurgeAll;
use Cwa\ApiBundle\HttpCache\HttpCachePurger;
use Cwa\ApiBundle\HttpCache\HttpCacheTags;
use Cwa\ApiBundle\HttpCache\ManifestKeyResolver;
use Cwa\ApiBundle\HttpCache\PublicContentPurger;
use Cwa\ApiBundle\HttpCache\PublicContentReader;
use Cwa\ApiBundle\HttpCache\Warm\HttpCacheWarmDispatcher;
use Cwa\ApiBundle\HttpCache\Warm\HttpCacheWarmer;
use Cwa\ApiBundle\HttpCache\Warm\PublicRoutePaths;
use Cwa\ApiBundle\HttpCache\Warm\WarmResources;
use Cwa\ApiBundle\Message\WarmHttpCacheMessage;
use Cwa\ApiBundle\MessageHandler\WarmHttpCacheHandler;
use Doctrine\ORM\Events as DoctrineEvents;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\DependencyInjection\Reference;

return static function (ContainerConfigurator $configurator) {
    $services = $configurator->services();

    $services
        ->set('api_platform.http_cache.tag_collector')
        ->class(CwaTagCollector::class)
        ->autoconfigure(false);
    $services->alias('cwa_api.http_cache.tag_collector', 'api_platform.http_cache.tag_collector');
    $services->alias(CwaTagCollector::class, 'api_platform.http_cache.tag_collector');

    $services
        ->set('cwa_api.http_cache.manifest_key_resolver')
        ->class(ManifestKeyResolver::class)
        ->autoconfigure(false)
        ->args([
            new Reference('api_platform.iri_converter'),
        ]);
    $services->alias(ManifestKeyResolver::class, 'cwa_api.http_cache.manifest_key_resolver');

    $services
        ->set('cwa_api.http_cache.tags')
        ->class(HttpCacheTags::class)
        ->autoconfigure(false)
        ->args([
            new Reference('api_platform.iri_converter'),
            new Reference('api_platform.resource_class_resolver'),
            [],
            new Reference('cwa_api.http_cache.manifest_key_resolver'),
        ]);
    $services->alias(HttpCacheTags::class, 'cwa_api.http_cache.tags');

    $services
        ->set('cwa_api.http_cache.purger')
        ->class(HttpCachePurger::class)
        ->args([
            '$httpCacheTags' => new Reference('cwa_api.http_cache.tags'),
            '$httpCachePurger' => new Reference('api_platform.http_cache.purger', ContainerInterface::NULL_ON_INVALID_REFERENCE),
            '$collectorData' => new Reference(CwaCollectorData::class, ContainerInterface::NULL_ON_INVALID_REFERENCE),
            '$logger' => new Reference('logger', ContainerInterface::NULL_ON_INVALID_REFERENCE),
        ])
        ->tag('cwa_api.resource_changed_propagator')
        ->tag('kernel.reset', ['method' => 'reset']);
    $services->alias(HttpCachePurger::class, 'cwa_api.http_cache.purger');

    $services
        ->set('cwa_api.http_cache.public_content_reader')
        ->class(PublicContentReader::class)
        ->autoconfigure(false)
        ->args([
            new Reference('api_platform.security.resource_access_checker'),
            new Reference('security.token_storage'),
        ]);
    $services->alias(PublicContentReader::class, 'cwa_api.http_cache.public_content_reader');

    $services
        ->set('cwa_api.http_cache.public_content_purger')
        ->class(PublicContentPurger::class)
        ->autoconfigure(false)
        ->args([
            new Reference('cwa_api.http_cache.purger'),
            new Reference('cwa_api.http_cache.public_content_reader'),
            new Reference('api_platform.iri_converter'),
            new Reference('api_platform.resource_class_resolver'),
            new Reference('cwa_api.helper.component_relations'),
            new Reference(PublishableAttributeReader::class),
        ])
        ->tag('kernel.reset', ['method' => 'reset']);
    $services->alias(PublicContentPurger::class, 'cwa_api.http_cache.public_content_purger');

    $services
        ->set('cwa_api.event_listener.doctrine.public_content_purge')
        ->class(PublicContentPurgeListener::class)
        ->autoconfigure(false)
        ->args([
            new Reference('cwa_api.http_cache.public_content_purger'),
            new Reference('cwa_api.event_listener.console.fixture_load'),
        ])
        ->tag('doctrine.event_listener', ['event' => DoctrineEvents::onFlush])
        ->tag('doctrine.event_listener', ['event' => DoctrineEvents::postFlush, 'priority' => PublicContentPurgeListener::POST_FLUSH_PRIORITY]);

    $services
        ->set('cwa_api.command.purge_rendered_html')
        ->class(PurgeRenderedHtmlCommand::class)
        ->tag('console.command')
        ->args([
            new Reference('cwa_api.http_cache.purger', ContainerInterface::NULL_ON_INVALID_REFERENCE),
        ]);
    $services->alias(PurgeRenderedHtmlCommand::class, 'cwa_api.command.purge_rendered_html');

    $services
        ->set('cwa_api.command.maintenance')
        ->class(MaintenanceCommand::class)
        ->autoconfigure(false)
        ->args([
            new Reference('doctrine'),
            new Reference('cwa_api.http_cache.purger', ContainerInterface::NULL_ON_INVALID_REFERENCE),
        ])
        ->tag('console.command', ['command' => MaintenanceCommand::NAME]);
    $services->alias(MaintenanceCommand::class, 'cwa_api.command.maintenance');

    $services
        ->set(RenderedHtmlPurgeStateProcessor::class)
        ->args([
            new Reference('cwa_api.http_cache.purger', ContainerInterface::NULL_ON_INVALID_REFERENCE),
        ])
        ->autoconfigure(false)
        ->tag('api_platform.state_processor');
    $services->alias('cwa_api.api_platform.state_processor.rendered_html_purge', RenderedHtmlPurgeStateProcessor::class);

    $services
        ->set('cwa_api.http_cache.purge_all')
        ->class(HttpCachePurgeAll::class)
        ->autoconfigure(false)
        ->args([
            '$purger' => new Reference('api_platform.http_cache.purger', ContainerInterface::NULL_ON_INVALID_REFERENCE),
            '$invalidationClients' => [],
        ]);
    $services->alias(HttpCachePurgeAll::class, 'cwa_api.http_cache.purge_all');

    $services
        ->set('cwa_api.command.purge_http_cache')
        ->class(PurgeHttpCacheCommand::class)
        ->tag('console.command')
        ->args([
            new Reference('cwa_api.http_cache.purge_all'),
            new Reference('cwa_api.http_cache.purger', ContainerInterface::NULL_ON_INVALID_REFERENCE),
        ]);
    $services->alias(PurgeHttpCacheCommand::class, 'cwa_api.command.purge_http_cache');

    $services
        ->set('cwa_api.http_cache.warm_resources')
        ->class(WarmResources::class)
        ->autoconfigure(false)
        ->args([
            new Reference('api_platform.iri_converter'),
            new Reference('router'),
        ]);
    $services->alias(WarmResources::class, 'cwa_api.http_cache.warm_resources');

    $services
        ->set('cwa_api.http_cache.warmer')
        ->class(HttpCacheWarmer::class)
        ->autoconfigure(false)
        ->args([
            new Reference('http_client'),
            new Reference('cwa_api.http_cache.warm_resources'),
            new Reference('clock'),
        ]);
    $services->alias(HttpCacheWarmer::class, 'cwa_api.http_cache.warmer');

    $services
        ->set('cwa_api.http_cache.public_route_paths')
        ->class(PublicRoutePaths::class)
        ->autoconfigure(false)
        ->args([
            new Reference('cwa_api.doctrine.repository.route'),
            new Reference('cwa_api.doctrine.orm.extension.route'),
        ]);
    $services->alias(PublicRoutePaths::class, 'cwa_api.http_cache.public_route_paths');

    $services
        ->set('cwa_api.command.warm_http_cache')
        ->class(WarmHttpCacheCommand::class)
        ->tag('console.command')
        ->args([
            new Reference('cwa_api.http_cache.public_route_paths'),
            new Reference('cwa_api.http_cache.warmer'),
        ]);
    $services->alias(WarmHttpCacheCommand::class, 'cwa_api.command.warm_http_cache');

    $services
        ->set('cwa_api.http_cache.warm_dispatcher')
        ->class(HttpCacheWarmDispatcher::class)
        ->autoconfigure(false)
        ->args([
            new Reference('messenger.default_bus', ContainerInterface::NULL_ON_INVALID_REFERENCE),
            new Reference('logger', ContainerInterface::NULL_ON_INVALID_REFERENCE),
        ]);
    $services->alias(HttpCacheWarmDispatcher::class, 'cwa_api.http_cache.warm_dispatcher');

    $services
        ->set('cwa_api.message_handler.warm_http_cache')
        ->class(WarmHttpCacheHandler::class)
        ->autoconfigure(false)
        ->args([
            '$publicRoutePaths' => new Reference('cwa_api.http_cache.public_route_paths'),
            '$httpCacheWarmer' => new Reference('cwa_api.http_cache.warmer'),
            '$logger' => new Reference('logger', ContainerInterface::NULL_ON_INVALID_REFERENCE),
        ])
        ->tag('messenger.message_handler', ['handles' => WarmHttpCacheMessage::class]);
    $services->alias(WarmHttpCacheHandler::class, 'cwa_api.message_handler.warm_http_cache');

    $services
        ->set(HttpCachePurgeStateProcessor::class)
        ->args([
            '$httpCachePurgeAll' => new Reference('cwa_api.http_cache.purge_all'),
            '$httpCachePurger' => new Reference('cwa_api.http_cache.purger', ContainerInterface::NULL_ON_INVALID_REFERENCE),
        ])
        ->autoconfigure(false)
        ->tag('api_platform.state_processor');
    $services->alias('cwa_api.api_platform.state_processor.http_cache_purge', HttpCachePurgeStateProcessor::class);
};
