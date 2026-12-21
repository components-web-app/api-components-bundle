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
use Cwa\ApiBundle\Action\ChangeHistory\ChangeHistoryRouteLoader;
use Cwa\ApiBundle\AttributeReader\PublishableAttributeReader;
use Cwa\ApiBundle\AttributeReader\RoutePrefixAttributeReader;
use Cwa\ApiBundle\AttributeReader\UploadableAttributeReader;
use Cwa\ApiBundle\DependencyInjection\CompilerPass\McpCompilerPass;
use Cwa\ApiBundle\Event\ChangeHistoryRestoreEvent;
use Cwa\ApiBundle\Flysystem\FilesystemProvider;
use Cwa\ApiBundle\Helper\ApiResourceRouteFinder;
use Cwa\ApiBundle\Helper\ComponentUsage\ComponentPlacements;
use Cwa\ApiBundle\Helper\ComponentUsage\ComponentRelations;
use Cwa\ApiBundle\Helper\Publishable\PublishableStatusChecker;
use Cwa\ApiBundle\Helper\Uploadable\UploadableFileManager;
use Cwa\ApiBundle\Mcp\AssistantContext;
use Cwa\ApiBundle\Mcp\AssistantDeleteGuard;
use Cwa\ApiBundle\Mcp\AssistantRestoreGuard;
use Cwa\ApiBundle\Mcp\ComponentFields;
use Cwa\ApiBundle\Mcp\ContentApi;
use Cwa\ApiBundle\Mcp\ContentIriResolver;
use Cwa\ApiBundle\Mcp\DnsRebindingHosts;
use Cwa\ApiBundle\Mcp\FileCopies;
use Cwa\ApiBundle\Mcp\HiddenContentChecker;
use Cwa\ApiBundle\Mcp\InputCleaner;
use Cwa\ApiBundle\Mcp\LiveChanges;
use Cwa\ApiBundle\Mcp\LoggedToolHandler;
use Cwa\ApiBundle\Mcp\PageDataComponents;
use Cwa\ApiBundle\Mcp\PageDataTypes;
use Cwa\ApiBundle\Mcp\PublishableComponents;
use Cwa\ApiBundle\Mcp\Serializer\NonContentNormalizer;
use Cwa\ApiBundle\Mcp\SignIn\SignInRouteLoader;
use Cwa\ApiBundle\Mcp\SiteLinks;
use Cwa\ApiBundle\Mcp\State\ContentToolsProcessor;
use Cwa\ApiBundle\Mcp\State\HistoryToolsProcessor;
use Cwa\ApiBundle\Mcp\State\LiveToolsProcessor;
use Cwa\ApiBundle\Mcp\State\ReadToolsProcessor;
use Cwa\ApiBundle\Mcp\ToolChangeHistoryReader;
use Cwa\ApiBundle\Mcp\ToolGate;
use Cwa\ApiBundle\Mcp\ToolRunner;
use Cwa\ApiBundle\Mcp\ToolSubRequestKernel;
use Cwa\ApiBundle\Metadata\Factory\PageDataMetadataFactoryInterface;
use Cwa\ApiBundle\Repository\Core\PageRepository;
use Symfony\Component\DependencyInjection\ContainerInterface;

