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
use ApiPlatform\Metadata\ResourceClassResolverInterface;
use Cwa\ApiBundle\AttributeReader\TimestampedAttributeReader;
use Cwa\ApiBundle\AttributeReader\UploadableAttributeReader;
use Cwa\ApiBundle\DataCollector\CwaCollectorData;
use Cwa\ApiBundle\DataProvider\PageDataProvider;
use Cwa\ApiBundle\Factory\Uploadable\MediaObjectFactory;
use Cwa\ApiBundle\Helper\ApiResourceRouteFinder;
use Cwa\ApiBundle\Helper\Collection\CollectionQueryParameters;
use Cwa\ApiBundle\Helper\Publishable\DraftWriteGuard;
use Cwa\ApiBundle\Helper\Publishable\PublishableStatusChecker;
use Cwa\ApiBundle\Helper\Route\RouteLiveResolver;
use Cwa\ApiBundle\Helper\Sso\SsoUserProviders;
use Cwa\ApiBundle\Helper\Timestamped\TimestampedDataPersister;
use Cwa\ApiBundle\Helper\TwoFactor\TwoFactorMethods;
use Cwa\ApiBundle\Helper\Uploadable\UploadableFileManager;
use Cwa\ApiBundle\Helper\User\CurrentUserMatcher;
use Cwa\ApiBundle\Helper\User\UserDataProcessor;
use Cwa\ApiBundle\HttpCache\ResponseExpiry;
use Cwa\ApiBundle\Mercure\MercureAuthorization;
use Cwa\ApiBundle\Repository\Core\RouteRepository;
use Cwa\ApiBundle\Serializer\Normalizer\AbstractResourceNormalizer;
use Cwa\ApiBundle\Serializer\Normalizer\CollectionNormalizer;
use Cwa\ApiBundle\Serializer\Normalizer\ComponentGroupNormalizer;
use Cwa\ApiBundle\Serializer\Normalizer\ComponentPositionNormalizer;
use Cwa\ApiBundle\Serializer\Normalizer\DataUriNormalizer;
use Cwa\ApiBundle\Serializer\Normalizer\EmbeddedRouteDenormalizer;
use Cwa\ApiBundle\Serializer\Normalizer\LayoutManifestNormalizer;
use Cwa\ApiBundle\Serializer\Normalizer\LinkNormalizer;
use Cwa\ApiBundle\Serializer\Normalizer\MetadataNormalizer;
use Cwa\ApiBundle\Serializer\Normalizer\NestedWriteDenormalizer;
use Cwa\ApiBundle\Serializer\Normalizer\PageDataNormalizer;
use Cwa\ApiBundle\Serializer\Normalizer\PageUiComponentNormalizer;
use Cwa\ApiBundle\Serializer\Normalizer\PersistedNormalizer;
use Cwa\ApiBundle\Serializer\Normalizer\PublishableNormalizer;
use Cwa\ApiBundle\Serializer\Normalizer\ResourceManifestNormalizer;
use Cwa\ApiBundle\Serializer\Normalizer\RichTextDenormalizer;
use Cwa\ApiBundle\Serializer\Normalizer\RouteChildrenNormalizer;
use Cwa\ApiBundle\Serializer\Normalizer\RouteNormalizer;
use Cwa\ApiBundle\Serializer\Normalizer\TemplatePageNormalizer;
use Cwa\ApiBundle\Serializer\Normalizer\TimestampedNormalizer;
use Cwa\ApiBundle\Serializer\Normalizer\UnresolvableRelationDenormalizer;
use Cwa\ApiBundle\Serializer\Normalizer\UploadableNormalizer;
use Cwa\ApiBundle\Serializer\Normalizer\UserNormalizer;
use Cwa\ApiBundle\Serializer\ResourceMetadata\ResourceMetadataProvider;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Security\Core\Role\RoleHierarchyInterface;

