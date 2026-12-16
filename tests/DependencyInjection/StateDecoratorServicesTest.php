<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Tests\DependencyInjection;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Silverback\ApiComponentsBundle\DataProcessor\StateProcessor\AccountChangeStepUpStateProcessor;
use Silverback\ApiComponentsBundle\DataProcessor\StateProcessor\CollectionSerializeStateProcessor;
use Silverback\ApiComponentsBundle\DataProcessor\StateProcessor\ComponentPositionPlacementStateProcessor;
use Silverback\ApiComponentsBundle\DataProcessor\StateProcessor\ComponentPositionRemovalStateProcessor;
use Silverback\ApiComponentsBundle\DataProcessor\StateProcessor\DeletedResourceStateProcessor;
use Silverback\ApiComponentsBundle\DataProcessor\StateProcessor\DraftWriteStateProcessor;
use Silverback\ApiComponentsBundle\DataProcessor\StateProcessor\FormSerializeStateProcessor;
use Silverback\ApiComponentsBundle\DataProcessor\StateProcessor\LastSuperAdminStateProcessor;
use Silverback\ApiComponentsBundle\DataProcessor\StateProcessor\PublishableWriteStateProcessor;
use Silverback\ApiComponentsBundle\DataProcessor\StateProcessor\ResourceVersionConflictStateProcessor;
use Silverback\ApiComponentsBundle\DataProcessor\StateProcessor\RoutableMoveStateProcessor;
use Silverback\ApiComponentsBundle\DataProcessor\StateProcessor\RouteRedirectStateProcessor;
use Silverback\ApiComponentsBundle\DataProcessor\StateProcessor\UploadableWriteStateProcessor;
use Silverback\ApiComponentsBundle\DataProcessor\StateProcessor\UserNotificationStateProcessor;
use Silverback\ApiComponentsBundle\DataProcessor\StateProcessor\UserPasswordStateProcessor;
use Silverback\ApiComponentsBundle\DataProvider\StateProvider\ComponentUsageStateProvider;
use Silverback\ApiComponentsBundle\DataProvider\StateProvider\DenyAccessStateProvider;
use Silverback\ApiComponentsBundle\DataProvider\StateProvider\DownloadStateProvider;
use Silverback\ApiComponentsBundle\DataProvider\StateProvider\ManifestTreeStateProvider;
use Silverback\ApiComponentsBundle\DataProvider\StateProvider\PublishableDeserializeStateProvider;
use Silverback\ApiComponentsBundle\DataProvider\StateProvider\PublishableReadStateProvider;
use Silverback\ApiComponentsBundle\DataProvider\StateProvider\PublishPermissionStateProvider;
use Silverback\ApiComponentsBundle\DataProvider\StateProvider\QueryStringStateProvider;
use Silverback\ApiComponentsBundle\DataProvider\StateProvider\ResourceVersionStateProvider;
use Silverback\ApiComponentsBundle\DataProvider\StateProvider\SsoProvidersStateProvider;
use Silverback\ApiComponentsBundle\DataProvider\StateProvider\TemplatePageDataCountStateProvider;
use Silverback\ApiComponentsBundle\DataProvider\StateProvider\TwoFactorMethodsStateProvider;
use Silverback\ApiComponentsBundle\DataProvider\StateProvider\UploadStateProvider;
use Silverback\ApiComponentsBundle\Helper\Collection\CollectionPopulator;
use Silverback\ApiComponentsBundle\Helper\Publishable\PublishableDraftMerger;
use Silverback\ApiComponentsBundle\Helper\User\UserWriteNotifier;
use Symfony\Component\Config\FileLocator;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Loader\PhpFileLoader;
use Symfony\Component\DependencyInjection\Reference;