return static function (ContainerConfigurator $configurator) {
    $services = $configurator->services();

    $services
        ->set('cwa_api.mcp.content_api', ContentApi::class)
        ->autoconfigure(false)
        ->args([
            service('cwa_api.helper.access_controlled_sub_request_kernel'),
            service('request_stack'),
            service('doctrine'),
            param('api_platform.exception_to_status'),
        ]);

    $services
        ->set('cwa_api.mcp.content_iri_resolver', ContentIriResolver::class)
        ->autoconfigure(false)
        ->args([
            service(ApiResourceRouteFinder::class),
            service(IriConverterInterface::class),
            service('api_platform.metadata.resource.name_collection_factory'),
            service('api_platform.metadata.resource.metadata_collection_factory'),
        ]);

    $services
        ->set('cwa_api.mcp.component_fields', ComponentFields::class)
        ->autoconfigure(false)
        ->args([
            service('doctrine'),
            service(PublishableAttributeReader::class),
            service(UploadableAttributeReader::class),
            service('api_platform.metadata.property.metadata_factory'),
            service(PageDataMetadataFactoryInterface::class),
        ]);

    $services
        ->set('cwa_api.mcp.page_data_types', PageDataTypes::class)
        ->autoconfigure(false)
        ->args([
            service('cwa_api.mcp.content_iri_resolver'),
            service('cwa_api.mcp.component_fields'),
            service('cwa_api.mcp.publishable_components'),
            service(RoutePrefixAttributeReader::class),
            service(PageRepository::class),
            service('cwa_api.doctrine.repository.page_data'),
        ]);

    $services
        ->set('cwa_api.mcp.page_data_components', PageDataComponents::class)
        ->autoconfigure(false)
        ->args([
            service('cwa_api.mcp.content_api'),
            service('cwa_api.mcp.content_iri_resolver'),
            service('cwa_api.mcp.page_data_types'),
            service('cwa_api.mcp.publishable_components'),
            service('cwa_api.mcp.hidden_content_checker'),
            service('cwa_api.mcp.live_changes'),
            service('logger')->nullOnInvalid(),
        ]);

    $services
        ->set('cwa_api.mcp.file_copies', FileCopies::class)
        ->autoconfigure(false)
        ->args([
            service('cwa_api.mcp.content_api'),
            service('cwa_api.mcp.content_iri_resolver'),
            service(UploadableAttributeReader::class),
            service(UploadableFileManager::class),
            service(FilesystemProvider::class),
        ]);

    $services
        ->set('cwa_api.mcp.publishable_components', PublishableComponents::class)
        ->autoconfigure(false)
        ->args([service(PublishableStatusChecker::class)]);

    $services
        ->set('cwa_api.mcp.hidden_content_checker', HiddenContentChecker::class)
        ->autoconfigure(false)
        ->args([
            service('doctrine'),
            service(ComponentPlacements::class),
            service(ComponentRelations::class),
            service('cwa_api.mcp.publishable_components'),
        ]);

    $services
        ->set(McpCompilerPass::DNS_REBINDING_HOSTS_ID, DnsRebindingHosts::class)
        ->autoconfigure(false);

    $services
        ->set('cwa_api.mcp.input_cleaner', InputCleaner::class)
        ->autoconfigure(false)
        ->args([service('cwa_api.helper.rich_text_cleaner')]);

    $services
        ->set('cwa_api.mcp.non_content_normalizer', NonContentNormalizer::class)
        ->autoconfigure(false)
        ->args([
            service('request_stack'),
            service('api_platform.resource_class_resolver'),
            service('doctrine'),
            service(IriConverterInterface::class),
        ])
        ->tag('serializer.normalizer', ['priority' => 2000]);

    $services
        ->set('cwa_api.mcp.site_links', SiteLinks::class)
        ->autoconfigure(false)
        ->args(['$frontEndOrigin' => abstract_arg('mcp.front_end_origin')]);

    $services
        ->set(McpCompilerPass::TOOLS_ID, ToolRunner::class)
        ->autoconfigure(false)
        ->args([
            '$requestStack' => service('request_stack'),
            '$gate' => service('cwa_api.mcp.tool_gate'),
        ])
        ->tag('mcp.tool');

    $services
        ->set(ReadToolsProcessor::class)
        ->autoconfigure(false)
        ->args([
            '$runner' => service(McpCompilerPass::TOOLS_ID),
            '$contentApi' => service('cwa_api.mcp.content_api'),
            '$iriResolver' => service('cwa_api.mcp.content_iri_resolver'),
            '$pageDataTypes' => service('cwa_api.mcp.page_data_types'),
            '$siteLinks' => service('cwa_api.mcp.site_links'),
        ])
        ->tag('api_platform.state_processor');

    $services
        ->set(ContentToolsProcessor::class)
        ->autoconfigure(false)
        ->args([
            '$runner' => service(McpCompilerPass::TOOLS_ID),
            '$inputCleaner' => service('cwa_api.mcp.input_cleaner'),
            '$contentApi' => service('cwa_api.mcp.content_api'),
            '$iriResolver' => service('cwa_api.mcp.content_iri_resolver'),
            '$componentFields' => service('cwa_api.mcp.component_fields'),
            '$publishableComponents' => service('cwa_api.mcp.publishable_components'),
            '$hiddenContentChecker' => service('cwa_api.mcp.hidden_content_checker'),
            '$liveChanges' => service('cwa_api.mcp.live_changes'),
            '$fileCopies' => service('cwa_api.mcp.file_copies'),
            '$pageDataTypes' => service('cwa_api.mcp.page_data_types'),
            '$pageDataComponents' => service('cwa_api.mcp.page_data_components'),
            '$siteLinks' => service('cwa_api.mcp.site_links'),
        ])
        ->tag('api_platform.state_processor');

    $services
        ->set(LiveToolsProcessor::class)
        ->autoconfigure(false)
        ->args([
            '$runner' => service(McpCompilerPass::TOOLS_ID),
            '$contentApi' => service('cwa_api.mcp.content_api'),
            '$iriResolver' => service('cwa_api.mcp.content_iri_resolver'),
            '$publishableComponents' => service('cwa_api.mcp.publishable_components'),
            '$liveChanges' => service('cwa_api.mcp.live_changes'),
        ])
        ->tag('api_platform.state_processor');

    $services
        ->set(HistoryToolsProcessor::class)
        ->autoconfigure(false)
        ->args([
            '$runner' => service(McpCompilerPass::TOOLS_ID),
            '$contentApi' => service('cwa_api.mcp.content_api'),
            '$changeHistoryEnabled' => param(ChangeHistoryRouteLoader::ENABLED_PARAMETER),
        ])
        ->tag('api_platform.state_processor');

    $services
        ->set('cwa_api.mcp.live_changes', LiveChanges::class)
        ->autoconfigure(false)
        ->args([
            service('security.token_storage'),
            service(PublishableStatusChecker::class),
            param(LiveChanges::PARAMETER),
        ]);

    $services
        ->set('cwa_api.mcp.assistant_delete_guard', AssistantDeleteGuard::class)
        ->autoconfigure(false)
        ->args([
            '$assistantContext' => service('cwa_api.mcp.assistant_context'),
            '$publishableAttributeReader' => service(PublishableAttributeReader::class),
        ])
        ->tag('doctrine.event_listener', ['event' => 'onFlush', 'priority' => -1000]);

    $services
        ->set('cwa_api.mcp.assistant_restore_guard', AssistantRestoreGuard::class)
        ->autoconfigure(false)
        ->args([
            '$assistantContext' => service('cwa_api.mcp.assistant_context'),
            '$registry' => service('doctrine'),
            '$iriConverter' => service(IriConverterInterface::class),
            '$publishableAttributeReader' => service(PublishableAttributeReader::class),
            '$liveChanges' => service('cwa_api.mcp.live_changes'),
            '$hiddenContentChecker' => service('cwa_api.mcp.hidden_content_checker'),
            '$componentFields' => service('cwa_api.mcp.component_fields'),
            '$publishableComponents' => service('cwa_api.mcp.publishable_components'),
            '$iriResolver' => service('cwa_api.mcp.content_iri_resolver'),
        ])
        ->tag('kernel.event_listener', ['event' => ChangeHistoryRestoreEvent::class]);

    $services
        ->set('cwa_api.mcp.change_history_reader', ToolChangeHistoryReader::class)
        ->decorate('cwa_api.change_history.reader', invalidBehavior: ContainerInterface::IGNORE_ON_INVALID_REFERENCE)
        ->autoconfigure(false)
        ->args([
            '$reader' => service('.inner'),
            '$requestStack' => service('request_stack'),
            '$tokenStorage' => service('security.token_storage'),
            '$iriConverter' => service(IriConverterInterface::class),
        ]);

    $services
        ->set('cwa_api.mcp.tool_sub_request_kernel', ToolSubRequestKernel::class)
        ->decorate('cwa_api.helper.access_controlled_kernel')
        ->autoconfigure(false)
        ->args([
            '$kernel' => service('.inner'),
            '$requestStack' => service('request_stack'),
        ]);

    $services
        ->set('cwa_api.mcp.assistant_context', AssistantContext::class)
        ->autoconfigure(false)
        ->args([
            '$requestStack' => service('request_stack'),
            '$tokenStorage' => service('security.token_storage'),
        ]);

    $services
        ->set('cwa_api.mcp.tool_gate', ToolGate::class)
        ->autoconfigure(false)
        ->args([
            '$assistantContext' => service('cwa_api.mcp.assistant_context'),
            '$isSignInEnabled' => param(SignInRouteLoader::ENABLED_PARAMETER),
        ]);

    $services
        ->set('cwa_api.mcp.logged_tool_handler', LoggedToolHandler::class)
        ->decorate(McpCompilerPass::HANDLER_ID)
        ->autoconfigure(false)
        ->args([
            service('.inner'),
            service('security.token_storage'),
            service('logger')->nullOnInvalid(),
        ]);
};