return static function (ContainerConfigurator $configurator) {
    $services = $configurator->services();

    $services
        ->set('silverback.api_components.serializer.normalizer.abstract_resource')
        ->class(AbstractResourceNormalizer::class)
        ->autoconfigure(false)
        ->args(
            [
                new Reference(ApiResourceRouteFinder::class),
                new Reference(IriConverterInterface::class),
            ]
        )
        ->tag('serializer.normalizer', ['priority' => -480]);
    $services->alias(AbstractResourceNormalizer::class, 'silverback.api_components.serializer.normalizer.abstract_resource');

    $services
        ->set('silverback.api_components.serializer.normalizer.collection')
        ->class(CollectionNormalizer::class)
        ->autoconfigure(false)
        ->args([
            new Reference(ResourceMetadataProvider::class),
            new Reference(CollectionQueryParameters::class),
        ])
        ->tag('serializer.normalizer', ['priority' => -481]);
    $services->alias(CollectionNormalizer::class, 'silverback.api_components.serializer.normalizer.collection');

    $services
        ->set('silverback.api_components.serializer.normalizer.component_group')
        ->class(ComponentGroupNormalizer::class)
        ->autoconfigure(false)
        ->args([
            new Reference('api_platform.iri_converter'),
            new Reference('silverback.api_components.helper.listed_component_positions'),
        ])
        ->tag('serializer.normalizer', ['priority' => -470]);
    $services->alias(ComponentGroupNormalizer::class, 'silverback.api_components.serializer.normalizer.component_group');

    $services
        ->set('silverback.api_components.serializer.normalizer.layout_manifest')
        ->class(LayoutManifestNormalizer::class)
        ->autoconfigure(false)
        ->tag('serializer.normalizer', ['priority' => -471]);
    $services->alias(LayoutManifestNormalizer::class, 'silverback.api_components.serializer.normalizer.layout_manifest');

    $services
        ->set('silverback.api_components.serializer.normalizer.component_position')
        ->class(ComponentPositionNormalizer::class)
        ->autoconfigure(false)
        ->args([
            new Reference(PageDataProvider::class),
            new Reference(RequestStack::class),
            new Reference(PublishableStatusChecker::class),
            new Reference(ManagerRegistry::class),
            new Reference('api_platform.iri_converter'),
            new Reference(ResourceMetadataProvider::class),
            '$responseExpiry' => new Reference(ResponseExpiry::class),
            '$collectorData' => new Reference(CwaCollectorData::class, ContainerInterface::NULL_ON_INVALID_REFERENCE),
        ])
        ->tag('serializer.normalizer', ['priority' => -482]);
    $services->alias(ComponentPositionNormalizer::class, 'silverback.api_components.serializer.normalizer.component_position');

    $services
        ->set('silverback.api_components.serializer.normalizer.data_uri')
        ->class(DataUriNormalizer::class)
        ->decorate('serializer.normalizer.data_uri')
        ->autoconfigure(false)
        ->args(
            [
                new Reference('silverback.api_components.serializer.normalizer.data_uri.inner'),
            ]
        )
        ->tag('serializer.normalizer', ['priority' => -483]);
    $services->alias(DataUriNormalizer::class, 'silverback.api_components.serializer.normalizer.data_uri');

    $services
        ->set('silverback.api_components.serializer.normalizer.link')
        ->class(LinkNormalizer::class)
        ->autoconfigure(false)
        ->args([
            new Reference('api_platform.security.resource_access_checker'),
            new Reference(RouteLiveResolver::class),
            '$responseExpiry' => new Reference(ResponseExpiry::class),
        ])
        ->tag('serializer.normalizer', ['priority' => -484]);
    $services->alias(LinkNormalizer::class, 'silverback.api_components.serializer.normalizer.link');

    $services
        ->set('silverback.api_components.serializer.normalizer.metadata')
        ->class(MetadataNormalizer::class)
        ->autoconfigure(false)
        ->args(
            [
                '', // set in dependency injection
                new Reference(ResourceMetadataProvider::class),
            ]
        )
        ->tag('serializer.normalizer', ['priority' => -500]);
    $services->alias(MetadataNormalizer::class, 'silverback.api_components.serializer.normalizer.metadata');

    $services
        ->set('silverback.api_components.serializer.normalizer.persisted')
        ->class(PersistedNormalizer::class)
        ->autoconfigure(false)
        ->args(
            [
                new Reference(EntityManagerInterface::class),
                new Reference(ResourceClassResolverInterface::class),
                new Reference(ResourceMetadataProvider::class),
                new Reference('silverback.api_components.helper.realtime.last_write_resolver'),
            ]
        )
        ->tag('serializer.normalizer', ['priority' => -485]);
    $services->alias(PersistedNormalizer::class, 'silverback.api_components.serializer.normalizer.persisted');

    $services
        ->set('silverback.api_components.serializer.normalizer.publishable')
        ->class(PublishableNormalizer::class)
        ->autoconfigure(false)
        ->args(
            [
                new Reference(PublishableStatusChecker::class),
                new Reference('doctrine'),
                new Reference('request_stack'),
                new Reference('api_platform.validator'),
                new Reference(IriConverterInterface::class),
                new Reference(UploadableFileManager::class),
                new Reference(ResourceMetadataProvider::class),
                new Reference(EventDispatcherInterface::class),
                new Reference('silverback.metadata_provider.page_data'),
                new Reference(DraftWriteGuard::class),
            ]
        )->tag('serializer.normalizer', ['priority' => -400]);
    $services->alias(PublishableNormalizer::class, 'silverback.api_components.serializer.normalizer.publishable');

    $services
        ->set('silverback.api_components.serializer.normalizer.page_data')
        ->class(PageDataNormalizer::class)
        ->autoconfigure(false)
        ->args(
            [
                new Reference('silverback.metadata_factory.page_data'),
                new Reference(ResourceMetadataProvider::class),
            ]
        )->tag('serializer.normalizer', ['priority' => -486]);
    $services->alias(PageDataNormalizer::class, 'silverback.api_components.serializer.normalizer.page_data');

    $services
        ->set('silverback.api_components.serializer.normalizer.resource_manifest')
        ->class(ResourceManifestNormalizer::class)
        ->autoconfigure(false)
        ->tag('serializer.normalizer', ['priority' => -487]);
    $services->alias(ResourceManifestNormalizer::class, 'silverback.api_components.serializer.normalizer.resource_manifest');

    $services
        ->set('silverback.api_components.serializer.normalizer.route_children')
        ->class(RouteChildrenNormalizer::class)
        ->autoconfigure(false)
        ->tag('serializer.normalizer', ['priority' => -488]);
    $services->alias(RouteChildrenNormalizer::class, 'silverback.api_components.serializer.normalizer.route_children');

    $services
        ->set('silverback.api_components.serializer.normalizer.route')
        ->class(RouteNormalizer::class)
        ->args([
            new Reference(RouteLiveResolver::class),
            new Reference('api_platform.security.resource_access_checker'),
            '', // injected in dependency injection
            new Reference(ResourceMetadataProvider::class),
            new Reference('api_platform.iri_converter'),
        ])
        ->autoconfigure(false)
        ->tag('serializer.normalizer', ['priority' => -489]);
    $services->alias(RouteNormalizer::class, 'silverback.api_components.serializer.normalizer.route');

    $services
        ->set('silverback.api_components.serializer.normalizer.template_page')
        ->class(TemplatePageNormalizer::class)
        ->autoconfigure(false)
        ->args([
            new Reference('silverback.api_components.helper.page.template_page_data_counter'),
            new Reference(PublishableStatusChecker::class),
            new Reference(ResourceMetadataProvider::class),
        ])
        ->tag('serializer.normalizer', ['priority' => -490]);
    $services->alias(TemplatePageNormalizer::class, 'silverback.api_components.serializer.normalizer.template_page');

    $services
        ->set('silverback.api_components.serializer.normalizer.page_ui_component')
        ->class(PageUiComponentNormalizer::class)
        ->autoconfigure(false)
        ->tag('serializer.normalizer', ['priority' => -491]);
    $services->alias(PageUiComponentNormalizer::class, 'silverback.api_components.serializer.normalizer.page_ui_component');

    $services
        ->set('silverback.api_components.serializer.normalizer.embedded_route')
        ->class(EmbeddedRouteDenormalizer::class)
        ->autoconfigure(false)
        ->args([new Reference(RouteRepository::class)])
        ->tag('serializer.normalizer', ['priority' => -492]);
    $services->alias(EmbeddedRouteDenormalizer::class, 'silverback.api_components.serializer.normalizer.embedded_route');

    $services
        ->set('silverback.api_components.serializer.normalizer.rich_text')
        ->class(RichTextDenormalizer::class)
        ->autoconfigure(false)
        ->args([
            new Reference('silverback.api_components.helper.rich_text_cleaner'),
            new Reference('doctrine'),
            new Reference(UploadableAttributeReader::class),
        ])
        ->tag('serializer.normalizer', ['priority' => -398]);
    $services->alias(RichTextDenormalizer::class, 'silverback.api_components.serializer.normalizer.rich_text');

    $services
        ->set('silverback.api_components.serializer.normalizer.nested_write')
        ->class(NestedWriteDenormalizer::class)
        ->autoconfigure(false)
        ->tag('serializer.normalizer', ['priority' => -399]);
    $services->alias(NestedWriteDenormalizer::class, 'silverback.api_components.serializer.normalizer.nested_write');

    $services
        ->set('silverback.api_components.serializer.normalizer.unresolvable_relation')
        ->class(UnresolvableRelationDenormalizer::class)
        ->autoconfigure(false)
        ->tag('serializer.normalizer', ['priority' => -390]);
    $services->alias(UnresolvableRelationDenormalizer::class, 'silverback.api_components.serializer.normalizer.unresolvable_relation');

    $services
        ->set('silverback.api_components.serializer.normalizer.timestamped')
        ->class(TimestampedNormalizer::class)
        ->autoconfigure(false)
        ->args(
            [
                new Reference(ManagerRegistry::class),
                new Reference(TimestampedAttributeReader::class),
                new Reference(TimestampedDataPersister::class),
            ]
        )
        ->tag('serializer.normalizer', ['priority' => -493]);
    $services->alias(TimestampedNormalizer::class, 'silverback.api_components.serializer.normalizer.timestamped');

    $services
        ->set('silverback.api_components.serializer.normalizer.uploadable')
        ->class(UploadableNormalizer::class)
        ->autoconfigure(false)
        ->args(
            [
                new Reference(MediaObjectFactory::class),
                new Reference(UploadableAttributeReader::class),
                new Reference(UploadableFileManager::class),
                new Reference(ResourceMetadataProvider::class),
            ]
        )
        ->tag('serializer.normalizer', ['priority' => -494]);
    $services->alias(UploadableNormalizer::class, 'silverback.api_components.serializer.normalizer.uploadable');

    $services
        ->set('silverback.api_components.serializer.normalizer.user')
        ->class(UserNormalizer::class)
        ->autoconfigure(false)
        ->args(
            [
                new Reference(UserDataProcessor::class),
                new Reference(RoleHierarchyInterface::class),
                new Reference(ResourceMetadataProvider::class),
                new Reference(MercureAuthorization::class),
                new Reference(CurrentUserMatcher::class),
                new Reference(TwoFactorMethods::class),
                new Reference(SsoUserProviders::class, ContainerInterface::NULL_ON_INVALID_REFERENCE),
                new Reference('silverback.api_components.session.idle_timeout'),
            ]
        )
        ->arg('$publishableStatusChecker', new Reference(PublishableStatusChecker::class))
        ->arg('$currentSessionEnd', new Reference('silverback.api_components.session.current_session_end'))
        ->tag('serializer.normalizer', ['priority' => -495]);
    $services->alias(UserNormalizer::class, 'silverback.api_components.serializer.normalizer.user');
};