class StateDecoratorServicesTest extends TestCase
{
    /**
     * @return iterable<string, array{string, class-string, string, int}>
     */
    public static function decorators(): iterable
    {
        yield 'deny access after the read and its security check' => [
            'silverback.api_components.api_platform.state_provider.deny_access',
            DenyAccessStateProvider::class,
            'api_platform.state_provider.read',
            -20,
        ];
        yield 'component usage outside deny access, so a denied component shows no usage' => [
            'silverback.api_components.api_platform.state_provider.component_usage',
            ComponentUsageStateProvider::class,
            'api_platform.state_provider.read',
            -40,
        ];
        yield 'manifest tree outside every access check, so a refused manifest loads no tree' => [
            'silverback.api_components.api_platform.state_provider.manifest_tree',
            ManifestTreeStateProvider::class,
            'api_platform.state_provider.read',
            -65,
        ];
        yield 'template page data count outermost, so only a page collection every access check let through is counted' => [
            'silverback.api_components.api_platform.state_provider.template_page_data_count',
            TemplatePageDataCountStateProvider::class,
            'api_platform.state_provider.read',
            -70,
        ];
        yield 'two-factor methods outside every access check, so only a user collection the caller may list is looked up' => [
            'silverback.api_components.api_platform.state_provider.two_factor_methods',
            TwoFactorMethodsStateProvider::class,
            'api_platform.state_provider.read',
            -75,
        ];
        yield 'linked providers outside every access check, so only a user collection the caller may list is looked up' => [
            'silverback.api_components.api_platform.state_provider.sso_providers',
            SsoProvidersStateProvider::class,
            'api_platform.state_provider.read',
            -76,
        ];
        yield 'publish permission refusal just outside the access checks, so a drafts-only caller is told why' => [
            'silverback.api_components.api_platform.state_provider.publish_permission',
            PublishPermissionStateProvider::class,
            'api_platform.state_provider.read',
            -15,
        ];
        yield 'query string check outermost on the read, so nothing is read with a value a database refuses' => [
            'silverback.api_components.api_platform.state_provider.query_string',
            QueryStringStateProvider::class,
            'api_platform.state_provider.read',
            -80,
        ];
        yield 'account change factor spent outside every other user write and outside the last super admin transaction, after validation, so a refused or wrong factor writes and sends nothing' => [
            'silverback.api_components.api_platform.state_processor.account_change_step_up',
            AccountChangeStepUpStateProcessor::class,
            'api_platform.state_processor.locator',
            14,
        ];
        yield 'user notification after the persist, outside uploadable and inside publishable' => [
            'silverback.api_components.api_platform.state_processor.user_notification',
            UserNotificationStateProcessor::class,
            'api_platform.state_processor.locator',
            15,
        ];
        yield 'user password hashed before the persist, after validation, so the notification sees the new hash' => [
            'silverback.api_components.api_platform.state_processor.user_password',
            UserPasswordStateProcessor::class,
            'api_platform.state_processor.locator',
            16,
        ];
        yield 'last super admin check after the password hash and before any other write, so its lock is held only around the write and the emails follow the commit' => [
            'silverback.api_components.api_platform.state_processor.last_super_admin',
            LastSuperAdminStateProcessor::class,
            'api_platform.state_processor.locator',
            17,
        ];
        yield 'route redirects innermost, straight after the persist' => [
            'silverback.api_components.api_platform.state_processor.route_redirect',
            RouteRedirectStateProcessor::class,
            'api_platform.state_processor.locator',
            50,
        ];
        yield 'routable move rewrites routes straight after the persist, inside route redirects and outside position placement' => [
            'silverback.api_components.api_platform.state_processor.routable_move',
            RoutableMoveStateProcessor::class,
            'api_platform.state_processor.locator',
            55,
        ];
        yield 'delete cascade before the remove, after publishable and uploadable' => [
            'silverback.api_components.api_platform.state_processor.deleted_resource',
            DeletedResourceStateProcessor::class,
            'api_platform.state_processor.locator',
            30,
        ];
        yield 'component position removal before the remove, after the delete cascade' => [
            'silverback.api_components.api_platform.state_processor.component_position_removal',
            ComponentPositionRemovalStateProcessor::class,
            'api_platform.state_processor.locator',
            40,
        ];
        yield 'publishable merge on read between deny access and component usage' => [
            'silverback.api_components.api_platform.state_provider.publishable_read',
            PublishableReadStateProvider::class,
            'api_platform.state_provider.read',
            -30,
        ];
        yield 'publication date guard after deserialization and its security check' => [
            'silverback.api_components.api_platform.state_provider.publishable_deserialize',
            PublishableDeserializeStateProvider::class,
            'api_platform.state_provider.deserialize',
            -10,
        ];
        yield 'publishable merge outermost on the write, so the merged resource is what is persisted' => [
            'silverback.api_components.api_platform.state_processor.publishable_write',
            PublishableWriteStateProcessor::class,
            'api_platform.state_processor.locator',
            10,
        ];
        yield 'uploadable files around the persist, inside publishable' => [
            'silverback.api_components.api_platform.state_processor.uploadable_write',
            UploadableWriteStateProcessor::class,
            'api_platform.state_processor.locator',
            20,
        ];
        yield 'position placement innermost on the write, so the group is locked only around the persist' => [
            'silverback.api_components.api_platform.state_processor.component_position_placement',
            ComponentPositionPlacementStateProcessor::class,
            'api_platform.state_processor.locator',
            60,
        ];
        yield 'upload outermost on the read, so the read resource has passed every access check' => [
            'silverback.api_components.api_platform.state_provider.upload',
            UploadStateProvider::class,
            'api_platform.state_provider.read',
            -50,
        ];
        yield 'download outermost on the read, so the read resource has passed every access check' => [
            'silverback.api_components.api_platform.state_provider.download',
            DownloadStateProvider::class,
            'api_platform.state_provider.read',
            -50,
        ];
        yield 'if-match outermost on the read, so only a caller every access check let through learns the version' => [
            'silverback.api_components.api_platform.state_provider.resource_version',
            ResourceVersionStateProvider::class,
            'api_platform.state_provider.read',
            -60,
        ];
        yield 'version conflicts outermost on the write, so a refusal from any flush is a 412' => [
            'silverback.api_components.api_platform.state_processor.resource_version_conflict',
            ResourceVersionConflictStateProcessor::class,
            'api_platform.state_processor.locator',
            5,
        ];
        yield 'a drafts-only write refused before anything else on the write' => [
            'silverback.api_components.api_platform.state_processor.draft_write',
            DraftWriteStateProcessor::class,
            'api_platform.state_processor.locator',
            4,
        ];
        yield 'collection filled before serialization, inside the form view' => [
            'silverback.api_components.api_platform.state_processor.collection_serialize',
            CollectionSerializeStateProcessor::class,
            'api_platform.state_processor.serialize',
            20,
        ];
        yield 'form view and submit before serialization' => [
            'silverback.api_components.api_platform.state_processor.form_serialize',
            FormSerializeStateProcessor::class,
            'api_platform.state_processor.serialize',
            10,
        ];
    }

