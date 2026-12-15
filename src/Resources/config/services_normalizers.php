<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Resources\config;

use ApiPlatform\Metadata\IriConverterInterface;
use ApiPlatform\Metadata\ResourceClassResolverInterface;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use Silverback\ApiComponentsBundle\AttributeReader\TimestampedAttributeReader;
use Silverback\ApiComponentsBundle\AttributeReader\UploadableAttributeReader;
use Silverback\ApiComponentsBundle\DataCollector\CwaCollectorData;
use Silverback\ApiComponentsBundle\DataProvider\PageDataProvider;
use Silverback\ApiComponentsBundle\Factory\Uploadable\MediaObjectFactory;
use Silverback\ApiComponentsBundle\Helper\ApiResourceRouteFinder;
use Silverback\ApiComponentsBundle\Helper\Collection\CollectionQueryParameters;
use Silverback\ApiComponentsBundle\Helper\Page\ManifestTreeLoader;
use Silverback\ApiComponentsBundle\Helper\Publishable\DraftWriteGuard;
use Silverback\ApiComponentsBundle\Helper\Publishable\PublishableStatusChecker;
use Silverback\ApiComponentsBundle\Helper\Route\RouteLiveResolver;
use Silverback\ApiComponentsBundle\Helper\Sso\SsoUserProviders;
use Silverback\ApiComponentsBundle\Helper\Timestamped\TimestampedDataPersister;
use Silverback\ApiComponentsBundle\Helper\TwoFactor\TwoFactorMethods;
use Silverback\ApiComponentsBundle\Helper\Uploadable\UploadableFileManager;
use Silverback\ApiComponentsBundle\Helper\User\CurrentUserMatcher;
use Silverback\ApiComponentsBundle\Helper\User\UserDataProcessor;
use Silverback\ApiComponentsBundle\HttpCache\ResponseExpiry;
use Silverback\ApiComponentsBundle\Mercure\MercureAuthorization;
use Silverback\ApiComponentsBundle\Repository\Core\RouteRepository;
use Silverback\ApiComponentsBundle\Serializer\Normalizer\AbstractResourceNormalizer;
use Silverback\ApiComponentsBundle\Serializer\Normalizer\CollectionNormalizer;
use Silverback\ApiComponentsBundle\Serializer\Normalizer\ComponentGroupNormalizer;
use Silverback\ApiComponentsBundle\Serializer\Normalizer\ComponentPositionNormalizer;
use Silverback\ApiComponentsBundle\Serializer\Normalizer\DataUriNormalizer;
use Silverback\ApiComponentsBundle\Serializer\Normalizer\EmbeddedRouteDenormalizer;
use Silverback\ApiComponentsBundle\Serializer\Normalizer\LayoutManifestNormalizer;
use Silverback\ApiComponentsBundle\Serializer\Normalizer\LinkNormalizer;
use Silverback\ApiComponentsBundle\Serializer\Normalizer\MetadataNormalizer;
use Silverback\ApiComponentsBundle\Serializer\Normalizer\NestedWriteDenormalizer;
use Silverback\ApiComponentsBundle\Serializer\Normalizer\PageDataNormalizer;
use Silverback\ApiComponentsBundle\Serializer\Normalizer\PageUiComponentNormalizer;
use Silverback\ApiComponentsBundle\Serializer\Normalizer\PersistedNormalizer;
use Silverback\ApiComponentsBundle\Serializer\Normalizer\PublishableNormalizer;
use Silverback\ApiComponentsBundle\Serializer\Normalizer\ResourceManifestNormalizer;
use Silverback\ApiComponentsBundle\Serializer\Normalizer\RichTextDenormalizer;
use Silverback\ApiComponentsBundle\Serializer\Normalizer\RouteChildrenNormalizer;
use Silverback\ApiComponentsBundle\Serializer\Normalizer\RouteNormalizer;
use Silverback\ApiComponentsBundle\Serializer\Normalizer\TemplatePageNormalizer;
use Silverback\ApiComponentsBundle\Serializer\Normalizer\TimestampedNormalizer;
use Silverback\ApiComponentsBundle\Serializer\Normalizer\UnresolvableRelationDenormalizer;
use Silverback\ApiComponentsBundle\Serializer\Normalizer\UploadableNormalizer;
use Silverback\ApiComponentsBundle\Serializer\Normalizer\UserNormalizer;
use Silverback\ApiComponentsBundle\Serializer\ResourceMetadata\ResourceMetadataProvider;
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
        ->tag('serializer.normalizer', ['priority' => -499]);
    $services->alias(AbstractResourceNormalizer::class, 'silverback.api_components.serializer.normalizer.abstract_resource');

    $services
        ->set('silverback.api_components.serializer.normalizer.collection')
        ->class(CollectionNormalizer::class)
        ->autoconfigure(false)
        ->args([
            new Reference(ResourceMetadataProvider::class),
            new Reference(CollectionQueryParameters::class),
        ])
        ->tag('serializer.normalizer', ['priority' => -499]);
    $services->alias(CollectionNormalizer::class, 'silverback.api_components.serializer.normalizer.collection');

    $services
        ->set('silverback.api_components.serializer.normalizer.component_group')
        ->class(ComponentGroupNormalizer::class)
        ->autoconfigure(false)
        ->args([
            new Reference('api_platform.iri_converter'),
            new Reference('silverback.api_components.helper.listed_component_positions'),
        ])
        ->tag('serializer.normalizer', ['priority' => -498]);
    $services->alias(ComponentGroupNormalizer::class, 'silverback.api_components.serializer.normalizer.component_group');

    $services
        ->set('silverback.api_components.serializer.normalizer.layout_manifest')
        ->class(LayoutManifestNormalizer::class)
        ->autoconfigure(false)
        ->tag('serializer.normalizer', ['priority' => -498]);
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
            '$anchors' => new Reference('silverback.api_components.helper.component_position_anchors'),
            '$collectorData' => new Reference(CwaCollectorData::class, ContainerInterface::NULL_ON_INVALID_REFERENCE),
        ])
        ->tag('serializer.normalizer', ['priority' => -499]);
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
        ->tag('serializer.normalizer', ['priority' => -499]);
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
        ->tag('serializer.normalizer', ['priority' => -499]);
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
        ->tag('serializer.normalizer', ['priority' => -499]);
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
        )->tag('serializer.normalizer', ['priority' => -499]);
    $services->alias(PageDataNormalizer::class, 'silverback.api_components.serializer.normalizer.page_data');

    $services
        ->set('silverback.api_components.serializer.normalizer.resource_manifest')
        ->class(ResourceManifestNormalizer::class)
        ->autoconfigure(false)
        ->args([new Reference(ManifestTreeLoader::class)])
        ->tag('serializer.normalizer', ['priority' => -499]);
    $services->alias(ResourceManifestNormalizer::class, 'silverback.api_components.serializer.normalizer.resource_manifest');

    $services
        ->set('silverback.api_components.serializer.normalizer.route_children')
        ->class(RouteChildrenNormalizer::class)
        ->autoconfigure(false)
        ->tag('serializer.normalizer', ['priority' => -499]);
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
        ->tag('serializer.normalizer', ['priority' => -499]);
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
        ->tag('serializer.normalizer', ['priority' => -499]);
    $services->alias(TemplatePageNormalizer::class, 'silverback.api_components.serializer.normalizer.template_page');

    $services
        ->set('silverback.api_components.serializer.normalizer.page_ui_component')
        ->class(PageUiComponentNormalizer::class)
        ->autoconfigure(false)
        ->tag('serializer.normalizer', ['priority' => -499]);
    $services->alias(PageUiComponentNormalizer::class, 'silverback.api_components.serializer.normalizer.page_ui_component');

    $services
        ->set('silverback.api_components.serializer.normalizer.embedded_route')
        ->class(EmbeddedRouteDenormalizer::class)
        ->autoconfigure(false)
        ->args([new Reference(RouteRepository::class)])
        ->tag('serializer.normalizer', ['priority' => -499]);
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
        ->tag('serializer.normalizer', ['priority' => -499]);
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
        ->tag('serializer.normalizer', ['priority' => -499]);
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
        ->tag('serializer.normalizer', ['priority' => -499]);
    $services->alias(UserNormalizer::class, 'silverback.api_components.serializer.normalizer.user');
};
