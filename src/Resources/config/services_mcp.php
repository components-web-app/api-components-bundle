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
use Cwa\ApiBundle\Action\ChangeHistory\ChangeHistoryRouteLoader;
use Cwa\ApiBundle\AttributeReader\PublishableAttributeReader;
use Cwa\ApiBundle\AttributeReader\UploadableAttributeReader;
use Cwa\ApiBundle\DependencyInjection\CompilerPass\McpCompilerPass;
use Cwa\ApiBundle\Event\ChangeHistoryRestoreEvent;
use Cwa\ApiBundle\Helper\ApiResourceRouteFinder;
use Cwa\ApiBundle\Helper\ComponentUsage\ComponentPlacements;
use Cwa\ApiBundle\Helper\ComponentUsage\ComponentRelations;
use Cwa\ApiBundle\Helper\Publishable\PublishableStatusChecker;
use Cwa\ApiBundle\Mcp\AssistantContext;
use Cwa\ApiBundle\Mcp\AssistantDeleteGuard;
use Cwa\ApiBundle\Mcp\AssistantRestoreGuard;
use Cwa\ApiBundle\Mcp\ComponentFields;
use Cwa\ApiBundle\Mcp\ContentApi;
use Cwa\ApiBundle\Mcp\ContentIriResolver;
use Cwa\ApiBundle\Mcp\DnsRebindingHosts;
use Cwa\ApiBundle\Mcp\HiddenContentChecker;
use Cwa\ApiBundle\Mcp\InputCleaner;
use Cwa\ApiBundle\Mcp\LiveChanges;
use Cwa\ApiBundle\Mcp\LoggedToolHandler;
use Cwa\ApiBundle\Mcp\PublishableComponents;
use Cwa\ApiBundle\Mcp\Serializer\NonContentNormalizer;
use Cwa\ApiBundle\Mcp\SignIn\SignInRouteLoader;
use Cwa\ApiBundle\Mcp\State\ContentToolsProcessor;
use Cwa\ApiBundle\Mcp\State\HistoryToolsProcessor;
use Cwa\ApiBundle\Mcp\State\LiveToolsProcessor;
use Cwa\ApiBundle\Mcp\State\ReadToolsProcessor;
use Cwa\ApiBundle\Mcp\ToolChangeHistoryReader;
use Cwa\ApiBundle\Mcp\ToolGate;
use Cwa\ApiBundle\Mcp\ToolRunner;
use Cwa\ApiBundle\Mcp\ToolSubRequestKernel;
use Symfony\Component\DependencyInjection\ContainerInterface;