    #[DataProvider('decorators')]
    public function test_the_decorator_wraps_a_service_that_exists_whether_or_not_symfony_listeners_are_used(string $id, string $class, string $decorated, int $priority): void
    {
        $container = new ContainerBuilder();
        $loader = new PhpFileLoader($container, new FileLocator(__DIR__ . '/../../src/Resources/config'));
        $loader->load('services.php');
        $loader->load('services_two_factor.php');
        $loader->load('services_sso.php');

        $definition = $container->getDefinition($id);

        self::assertSame($class, $definition->getClass());
        self::assertFalse($definition->isAutoconfigured());
        self::assertSame([$decorated, null, $priority], $definition->getDecoratedService());
        $inner = $definition->getArguments()['$decorated'] ?? $definition->getArgument(0);
        self::assertInstanceOf(Reference::class, $inner);
        self::assertSame($id . '.inner', (string) $inner);
        self::assertSame($id, (string) $container->getAlias($class));
    }

    /**
     * @return iterable<string, array{string, class-string}>
     */
    public static function helpers(): iterable
    {
        yield 'draft merger' => ['silverback.api_components.helper.publishable.draft_merger', PublishableDraftMerger::class];
        yield 'user write notifier' => ['silverback.api_components.helper.user.write_notifier', UserWriteNotifier::class];
        yield 'collection populator' => ['silverback.api_components.helper.collection.populator', CollectionPopulator::class];
    }

    #[DataProvider('helpers')]
    public function test_the_helpers_the_decorators_call_are_plain_services_not_listeners(string $id, string $class): void
    {
        $container = new ContainerBuilder();
        (new PhpFileLoader($container, new FileLocator(__DIR__ . '/../../src/Resources/config')))->load('services.php');

        $definition = $container->getDefinition($id);

        self::assertSame($class, $definition->getClass());
        self::assertSame([], $definition->getTags());
        self::assertSame($id, (string) $container->getAlias($class));
    }
}