return static function (ContainerConfigurator $configurator) {
    $services = $configurator->services();

    $services
        ->set('silverback.api_components.mcp.content_api', ContentApi::class)
        ->autoconfigure(false)
        ->args([
            service('silverback.api_components.helper.access_controlled_sub_request_kernel'),
            service('request_stack'),
            service('doctrine'),
            param('api_platform.exception_to_status'),
        ]);

    $services
        ->set('silverback.api_components.mcp.content_iri_resolver', ContentIriResolver::class)
        ->autoconfigure(false)
        ->args([
            service(ApiResourceRouteFinder::class),
            service(IriConverterInterface::class),
            service('api_platform.metadata.resource.name_collection_factory'),
            service('api_platform.metadata.resource.metadata_collection_factory'),
        ]);

    $services
        ->set('silverback.api_components.mcp.component_fields', ComponentFields::class)
        ->autoconfigure(false)
        ->args([
            service('doctrine'),
            service(PublishableAttributeReader::class),
            service(UploadableAttributeReader::class),
        ]);

    $services
        ->set('silverback.api_components.mcp.publishable_components', PublishableComponents::class)
        ->autoconfigure(false)
        ->args([service(PublishableStatusChecker::class)]);

    $services
        ->set('silverback.api_components.mcp.hidden_content_checker', HiddenContentChecker::class)
        ->autoconfigure(false)
        ->args([
            service('doctrine'),
            service(ComponentPlacements::class),
            service(ComponentRelations::class),
            service('silverback.api_components.mcp.publishable_components'),
        ]);

    $services
        ->set(McpCompilerPass::DNS_REBINDING_HOSTS_ID, DnsRebindingHosts::class)
        ->autoconfigure(false);

    $services
        ->set('silverback.api_components.mcp.input_cleaner', InputCleaner::class)
        ->autoconfigure(false)
        ->args([service('silverback.api_components.helper.rich_text_cleaner')]);

    $services
        ->set('silverback.api_components.mcp.non_content_normalizer', NonContentNormalizer::class)
        ->autoconfigure(false)
        ->args([
            service('request_stack'),
            service('api_platform.resource_class_resolver'),
            service('doctrine'),
            service(IriConverterInterface::class),
        ])
        ->tag('serializer.normalizer', ['priority' => 2000]);

    $services
        ->set(McpCompilerPass::TOOLS_ID, ToolRunner::class)
        ->autoconfigure(false)
        ->args([
            '$requestStack' => service('request_stack'),
            '$gate' => service('silverback.api_components.mcp.tool_gate'),
        ])
        ->tag('mcp.tool');

    $services
        ->set(ReadToolsProcessor::class)
        ->autoconfigure(false)
        ->args([
            '$runner' => service(McpCompilerPass::TOOLS_ID),
            '$contentApi' => service('silverback.api_components.mcp.content_api'),
            '$iriResolver' => service('silverback.api_components.mcp.content_iri_resolver'),
        ])
        ->tag('api_platform.state_processor');

    $services
        ->set(ContentToolsProcessor::class)
        ->autoconfigure(false)
        ->args([
            '$runner' => service(McpCompilerPass::TOOLS_ID),
            '$inputCleaner' => service('silverback.api_components.mcp.input_cleaner'),
            '$contentApi' => service('silverback.api_components.mcp.content_api'),
            '$iriResolver' => service('silverback.api_components.mcp.content_iri_resolver'),
            '$componentFields' => service('silverback.api_components.mcp.component_fields'),
            '$publishableComponents' => service('silverback.api_components.mcp.publishable_components'),
            '$hiddenContentChecker' => service('silverback.api_components.mcp.hidden_content_checker'),
            '$liveChanges' => service('silverback.api_components.mcp.live_changes'),
        ])
        ->tag('api_platform.state_processor');

    $services
        ->set(LiveToolsProcessor::class)
        ->autoconfigure(false)
        ->args([
            '$runner' => service(McpCompilerPass::TOOLS_ID),
            '$contentApi' => service('silverback.api_components.mcp.content_api'),
            '$iriResolver' => service('silverback.api_components.mcp.content_iri_resolver'),
            '$publishableComponents' => service('silverback.api_components.mcp.publishable_components'),
            '$liveChanges' => service('silverback.api_components.mcp.live_changes'),
        ])
        ->tag('api_platform.state_processor');

    $services
        ->set(HistoryToolsProcessor::class)
        ->autoconfigure(false)
        ->args([
            '$runner' => service(McpCompilerPass::TOOLS_ID),
            '$contentApi' => service('silverback.api_components.mcp.content_api'),
            '$changeHistoryEnabled' => param(ChangeHistoryRouteLoader::ENABLED_PARAMETER),
        ])
        ->tag('api_platform.state_processor');

    $services
        ->set('silverback.api_components.mcp.live_changes', LiveChanges::class)
        ->autoconfigure(false)
        ->args([
            service('security.token_storage'),
            service(PublishableStatusChecker::class),
            param(LiveChanges::PARAMETER),
        ]);

    $services
        ->set('silverback.api_components.mcp.assistant_delete_guard', AssistantDeleteGuard::class)
        ->autoconfigure(false)
        ->args([
            '$assistantContext' => service('silverback.api_components.mcp.assistant_context'),
            '$publishableAttributeReader' => service(PublishableAttributeReader::class),
        ])
        ->tag('doctrine.event_listener', ['event' => 'onFlush', 'priority' => -1000]);

    $services
        ->set('silverback.api_components.mcp.assistant_restore_guard', AssistantRestoreGuard::class)
        ->autoconfigure(false)
        ->args([
            '$assistantContext' => service('silverback.api_components.mcp.assistant_context'),
            '$registry' => service('doctrine'),
            '$iriConverter' => service(IriConverterInterface::class),
            '$publishableAttributeReader' => service(PublishableAttributeReader::class),
            '$liveChanges' => service('silverback.api_components.mcp.live_changes'),
            '$hiddenContentChecker' => service('silverback.api_components.mcp.hidden_content_checker'),
            '$componentFields' => service('silverback.api_components.mcp.component_fields'),
            '$publishableComponents' => service('silverback.api_components.mcp.publishable_components'),
            '$iriResolver' => service('silverback.api_components.mcp.content_iri_resolver'),
        ])
        ->tag('kernel.event_listener', ['event' => ChangeHistoryRestoreEvent::class]);

    $services
        ->set('silverback.api_components.mcp.change_history_reader', ToolChangeHistoryReader::class)
        ->decorate('silverback.api_components.change_history.reader', invalidBehavior: ContainerInterface::IGNORE_ON_INVALID_REFERENCE)
        ->autoconfigure(false)
        ->args([
            '$reader' => service('.inner'),
            '$requestStack' => service('request_stack'),
            '$tokenStorage' => service('security.token_storage'),
            '$iriConverter' => service(IriConverterInterface::class),
        ]);

    $services
        ->set('silverback.api_components.mcp.tool_sub_request_kernel', ToolSubRequestKernel::class)
        ->decorate('silverback.api_components.helper.access_controlled_kernel')
        ->autoconfigure(false)
        ->args([
            '$kernel' => service('.inner'),
            '$requestStack' => service('request_stack'),
        ]);

    $services
        ->set('silverback.api_components.mcp.assistant_context', AssistantContext::class)
        ->autoconfigure(false)
        ->args([
            '$requestStack' => service('request_stack'),
            '$tokenStorage' => service('security.token_storage'),
        ]);

    $services
        ->set('silverback.api_components.mcp.tool_gate', ToolGate::class)
        ->autoconfigure(false)
        ->args([
            '$assistantContext' => service('silverback.api_components.mcp.assistant_context'),
            '$isSignInEnabled' => param(SignInRouteLoader::ENABLED_PARAMETER),
        ]);

    $services
        ->set('silverback.api_components.mcp.logged_tool_handler', LoggedToolHandler::class)
        ->decorate(McpCompilerPass::HANDLER_ID)
        ->autoconfigure(false)
        ->args([
            service('.inner'),
            service('security.token_storage'),
            service('logger')->nullOnInvalid(),
        ]);
};
