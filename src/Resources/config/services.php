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
use ApiPlatform\Metadata\Resource\Factory\ResourceMetadataCollectionFactoryInterface;
use ApiPlatform\Metadata\Resource\Factory\ResourceNameCollectionFactoryInterface;
use ApiPlatform\State\SerializerContextBuilderInterface;
use ApiPlatform\Symfony\EventListener\EventPriorities;
use ApiPlatform\Symfony\Security\State\AccessCheckerProvider;
use Cwa\ApiBundle\Action\Health\HealthAction;
use Cwa\ApiBundle\Action\Health\LivenessAction;
use Cwa\ApiBundle\Action\Uploadable\DownloadAction;
use Cwa\ApiBundle\Action\Uploadable\UploadAction;
use Cwa\ApiBundle\Action\User\EmailAddressConfirmAction;
use Cwa\ApiBundle\Action\User\PasswordRequestAction;
use Cwa\ApiBundle\Action\User\ResendVerifyEmailAddressAction;
use Cwa\ApiBundle\Action\User\ResendVerifyNewEmailAddressAction;
use Cwa\ApiBundle\Action\User\VerifyEmailAddressAction;
use Cwa\ApiBundle\ApiPlatform\Api\IriConverter;
use Cwa\ApiBundle\ApiPlatform\Api\MercureIriConverter;
use Cwa\ApiBundle\ApiPlatform\Metadata\Property\ComponentPropertyMetadataFactory;
use Cwa\ApiBundle\ApiPlatform\Metadata\Property\ImagineFiltersPropertyMetadataFactory;
use Cwa\ApiBundle\ApiPlatform\Metadata\Resource\ComponentResourceMetadataFactory;
use Cwa\ApiBundle\ApiPlatform\Metadata\Resource\ContentWriteSecurityResourceMetadataCollectionFactory;
use Cwa\ApiBundle\ApiPlatform\Metadata\Resource\EnabledComponentsResourceNameCollectionFactory;
use Cwa\ApiBundle\ApiPlatform\Metadata\Resource\RoutingPrefixResourceMetadataCollectionFactory;
use Cwa\ApiBundle\ApiPlatform\Metadata\Resource\UploadableResourceMetadataCollectionFactory;
use Cwa\ApiBundle\ApiPlatform\Metadata\Resource\UserResourceMetadataCollectionFactory;
use Cwa\ApiBundle\ApiPlatform\Serializer\VersionedDocumentationNormalizer;
use Cwa\ApiBundle\AttributeReader\AttributeReader;
use Cwa\ApiBundle\AttributeReader\ExplicitAllowOnlyAttributeReader;
use Cwa\ApiBundle\AttributeReader\PublishableAttributeReader;
use Cwa\ApiBundle\AttributeReader\RoutePrefixAttributeReader;
use Cwa\ApiBundle\AttributeReader\TimestampedAttributeReader;
use Cwa\ApiBundle\AttributeReader\UploadableAttributeReader;
use Cwa\ApiBundle\Command\DeleteStoredFilesCommand;
use Cwa\ApiBundle\Command\FormCachePurgeCommand;
use Cwa\ApiBundle\Command\GenerateFixturesCommand;
use Cwa\ApiBundle\Command\PrefixPageUiComponentsCommand;
use Cwa\ApiBundle\Command\PruneFixtureAssetsCommand;
use Cwa\ApiBundle\Command\RefreshTokensExpireCommand;
use Cwa\ApiBundle\Command\UserCreateCommand;
use Cwa\ApiBundle\DataCollector\CwaCollectorData;
use Cwa\ApiBundle\DataCollector\CwaDataCollector;
use Cwa\ApiBundle\DataProcessor\StateProcessor\AccountChangeStepUpStateProcessor;
use Cwa\ApiBundle\DataProcessor\StateProcessor\CollectionSerializeStateProcessor;
use Cwa\ApiBundle\DataProcessor\StateProcessor\ComponentGroupOrderStateProcessor;
use Cwa\ApiBundle\DataProcessor\StateProcessor\ComponentMoveStateProcessor;
use Cwa\ApiBundle\DataProcessor\StateProcessor\ComponentPositionPlacementStateProcessor;
use Cwa\ApiBundle\DataProcessor\StateProcessor\ComponentPositionRemovalStateProcessor;
use Cwa\ApiBundle\DataProcessor\StateProcessor\DeletedResourceStateProcessor;
use Cwa\ApiBundle\DataProcessor\StateProcessor\DraftWriteStateProcessor;
use Cwa\ApiBundle\DataProcessor\StateProcessor\FormSerializeStateProcessor;
use Cwa\ApiBundle\DataProcessor\StateProcessor\LastSuperAdminStateProcessor;
use Cwa\ApiBundle\DataProcessor\StateProcessor\PublishableWriteStateProcessor;
use Cwa\ApiBundle\DataProcessor\StateProcessor\ResourceVersionConflictStateProcessor;
use Cwa\ApiBundle\DataProcessor\StateProcessor\RoutableMoveStateProcessor;
use Cwa\ApiBundle\DataProcessor\StateProcessor\RouteRedirectStateProcessor;
use Cwa\ApiBundle\DataProcessor\StateProcessor\UploadableWriteStateProcessor;
use Cwa\ApiBundle\DataProcessor\StateProcessor\UserNotificationStateProcessor;
use Cwa\ApiBundle\DataProcessor\StateProcessor\UserPasswordStateProcessor;
use Cwa\ApiBundle\DataProvider\PageDataProvider;
use Cwa\ApiBundle\DataProvider\StateProvider\BundleVersionStateProvider;
use Cwa\ApiBundle\DataProvider\StateProvider\ComponentGroupOrderStateProvider;
use Cwa\ApiBundle\DataProvider\StateProvider\ComponentGroupStateProvider;
use Cwa\ApiBundle\DataProvider\StateProvider\ComponentUsageStateProvider;
use Cwa\ApiBundle\DataProvider\StateProvider\DenyAccessStateProvider;
use Cwa\ApiBundle\DataProvider\StateProvider\DownloadStateProvider;
use Cwa\ApiBundle\DataProvider\StateProvider\FormStateProvider;
use Cwa\ApiBundle\DataProvider\StateProvider\LayoutStateProvider;
use Cwa\ApiBundle\DataProvider\StateProvider\ManifestTreeStateProvider;
use Cwa\ApiBundle\DataProvider\StateProvider\PageDataMetadataStateProvider;
use Cwa\ApiBundle\DataProvider\StateProvider\PublishableDeserializeStateProvider;
use Cwa\ApiBundle\DataProvider\StateProvider\PublishableReadStateProvider;
use Cwa\ApiBundle\DataProvider\StateProvider\PublishPermissionStateProvider;
use Cwa\ApiBundle\DataProvider\StateProvider\QueryStringStateProvider;
use Cwa\ApiBundle\DataProvider\StateProvider\ResourceManifestStateProvider;
use Cwa\ApiBundle\DataProvider\StateProvider\ResourceVersionStateProvider;
use Cwa\ApiBundle\DataProvider\StateProvider\RouteChildrenStateProvider;
use Cwa\ApiBundle\DataProvider\StateProvider\RouteStateProvider;
use Cwa\ApiBundle\DataProvider\StateProvider\TemplatePageDataCountStateProvider;
use Cwa\ApiBundle\DataProvider\StateProvider\UploadStateProvider;
use Cwa\ApiBundle\DataProvider\StateProvider\UserStateProvider;
use Cwa\ApiBundle\DependencyInjection\CompilerPass\AccessTokenRefreshCompilerPass;
use Cwa\ApiBundle\DependencyInjection\CompilerPass\PublishableAwareHubCompilerPass;
use Cwa\ApiBundle\Doctrine\Extension\ORM\PublishableExtension;
use Cwa\ApiBundle\Doctrine\Extension\ORM\RoutableExtension;
use Cwa\ApiBundle\Doctrine\Extension\ORM\RouteExtension;
use Cwa\ApiBundle\Doctrine\Extension\ORM\TablePrefixExtension;
use Cwa\ApiBundle\Event\FormSuccessEvent;
use Cwa\ApiBundle\Event\ImagineRemoveEvent;
use Cwa\ApiBundle\Event\ImagineStoreEvent;
use Cwa\ApiBundle\Event\JWTRefreshedEvent;
use Cwa\ApiBundle\Event\ResourceChangedEvent;
use Cwa\ApiBundle\EventListener\Api\CacheHeadersEventListener;
use Cwa\ApiBundle\EventListener\Api\ComponentPositionEventListener;
use Cwa\ApiBundle\EventListener\Api\FormApiEventListener;
use Cwa\ApiBundle\EventListener\Api\PublishableEventListener;
use Cwa\ApiBundle\EventListener\Api\PublishPermissionExceptionListener;
use Cwa\ApiBundle\EventListener\Api\ResourceVersionResponseListener;
use Cwa\ApiBundle\EventListener\Api\UnpublishedRouteExceptionListener;
use Cwa\ApiBundle\EventListener\Console\ConsoleOutputListener;
use Cwa\ApiBundle\EventListener\Console\FixtureLoadListener;
use Cwa\ApiBundle\EventListener\Doctrine\DraftComponentReferenceListener;
use Cwa\ApiBundle\EventListener\Doctrine\MappedSuperclassDiscriminatorMapListener;
use Cwa\ApiBundle\EventListener\Doctrine\PropagateUpdatesListener;
use Cwa\ApiBundle\EventListener\Doctrine\PublishableListener;
use Cwa\ApiBundle\EventListener\Doctrine\SqlLiteForeignKeyEnabler;
use Cwa\ApiBundle\EventListener\Doctrine\TimestampedListener;
use Cwa\ApiBundle\EventListener\Doctrine\UploadableFileDeletionListener;
use Cwa\ApiBundle\EventListener\Doctrine\UploadableListener;
use Cwa\ApiBundle\EventListener\Doctrine\UserSessionExpiryListener;
use Cwa\ApiBundle\EventListener\Form\EntityPersistFormListener;
use Cwa\ApiBundle\EventListener\Form\User\ChangePasswordListener;
use Cwa\ApiBundle\EventListener\Form\User\NewEmailAddressListener;
use Cwa\ApiBundle\EventListener\Form\User\PasswordUpdateListener;
use Cwa\ApiBundle\EventListener\Form\User\UserRegisterListener;
use Cwa\ApiBundle\EventListener\Http\SecurityHeadersListener;
use Cwa\ApiBundle\EventListener\Imagine\ImagineEventListener;
use Cwa\ApiBundle\EventListener\Jwt\JWTClearTokenListener;
use Cwa\ApiBundle\EventListener\Jwt\JWTEventListener;
use Cwa\ApiBundle\EventListener\Mailer\MessageEventListener;
use Cwa\ApiBundle\EventListener\ResourceChangedEventListener;
use Cwa\ApiBundle\Factory\Form\FormViewFactory;
use Cwa\ApiBundle\Factory\Uploadable\ApiUrlGenerator;
use Cwa\ApiBundle\Factory\Uploadable\MediaObjectFactory;
use Cwa\ApiBundle\Factory\Uploadable\PublicUrlGenerator;
use Cwa\ApiBundle\Factory\Uploadable\TemporaryUrlGenerator;
use Cwa\ApiBundle\Factory\Uploadable\UploadableUrlGeneratorInterface;
use Cwa\ApiBundle\Factory\User\Mailer\AbstractUserEmailFactory;
use Cwa\ApiBundle\Factory\User\Mailer\ChangeEmailConfirmationEmailFactory;
use Cwa\ApiBundle\Factory\User\Mailer\ChangeEmailNoticeEmailFactory;
use Cwa\ApiBundle\Factory\User\Mailer\PasswordChangedEmailFactory;
use Cwa\ApiBundle\Factory\User\Mailer\PasswordResetEmailFactory;
use Cwa\ApiBundle\Factory\User\Mailer\SsoAccountLinkedEmailFactory;
use Cwa\ApiBundle\Factory\User\Mailer\SsoAccountUnlinkedEmailFactory;
use Cwa\ApiBundle\Factory\User\Mailer\TwoFactorBlockedEmailFactory;
use Cwa\ApiBundle\Factory\User\Mailer\TwoFactorResetEmailFactory;
use Cwa\ApiBundle\Factory\User\Mailer\UserEnabledEmailFactory;
use Cwa\ApiBundle\Factory\User\Mailer\UsernameChangedEmailFactory;
use Cwa\ApiBundle\Factory\User\Mailer\VerifyEmailFactory;
use Cwa\ApiBundle\Factory\User\Mailer\WelcomeEmailFactory;
use Cwa\ApiBundle\Factory\User\UserFactory;
use Cwa\ApiBundle\Fixture\Asset\FixtureAssetLoader;
use Cwa\ApiBundle\Fixture\Asset\FixtureAssetStoreFactory;
use Cwa\ApiBundle\Fixture\CwaFixtureBuilder;
use Cwa\ApiBundle\Fixture\Generator\ScaffoldGenerator;
use Cwa\ApiBundle\Fixture\Placeholder\HtmlContentPlaceholder;
use Cwa\ApiBundle\Flysystem\FilesystemFactory;
use Cwa\ApiBundle\Flysystem\FilesystemProvider;
use Cwa\ApiBundle\Form\Type\User\ChangePasswordType;
use Cwa\ApiBundle\Form\Type\User\NewEmailAddressType;
use Cwa\ApiBundle\Form\Type\User\PasswordUpdateType;
use Cwa\ApiBundle\Form\Type\User\UserLoginType;
use Cwa\ApiBundle\Form\Type\User\UserRegisterType;
use Cwa\ApiBundle\Helper\ApiResourceRouteFinder;
use Cwa\ApiBundle\Helper\Collection\CollectionPopulator;
use Cwa\ApiBundle\Helper\Collection\CollectionQueryParameters;
use Cwa\ApiBundle\Helper\Collection\GetCollectionOperationFinder;
use Cwa\ApiBundle\Helper\ComponentMove\ComponentMoveAccessChecker;
use Cwa\ApiBundle\Helper\ComponentMove\ComponentMover;
use Cwa\ApiBundle\Helper\ComponentMove\ComponentMoveRequestResolver;
use Cwa\ApiBundle\Helper\ComponentPosition\ComponentCycleDetector;
use Cwa\ApiBundle\Helper\ComponentPosition\ComponentPositionIriResolver;
use Cwa\ApiBundle\Helper\ComponentPosition\ComponentPositionOrderer;
use Cwa\ApiBundle\Helper\ComponentPosition\ComponentPositionPlacer;
use Cwa\ApiBundle\Helper\ComponentPosition\ListedComponentPositions;
use Cwa\ApiBundle\Helper\ComponentUsage\ComponentPlacements;
use Cwa\ApiBundle\Helper\ComponentUsage\ComponentRelations;
use Cwa\ApiBundle\Helper\ComponentUsage\ComponentUsageLocator;
use Cwa\ApiBundle\Helper\Form\FormCachePurger;
use Cwa\ApiBundle\Helper\Form\FormSubmitHelper;
use Cwa\ApiBundle\Helper\Link\LinkHolders;
use Cwa\ApiBundle\Helper\OrphanedResourceHelper;
use Cwa\ApiBundle\Helper\Page\ManifestTreeLoader;
use Cwa\ApiBundle\Helper\Page\PageUiComponentPrefixer;
use Cwa\ApiBundle\Helper\Page\TemplatePageDataCounter;
use Cwa\ApiBundle\Helper\Publishable\DraftWriteGuard;
use Cwa\ApiBundle\Helper\Publishable\PublishableDraftMerger;
use Cwa\ApiBundle\Helper\Publishable\PublishableStatusChecker;
use Cwa\ApiBundle\Helper\RefererUrlResolver;
use Cwa\ApiBundle\Helper\RichText\RichTextCleaner;
use Cwa\ApiBundle\Helper\Route\RouteAncestorGateResolver;
use Cwa\ApiBundle\Helper\Route\RouteCascadePlanner;
use Cwa\ApiBundle\Helper\Route\RouteGenerator;
use Cwa\ApiBundle\Helper\Route\RouteGeneratorInterface;
use Cwa\ApiBundle\Helper\Route\RouteLiveResolver;
use Cwa\ApiBundle\Helper\Route\RouteMovePlanner;
use Cwa\ApiBundle\Helper\Route\RoutePrefixResolver;
use Cwa\ApiBundle\Helper\Route\RouteReachabilityResolver;
use Cwa\ApiBundle\Helper\SubRequest\AccessControlledKernel;
use Cwa\ApiBundle\Helper\SubRequest\SubRequestKernel;
use Cwa\ApiBundle\Helper\Timestamped\TimestampedDataPersister;
use Cwa\ApiBundle\Helper\TwoFactor\AccountChangeFactor;
use Cwa\ApiBundle\Helper\TwoFactor\TwoFactorProof;
use Cwa\ApiBundle\Helper\Uploadable\FileInfoCacheManager;
use Cwa\ApiBundle\Helper\Uploadable\UploadableCacheControl;
use Cwa\ApiBundle\Helper\Uploadable\UploadableFileManager;
use Cwa\ApiBundle\Helper\Uploadable\UploadLimits;
use Cwa\ApiBundle\Helper\User\ActiveSuperAdmins;
use Cwa\ApiBundle\Helper\User\CurrentUserMatcher;
use Cwa\ApiBundle\Helper\User\EmailAddressManager;
use Cwa\ApiBundle\Helper\User\UserDataProcessor;
use Cwa\ApiBundle\Helper\User\UserMailer;
use Cwa\ApiBundle\Helper\User\UserWriteNotifier;
use Cwa\ApiBundle\HttpCache\ResponseExpiry;
use Cwa\ApiBundle\Imagine\FlysystemDataLoader;
use Cwa\ApiBundle\Imagine\PhpMemoryLimit;
use Cwa\ApiBundle\Mercure\MercureAuthorization;
use Cwa\ApiBundle\Mercure\PublishableAwareHub;
use Cwa\ApiBundle\Metadata\Factory\CachedPageDataMetadataFactory;
use Cwa\ApiBundle\Metadata\Factory\ComponentUsageMetadataFactory;
use Cwa\ApiBundle\Metadata\Factory\PageDataMetadataFactory;
use Cwa\ApiBundle\Metadata\Factory\PageDataMetadataFactoryInterface;
use Cwa\ApiBundle\Metadata\Provider\PageDataMetadataProvider;
use Cwa\ApiBundle\RamseyUuid\UuidUriVariableTransformer\UuidUriVariableTransformer;
use Cwa\ApiBundle\RefreshToken\Storage\DoctrineRefreshTokenStorage;
use Cwa\ApiBundle\Repository\Core\AbstractPageDataRepository;
use Cwa\ApiBundle\Repository\Core\CollaborationStateRepository;
use Cwa\ApiBundle\Repository\Core\ComponentGroupRepository;
use Cwa\ApiBundle\Repository\Core\ComponentPositionRepository;
use Cwa\ApiBundle\Repository\Core\FileInfoRepository;
use Cwa\ApiBundle\Repository\Core\LayoutRepository;
use Cwa\ApiBundle\Repository\Core\PageRepository;
use Cwa\ApiBundle\Repository\Core\RouteRepository;
use Cwa\ApiBundle\Repository\Core\SiteConfigParameterRepository;
use Cwa\ApiBundle\Repository\Security\AttemptCountRepository;
use Cwa\ApiBundle\Repository\User\UserRepository;
use Cwa\ApiBundle\Repository\User\UserRepositoryInterface;
use Cwa\ApiBundle\Security\AccessTokenRefreshChecker;
use Cwa\ApiBundle\Security\AttemptCounter;
use Cwa\ApiBundle\Security\AttemptLimiter;
use Cwa\ApiBundle\Security\ClientIpAddressResolver;
use Cwa\ApiBundle\Security\EventListener\AccessDeniedListener;
use Cwa\ApiBundle\Security\EventListener\LogoutListener;
use Cwa\ApiBundle\Security\ItemReadAccess;
use Cwa\ApiBundle\Security\JWTManager;
use Cwa\ApiBundle\Security\UserChecker;
use Cwa\ApiBundle\Security\Voter\ComponentVoter;
use Cwa\ApiBundle\Security\Voter\ResourceManifestVoter;
use Cwa\ApiBundle\Security\Voter\RoutableVoter;
use Cwa\ApiBundle\Security\Voter\RouteVoter;
use Cwa\ApiBundle\Security\Voter\SiteConfigParameterVoter;
use Cwa\ApiBundle\Security\Voter\UserManagementVoter;
use Cwa\ApiBundle\Serializer\ContextBuilder\ComponentPositionContextBuilder;
use Cwa\ApiBundle\Serializer\ContextBuilder\CwaResourceContextBuilder;
use Cwa\ApiBundle\Serializer\ContextBuilder\PublishableContextBuilder;
use Cwa\ApiBundle\Serializer\ContextBuilder\TimestampedContextBuilder;
use Cwa\ApiBundle\Serializer\ContextBuilder\UploadableContextBuilder;
use Cwa\ApiBundle\Serializer\ContextBuilder\UserContextBuilder;
use Cwa\ApiBundle\Serializer\MappingLoader\CwaResourceLoader;
use Cwa\ApiBundle\Serializer\MappingLoader\PublishableLoader;
use Cwa\ApiBundle\Serializer\MappingLoader\TimestampedLoader;
use Cwa\ApiBundle\Serializer\MappingLoader\UploadableLoader;
use Cwa\ApiBundle\Serializer\Normalizer\PublishableNormalizer;
use Cwa\ApiBundle\Serializer\ResourceMetadata\ResourceMetadataProvider;
use Cwa\ApiBundle\Serializer\SerializeFormatResolver;
use Cwa\ApiBundle\Validator\Constraints\AccountChangeStepUpValidator;
use Cwa\ApiBundle\Validator\Constraints\AcyclicComponentGroupOwnersValidator;
use Cwa\ApiBundle\Validator\Constraints\AddedComponentPositionsValidator;
use Cwa\ApiBundle\Validator\Constraints\AllowedComponentUiValidator;
use Cwa\ApiBundle\Validator\Constraints\AssignableRolesValidator;
use Cwa\ApiBundle\Validator\Constraints\ComponentPositionValidator;
use Cwa\ApiBundle\Validator\Constraints\ComponentUiAllowedInGroupsValidator;
use Cwa\ApiBundle\Validator\Constraints\FormTypeClassValidator;
use Cwa\ApiBundle\Validator\Constraints\NewEmailAddressRequiresPasswordValidator;
use Cwa\ApiBundle\Validator\Constraints\NewEmailAddressValidator;
use Cwa\ApiBundle\Validator\Constraints\RequiresUploadedFileValidator;
use Cwa\ApiBundle\Validator\Constraints\ResourceIriValidator;
use Cwa\ApiBundle\Validator\Constraints\RoutePathCharactersValidator;
use Cwa\ApiBundle\Validator\Constraints\RoutePathStartValidator;
use Cwa\ApiBundle\Validator\Constraints\UniqueUserIdentifiersValidator;
use Cwa\ApiBundle\Validator\Constraints\UploadedFileValidator;
use Cwa\ApiBundle\Validator\Constraints\UploadedImageValidator;
use Cwa\ApiBundle\Validator\Constraints\UserPasswordValidator;
use Cwa\ApiBundle\Validator\MappingLoader\TimestampedLoader as TimestampedValidatorMappingLoader;
use Cwa\ApiBundle\Validator\MappingLoader\UploadableLoader as UploadableValidatorMappingLoader;
use Cwa\ApiBundle\Validator\PublishableValidator;
use Cwa\ApiBundle\Validator\TimestampedValidator;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Events as DoctrineEvents;
use Doctrine\Persistence\ManagerRegistry;
use Lexik\Bundle\JWTAuthenticationBundle\Events;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\Console\ConsoleEvents;
use Symfony\Component\DependencyInjection\Argument\TaggedIteratorArgument;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\UrlHelper;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Mailer\Event\MessageEvent;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mercure\Authorization;
use Symfony\Component\Mercure\HubRegistry;
use Symfony\Component\PasswordHasher\Hasher\PasswordHasherFactoryInterface;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\Routing\RouterInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Symfony\Component\Security\Core\Role\RoleHierarchyInterface;
use Symfony\Component\Security\Http\Event\LogoutEvent;
use Symfony\Component\Serializer\Normalizer\NormalizerInterface;
use Symfony\Component\Serializer\SerializerInterface;
use Symfony\Component\Validator\Validator\ValidatorInterface;

use function Symfony\Component\DependencyInjection\Loader\Configurator\abstract_arg;
use function Symfony\Component\DependencyInjection\Loader\Configurator\service_locator;
use function Symfony\Component\DependencyInjection\Loader\Configurator\tagged_locator;

/*
 * @author Daniel West <daniel@silverback.is>
 */
return static function (ContainerConfigurator $configurator) {
    $services = $configurator->services();

    $services
        ->set('silverback.doctrine.repository.page_data')
        ->class(AbstractPageDataRepository::class)
        ->args(
            [
                new Reference(ManagerRegistry::class),
            ]
        )
        ->tag('doctrine.repository_service');

    $services
        ->set(AbstractUserEmailFactory::class)
        ->abstract()
        ->args(
            [
                '$container' => service_locator([
                    'twig' => new Reference('twig'),
                    RequestStack::class => new Reference('request_stack'),
                    RefererUrlResolver::class => new Reference(RefererUrlResolver::class),
                ]),
                '$eventDispatcher' => new Reference(EventDispatcherInterface::class),
            ]
        );

    $services
        ->set(AttributeReader::class)
        ->abstract()
        ->args(
            [
                new Reference('doctrine'),
            ]
        );

    $services
        ->set('silverback.api_components.utility.api_resource_route_finder')
        ->class(ApiResourceRouteFinder::class)
        ->args(
            [
                new Reference('api_platform.router'),
            ]
        );
    $services->alias(ApiResourceRouteFinder::class, 'silverback.api_components.utility.api_resource_route_finder');

    $services
        ->set('silverback.api_components.factory.user.mailer.change_email_confirmation_email')
        ->class(ChangeEmailConfirmationEmailFactory::class)
        ->parent(AbstractUserEmailFactory::class)
        ->tag('kernel.reset', ['method' => 'reset']);
    $services->alias(ChangeEmailConfirmationEmailFactory::class, 'silverback.api_components.factory.user.mailer.change_email_confirmation_email');

    $services
        ->set('silverback.api_components.factory.user.mailer.change_email_notice_email')
        ->class(ChangeEmailNoticeEmailFactory::class)
        ->parent(AbstractUserEmailFactory::class)
        ->tag('kernel.reset', ['method' => 'reset']);
    $services->alias(ChangeEmailNoticeEmailFactory::class, 'silverback.api_components.factory.user.mailer.change_email_notice_email');

    $services
        ->set('silverback.api_components.factory.user.mailer.two_factor_reset_email')
        ->class(TwoFactorResetEmailFactory::class)
        ->parent(AbstractUserEmailFactory::class)
        ->tag('kernel.reset', ['method' => 'reset']);
    $services->alias(TwoFactorResetEmailFactory::class, 'silverback.api_components.factory.user.mailer.two_factor_reset_email');

    $services
        ->set('silverback.api_components.factory.user.mailer.two_factor_blocked_email')
        ->class(TwoFactorBlockedEmailFactory::class)
        ->parent(AbstractUserEmailFactory::class)
        ->tag('kernel.reset', ['method' => 'reset']);
    $services->alias(TwoFactorBlockedEmailFactory::class, 'silverback.api_components.factory.user.mailer.two_factor_blocked_email');

    $services
        ->set('silverback.api_components.factory.user.mailer.sso_linked_email')
        ->class(SsoAccountLinkedEmailFactory::class)
        ->parent(AbstractUserEmailFactory::class)
        ->tag('kernel.reset', ['method' => 'reset']);
    $services->alias(SsoAccountLinkedEmailFactory::class, 'silverback.api_components.factory.user.mailer.sso_linked_email');

    $services
        ->set('silverback.api_components.factory.user.mailer.sso_unlinked_email')
        ->class(SsoAccountUnlinkedEmailFactory::class)
        ->parent(AbstractUserEmailFactory::class)
        ->tag('kernel.reset', ['method' => 'reset']);
    $services->alias(SsoAccountUnlinkedEmailFactory::class, 'silverback.api_components.factory.user.mailer.sso_unlinked_email');

    $services
        ->set('silverback.api_components.form.change_password_type')
        ->class(ChangePasswordType::class)
        ->args(
            [
                new Reference(Security::class),
                new Reference('silverback.repository.user'),
                '',
            ]
        )
        ->tag('form.type');
    $services->alias(ChangePasswordType::class, 'silverback.api_components.form.change_password_type');

    $services
        ->set('silverback.api_components.serializer.context_builder.cwa_resource')
        ->class(CwaResourceContextBuilder::class)
        ->decorate('api_platform.serializer.context_builder')
        ->args(
            [
                new Reference('silverback.api_components.serializer.context_builder.cwa_resource.inner'),
                new Reference(RoleHierarchyInterface::class),
                new Reference(Security::class),
            ]
        )
        ->autoconfigure(false);
    $services->alias(CwaResourceContextBuilder::class, 'silverback.api_components.serializer.context_builder.cwa_resource');

    $services
        ->set('silverback.api_components.serializer.context_builder.component_position')
        ->class(ComponentPositionContextBuilder::class)
        ->decorate('api_platform.serializer.context_builder')
        ->args(
            [
                new Reference('silverback.api_components.serializer.context_builder.component_position.inner'),
                new Reference(RoleHierarchyInterface::class),
                new Reference(Security::class),
                new Reference(PublishableStatusChecker::class),
            ]
        )
        ->autoconfigure(false);
    $services->alias(ComponentPositionContextBuilder::class, 'silverback.api_components.serializer.context_builder.component_position');

    $services
        ->set('silverback.api_components.serializer.mapping_loader.cwa_resource')
        ->class(CwaResourceLoader::class);
    $services->alias(CwaResourceLoader::class, 'silverback.api_components.serializer.mapping_loader.cwa_resource');

    $services
        ->set('silverback.api_components.event_listener.form.change_password')
        ->class(ChangePasswordListener::class)
        ->parent(EntityPersistFormListener::class)
        ->tag('kernel.event_listener', ['event' => FormSuccessEvent::class]);
    $services->alias(ChangePasswordListener::class, 'silverback.api_components.event_listener.form.change_password');

    $services
        ->set('silverback.api_components.helper.collection.populator')
        ->class(CollectionPopulator::class)
        ->autoconfigure(false)
        ->args(
            [
                new Reference(ApiResourceRouteFinder::class),
                new Definition(AccessCheckerProvider::class, [
                    new Reference('api_platform.state_provider'),
                    new Reference('api_platform.security.resource_access_checker'),
                ]),
                new Reference(RequestStack::class),
                new Reference(SerializerContextBuilderInterface::class),
                new Reference(NormalizerInterface::class),
                new Reference(SerializeFormatResolver::class),
                new Reference(GetCollectionOperationFinder::class),
                new Reference('api_platform.state_provider.parameter'),
            ]
        );
    $services->alias(CollectionPopulator::class, 'silverback.api_components.helper.collection.populator');

    $services
        ->set('silverback.api_components.helper.collection.get_collection_operation_finder')
        ->class(GetCollectionOperationFinder::class)
        ->autoconfigure(false)
        ->args([new Reference('api_platform.metadata.resource.metadata_collection_factory')]);
    $services->alias(GetCollectionOperationFinder::class, 'silverback.api_components.helper.collection.get_collection_operation_finder');

    $services
        ->set('silverback.api_components.helper.collection.query_parameters')
        ->class(CollectionQueryParameters::class)
        ->autoconfigure(false)
        ->args([
            new Reference(ApiResourceRouteFinder::class),
            new Reference(GetCollectionOperationFinder::class),
            new Reference('api_platform.filter_locator'),
            new Reference('api_platform.pagination'),
            new Reference(RequestStack::class),
        ]);
    $services->alias(CollectionQueryParameters::class, 'silverback.api_components.helper.collection.query_parameters');

    $services
        ->set('silverback.api_components.api_platform.state_processor.collection_serialize')
        ->class(CollectionSerializeStateProcessor::class)
        ->decorate('api_platform.state_processor.serialize', null, 20)
        ->args(
            [
                new Reference('silverback.api_components.api_platform.state_processor.collection_serialize.inner'),
                new Reference(CollectionPopulator::class),
            ]
        );
    $services->alias(CollectionSerializeStateProcessor::class, 'silverback.api_components.api_platform.state_processor.collection_serialize');

    $services
        ->set('silverback.api_components.helper.rich_text_cleaner')
        ->class(RichTextCleaner::class)
        ->autoconfigure(false);
    $services->alias(RichTextCleaner::class, 'silverback.api_components.helper.rich_text_cleaner');

    $services
        ->set('silverback.api_components.helper.component_position_orderer')
        ->class(ComponentPositionOrderer::class);
    $services->alias(ComponentPositionOrderer::class, 'silverback.api_components.helper.component_position_orderer');

    $services
        ->set('silverback.api_components.helper.component_cycle_detector')
        ->class(ComponentCycleDetector::class)
        ->args([
            new Reference(ManagerRegistry::class),
            new Reference(PublishableAttributeReader::class),
        ]);
    $services->alias(ComponentCycleDetector::class, 'silverback.api_components.helper.component_cycle_detector');

    $services
        ->set('silverback.api_components.helper.component_position_iri_resolver')
        ->class(ComponentPositionIriResolver::class)
        ->args([new Reference(IriConverterInterface::class)]);
    $services->alias(ComponentPositionIriResolver::class, 'silverback.api_components.helper.component_position_iri_resolver');

    $services
        ->set(ComponentGroupOrderStateProvider::class)
        ->args([
            new Reference('silverback.doctrine.repository.component_group'),
            new Reference('silverback.api_components.helper.listed_component_positions'),
            new Reference('silverback.api_components.helper.component_position_orderer'),
            new Reference(IriConverterInterface::class),
        ])
        ->autoconfigure(false)
        ->tag('api_platform.state_provider');
    $services->alias('silverback.api_components.api_platform.state_provider.component_group_order', ComponentGroupOrderStateProvider::class);

    $services
        ->set(ComponentGroupOrderStateProcessor::class)
        ->args([
            new Reference('silverback.doctrine.repository.component_group'),
            new Reference('silverback.api_components.helper.component_position_orderer'),
            new Reference('silverback.api_components.helper.component_position_iri_resolver'),
            new Reference(ComponentGroupOrderStateProvider::class),
            new Reference(ManagerRegistry::class),
        ])
        ->autoconfigure(false)
        ->tag('api_platform.state_processor');
    $services->alias('silverback.api_components.api_platform.state_processor.component_group_order', ComponentGroupOrderStateProcessor::class);

    $services
        ->set('silverback.api_components.helper.component_position_placer')
        ->class(ComponentPositionPlacer::class)
        ->args([
            new Reference('silverback.api_components.helper.component_position_orderer'),
            new Reference('silverback.api_components.helper.component_position_iri_resolver'),
        ]);
    $services->alias(ComponentPositionPlacer::class, 'silverback.api_components.helper.component_position_placer');

    $services
        ->set('silverback.api_components.helper.component_move_request_resolver')
        ->class(ComponentMoveRequestResolver::class)
        ->args([new Reference(IriConverterInterface::class)]);
    $services->alias(ComponentMoveRequestResolver::class, 'silverback.api_components.helper.component_move_request_resolver');

    $services
        ->set('silverback.api_components.helper.component_move_access_checker')
        ->class(ComponentMoveAccessChecker::class)
        ->args([
            new Reference('api_platform.metadata.resource.metadata_collection_factory'),
            new Reference('api_platform.security.resource_access_checker'),
            new Reference(ItemReadAccess::class),
        ]);
    $services->alias(ComponentMoveAccessChecker::class, 'silverback.api_components.helper.component_move_access_checker');

    $services
        ->set('silverback.api_components.helper.component_mover')
        ->class(ComponentMover::class)
        ->args([
            new Reference(ManagerRegistry::class),
            new Reference(PageDataMetadataFactoryInterface::class),
            new Reference('silverback.api_components.helper.component_cycle_detector'),
            new Reference('silverback.api_components.helper.component_position_placer'),
            new Reference('silverback.api_components.helper.component_move_access_checker'),
            new Reference(ValidatorInterface::class),
            new Reference('silverback.helper.timestamped_data_persister'),
        ]);
    $services->alias(ComponentMover::class, 'silverback.api_components.helper.component_mover');

    $services
        ->set(ComponentMoveStateProcessor::class)
        ->args([
            new Reference('silverback.api_components.helper.component_move_request_resolver'),
            new Reference('silverback.api_components.helper.component_mover'),
            new Reference(IriConverterInterface::class),
        ])
        ->autoconfigure(false)
        ->tag('api_platform.state_processor');
    $services->alias('silverback.api_components.api_platform.state_processor.component_move', ComponentMoveStateProcessor::class);

    $services
        ->set('silverback.api_components.validator.component_position')
        ->class(ComponentPositionValidator::class)
        ->args([
            new Reference(IriConverterInterface::class),
            new Reference('silverback.metadata_provider.page_data'),
            new Reference(ExplicitAllowOnlyAttributeReader::class),
            new Reference('silverback.api_components.helper.listed_component_positions'),
            new Reference('silverback.api_components.helper.component_position_iri_resolver'),
            new Reference('silverback.api_components.helper.component_cycle_detector'),
            new Reference(ManagerRegistry::class),
        ])
        ->tag('validator.constraint_validator');
    $services->alias(ComponentPositionValidator::class, 'silverback.api_components.validator.component_position');

    $services
        ->set('silverback.api_components.helper.listed_component_positions')
        ->class(ListedComponentPositions::class)
        ->args([new Reference(IriConverterInterface::class)]);
    $services->alias(ListedComponentPositions::class, 'silverback.api_components.helper.listed_component_positions');

    $services
        ->set('silverback.api_components.validator.acyclic_component_group_owners')
        ->class(AcyclicComponentGroupOwnersValidator::class)
        ->args([new Reference('silverback.api_components.helper.component_cycle_detector')])
        ->tag('validator.constraint_validator');
    $services->alias(AcyclicComponentGroupOwnersValidator::class, 'silverback.api_components.validator.acyclic_component_group_owners');

    $services
        ->set('silverback.api_components.validator.added_component_positions')
        ->class(AddedComponentPositionsValidator::class)
        ->tag('validator.constraint_validator');
    $services->alias(AddedComponentPositionsValidator::class, 'silverback.api_components.validator.added_component_positions');

    $services
        ->set('silverback.api_components.validator.allowed_component_ui')
        ->class(AllowedComponentUiValidator::class)
        ->args([
            new Reference(ResourceNameCollectionFactoryInterface::class),
            new Reference(IriConverterInterface::class),
        ])
        ->tag('validator.constraint_validator');
    $services->alias(AllowedComponentUiValidator::class, 'silverback.api_components.validator.allowed_component_ui');

    $services
        ->set('silverback.api_components.validator.component_ui_allowed_in_groups')
        ->class(ComponentUiAllowedInGroupsValidator::class)
        ->args([
            new Reference(ManagerRegistry::class),
            new Reference('silverback.doctrine.repository.component_group'),
            new Reference(PublishableAttributeReader::class),
            new Reference(IriConverterInterface::class),
        ])
        ->tag('validator.constraint_validator');
    $services->alias(ComponentUiAllowedInGroupsValidator::class, 'silverback.api_components.validator.component_ui_allowed_in_groups');

    $services
        ->set('silverback.api_components.api_platform.property_metadata_factory.component')
        ->class(ComponentPropertyMetadataFactory::class)
        ->decorate('api_platform.metadata.property.metadata_factory')
        ->args(
            [
                new Reference('silverback.api_components.api_platform.property_metadata_factory.component.inner'),
            ]
        );
    $services->alias(ComponentPropertyMetadataFactory::class, 'silverback.api_components.api_platform.property_metadata_factory.component');

    $services
        ->set('silverback.api_components.api_platform.state_provider.deny_access')
        ->class(DenyAccessStateProvider::class)
        ->decorate('api_platform.state_provider.read', null, -20)
        ->args(
            [
                new Reference('silverback.api_components.api_platform.state_provider.deny_access.inner'),
                new Reference(ItemReadAccess::class),
            ]
        );
    $services->alias(DenyAccessStateProvider::class, 'silverback.api_components.api_platform.state_provider.deny_access');

    $services
        ->set(DownloadAction::class)
        ->public()
        ->tag('controller.service_arguments');
    $services->alias('silverback.api_components.action.uploadable.download', DownloadAction::class)->public();

    $services
        ->set(HealthAction::class)
        ->public()
        ->autoconfigure(false)
        ->args([
            new Reference('doctrine.dbal.default_connection'),
            new Reference('logger', ContainerInterface::NULL_ON_INVALID_REFERENCE),
        ])
        ->tag('controller.service_arguments');
    $services->alias('silverback.api_components.action.health', HealthAction::class)->public();

    $services
        ->set(LivenessAction::class)
        ->public()
        ->autoconfigure(false)
        ->tag('controller.service_arguments');
    $services->alias('silverback.api_components.action.health_live', LivenessAction::class)->public();

    $services
        ->set('silverback.api_components.helper.user.email_address_manager')
        ->class(EmailAddressManager::class)
        ->args(
            [
                new Reference(EntityManagerInterface::class),
                new Reference('silverback.repository.user'),
                new Reference(PasswordHasherFactoryInterface::class),
                new Reference(UserDataProcessor::class),
                new Reference(UserWriteNotifier::class),
            ]
        );
    $services->alias(EmailAddressManager::class, 'silverback.api_components.helper.user.email_address_manager');

    $services
        ->set('silverback.api_components.helper.user.current_user_matcher')
        ->class(CurrentUserMatcher::class)
        ->args([new Reference(TokenStorageInterface::class)]);
    $services->alias(CurrentUserMatcher::class, 'silverback.api_components.helper.user.current_user_matcher');

    $services
        ->set(EmailAddressConfirmAction::class)
        ->public()
        ->args(
            [
                new Reference(EmailAddressManager::class),
            ]
        )
        ->tag('controller.service_arguments');
    $services->alias('silverback.api_components.action.user.email_address_confirm', EmailAddressConfirmAction::class)->public();

    $services
        ->set(EntityPersistFormListener::class)
        ->abstract()
        ->call(
            'init',
            [
                new Reference(ManagerRegistry::class),
                new Reference(TimestampedAttributeReader::class),
                new Reference('silverback.helper.timestamped_data_persister'),
                new Reference(UserWriteNotifier::class),
                new Reference(NormalizerInterface::class),
                new Reference(UserDataProcessor::class),
                new Reference(AccountChangeFactor::class),
            ]
        );

    $services
        ->set('silverback.api_components.helper.uploadable.file_info_cache_manager')
        ->class(FileInfoCacheManager::class)
        ->args(
            [
                new Reference(FileInfoRepository::class),
            ]
        );
    $services->alias(FileInfoCacheManager::class, 'silverback.api_components.helper.uploadable.file_info_cache_manager');

    $services
        ->set('silverback.api_components.helper.page.ui_component_prefixer')
        ->class(PageUiComponentPrefixer::class)
        ->args([new Reference(PageRepository::class)]);
    $services->alias(PageUiComponentPrefixer::class, 'silverback.api_components.helper.page.ui_component_prefixer');

    $services
        ->set('silverback.api_components.helper.page.manifest_tree_loader')
        ->class(ManifestTreeLoader::class)
        ->args([new Reference(ManagerRegistry::class), new Reference(PublishableAttributeReader::class)]);
    $services->alias(ManifestTreeLoader::class, 'silverback.api_components.helper.page.manifest_tree_loader');

    $services
        ->set('silverback.api_components.helper.page.template_page_data_counter')
        ->class(TemplatePageDataCounter::class)
        ->args([new Reference('silverback.doctrine.repository.page_data')])
        ->tag('kernel.reset', ['method' => 'reset']);
    $services->alias(TemplatePageDataCounter::class, 'silverback.api_components.helper.page.template_page_data_counter');

    $services
        ->set('silverback.api_components.api_platform.state_provider.template_page_data_count')
        ->class(TemplatePageDataCountStateProvider::class)
        ->decorate('api_platform.state_provider.read', null, -70)
        ->args(
            [
                new Reference('silverback.api_components.api_platform.state_provider.template_page_data_count.inner'),
                new Reference('silverback.api_components.helper.page.template_page_data_counter'),
                new Reference(PublishableStatusChecker::class),
            ]
        );
    $services->alias(TemplatePageDataCountStateProvider::class, 'silverback.api_components.api_platform.state_provider.template_page_data_count');

    $services
        ->set('silverback.api_components.api_platform.state_provider.manifest_tree')
        ->class(ManifestTreeStateProvider::class)
        ->decorate('api_platform.state_provider.read', null, -65)
        ->args(
            [
                new Reference('silverback.api_components.api_platform.state_provider.manifest_tree.inner'),
                new Reference(ManifestTreeLoader::class),
            ]
        );
    $services->alias(ManifestTreeStateProvider::class, 'silverback.api_components.api_platform.state_provider.manifest_tree');

    $services
        ->set('silverback.api_components.api_platform.state_provider.query_string')
        ->class(QueryStringStateProvider::class)
        ->decorate('api_platform.state_provider.read', null, -80)
        ->args([new Reference('silverback.api_components.api_platform.state_provider.query_string.inner')]);
    $services->alias(QueryStringStateProvider::class, 'silverback.api_components.api_platform.state_provider.query_string');

    $services
        ->set('silverback.api_components.api_platform.state_provider.publish_permission')
        ->class(PublishPermissionStateProvider::class)
        ->decorate('api_platform.state_provider.read', null, -15)
        ->args([new Reference('silverback.api_components.api_platform.state_provider.publish_permission.inner'), new Reference(PublishableStatusChecker::class)]);
    $services->alias(PublishPermissionStateProvider::class, 'silverback.api_components.api_platform.state_provider.publish_permission');

    $services
        ->set('silverback.api_components.command.prefix_page_ui_components')
        ->class(PrefixPageUiComponentsCommand::class)
        ->autoconfigure(false)
        ->args([new Reference(PageUiComponentPrefixer::class)])
        ->tag('console.command', ['command' => 'cwa:api:prefix-page-ui-components']);
    $services->alias(PrefixPageUiComponentsCommand::class, 'silverback.api_components.command.prefix_page_ui_components');

    $services->set('silverback.api_components.imagine.php_memory_limit')->class(PhpMemoryLimit::class);
    $services->alias(PhpMemoryLimit::class, 'silverback.api_components.imagine.php_memory_limit');

    $services
        ->set('silverback.api_components.repository.file_info')
        ->class(FileInfoRepository::class)
        ->args(
            [
                new Reference(ManagerRegistry::class),
            ]
        )
        ->tag('doctrine.repository_service');
    $services->alias(FileInfoRepository::class, 'silverback.api_components.repository.file_info');

    $services
        ->set('silverback.api_components.flysystem.filesystem_factory')
        ->class(FilesystemFactory::class)
        ->args([tagged_locator(FilesystemProvider::FILESYSTEM_ADAPTER_TAG, 'alias')]);
    $services->alias(FilesystemFactory::class, 'silverback.api_components.flysystem.filesystem_factory');

    $services
        ->set('silverback.api_components.flysystem.filesystem_provider')
        ->class(FilesystemProvider::class)
        ->args([tagged_locator(FilesystemProvider::FILESYSTEM_TAG, 'alias')]);
    $services->alias(FilesystemProvider::class, 'silverback.api_components.flysystem.filesystem_provider');

    $services
        ->set('silverback.api_components.imagine.flysystem_data_loader')
        ->class(FlysystemDataLoader::class)
        ->args(
            [
                new Reference(FilesystemProvider::class),
            ]
        )
        ->tag('liip_imagine.binary.loader', ['loader' => 'silverback.api_components.liip_imagine.binary.loader']);
    $services->alias(FlysystemDataLoader::class, 'silverback.api_components.imagine.flysystem_data_loader');

    $services
        ->set('silverback.api_components.command.form_cache_purge')
        ->class(FormCachePurgeCommand::class)
        ->tag('console.command')
        ->args(
            [
                new Reference(FormCachePurger::class),
                new Reference(EventDispatcherInterface::class),
            ]
        );
    $services->alias(FormCachePurgeCommand::class, 'silverback.api_components.command.form_cache_purge');

    $services
        ->set('silverback.api_components.helper.form.form_cache_purger')
        ->class(FormCachePurger::class)
        ->args(
            [
                new Reference(EntityManagerInterface::class),
                new Reference(EventDispatcherInterface::class),
            ]
        );
    $services->alias(FormCachePurger::class, 'silverback.api_components.helper.form.form_cache_purger');

    $services
        ->set('silverback.api_components.event_listener.api.form')
        ->class(FormApiEventListener::class)
        ->args(
            [
                new Reference(IriConverterInterface::class),
            ]
        )
        ->tag('kernel.event_listener', ['event' => ResponseEvent::class, 'priority' => EventPriorities::POST_RESPOND, 'method' => 'onPostRespond']);
    $services->alias(FormApiEventListener::class, 'silverback.api_components.event_listener.api.form');

    $services
        ->set('silverback.api_components.api_platform.state_processor.form_serialize')
        ->class(FormSerializeStateProcessor::class)
        ->decorate('api_platform.state_processor.serialize', null, 10)
        ->args(
            [
                new Reference('silverback.api_components.api_platform.state_processor.form_serialize.inner'),
                new Reference(FormViewFactory::class),
                new Reference(FormSubmitHelper::class),
                new Reference(SerializeFormatResolver::class),
                new Reference(SerializerInterface::class),
            ]
        );
    $services->alias(FormSerializeStateProcessor::class, 'silverback.api_components.api_platform.state_processor.form_serialize');

    $services
        ->set('silverback.api_components.helper.form.form_submit')
        ->class(FormSubmitHelper::class)
        ->args(
            [
                new Reference(FormFactoryInterface::class),
                new Reference(EventDispatcherInterface::class),
            ]
        );
    $services->alias(FormSubmitHelper::class, 'silverback.api_components.helper.form.form_submit');

    $services
        ->set('silverback.api_components.validator.form_type_class')
        ->class(FormTypeClassValidator::class)
        ->tag('validator.constraint_validator')
        ->args(
            [
                '$formTypes' => new TaggedIteratorArgument('cwa_api.form_type'),
            ]
        );
    $services->alias(FormTypeClassValidator::class, 'silverback.api_components.validator.form_type_class');

    $services
        ->set('silverback.api_components.factory.form.form_view')
        ->class(FormViewFactory::class)
        ->args(
            [
                new Reference(FormFactoryInterface::class),
                new Reference(IriConverterInterface::class),
                new Reference(UrlHelper::class),
            ]
        );
    $services->alias(FormViewFactory::class, 'silverback.api_components.factory.form.form_view');

    $services
        ->set('silverback.api_components.event_listener.imagine')
        ->class(ImagineEventListener::class)
        ->args(
            [
                new Reference(FileInfoCacheManager::class),
            ]
        )
        ->tag('kernel.event_listener', ['event' => ImagineStoreEvent::class, 'method' => 'onStore'])
        ->tag('kernel.event_listener', ['event' => ImagineRemoveEvent::class, 'method' => 'onRemove']);
    $services->alias(ImagineEventListener::class, 'silverback.api_components.event_listener.imagine');

    $services
        ->set('silverback.api_components.api_platform.property_metadata_factory.imagine_filters')
        ->class(ImagineFiltersPropertyMetadataFactory::class)
        ->decorate('api_platform.metadata.property.metadata_factory')
        ->args(
            [
                new Reference('silverback.api_components.api_platform.property_metadata_factory.imagine_filters.inner'),
            ]
        );
    $services->alias(ImagineFiltersPropertyMetadataFactory::class, 'silverback.api_components.api_platform.property_metadata_factory.imagine_filters');

    $services
        ->set(LayoutRepository::class)
        ->args(
            [
                new Reference(ManagerRegistry::class),
            ]
        )
        ->tag('doctrine.repository_service');
    $services->alias('silverback.api_components.repository.layout', LayoutRepository::class);

    $services
        ->set('silverback.api_components.factory.uploadable.media_object')
        ->class(MediaObjectFactory::class)
        ->args(
            [
                new Reference(ManagerRegistry::class),
                new Reference(FileInfoCacheManager::class),
                new Reference(UploadableAttributeReader::class),
                new Reference(FilesystemProvider::class),
                new Reference(FlysystemDataLoader::class),
                new Reference(RequestStack::class),
                new Reference(FilesystemFactory::class),
                new Reference(UrlHelper::class),
                tagged_locator(UploadableUrlGeneratorInterface::TAG, 'alias'),
                null,
            ]
        );
    $services->alias(MediaObjectFactory::class, 'silverback.api_components.factory.uploadable.media_object');

    $services
        ->set('silverback.api_components.event_listener.mailer.message')
        ->class(MessageEventListener::class)
        ->tag('kernel.event_listener', ['event' => MessageEvent::class, 'priority' => -10]);
    $services->alias(MessageEventListener::class, 'silverback.api_components.event_listener.mailer.message');

    $services
        ->set('silverback.api_components.event_listener.form.new_email_address')
        ->class(NewEmailAddressListener::class)
        ->parent(EntityPersistFormListener::class)
        ->tag('kernel.event_listener', ['event' => FormSuccessEvent::class]);
    $services->alias(NewEmailAddressListener::class, 'silverback.api_components.event_listener.form.new_email_address');

    $services
        ->set('silverback.api_components.form.new_email_address_type')
        ->class(NewEmailAddressType::class)
        ->args(
            [
                new Reference(Security::class),
                new Reference('silverback.repository.user'),
                '',
            ]
        )
        ->tag('form.type');
    $services->alias(NewEmailAddressType::class, 'silverback.api_components.form.new_email_address_type');

    $services
        ->set('silverback.api_components.validator.new_email_address')
        ->class(NewEmailAddressValidator::class)
        ->args(
            [
                new Reference('silverback.repository.user'),
            ]
        )
        ->tag('validator.constraint_validator');
    $services->alias(NewEmailAddressValidator::class, 'silverback.api_components.validator.new_email_address');

    $services
        ->set('silverback.api_components.validator.new_email_address_requires_password')
        ->class(NewEmailAddressRequiresPasswordValidator::class)
        ->args(
            [
                new Reference(ManagerRegistry::class),
            ]
        )
        ->tag('validator.constraint_validator');
    $services->alias(NewEmailAddressRequiresPasswordValidator::class, 'silverback.api_components.validator.new_email_address_requires_password');

    $services
        ->set('silverback.api_components.validator.account_change_step_up')
        ->class(AccountChangeStepUpValidator::class)
        ->args(['$factor' => new Reference(AccountChangeFactor::class)])
        ->tag('validator.constraint_validator');
    $services->alias(AccountChangeStepUpValidator::class, 'silverback.api_components.validator.account_change_step_up');

    $services
        ->set('silverback.api_components.validator.assignable_roles')
        ->class(AssignableRolesValidator::class)
        ->args(
            [
                new Reference(ManagerRegistry::class),
                new Reference(TokenStorageInterface::class),
                new Reference(RoleHierarchyInterface::class),
            ]
        )
        ->tag('validator.constraint_validator');
    $services->alias(AssignableRolesValidator::class, 'silverback.api_components.validator.assignable_roles');

    $services
        ->set('silverback.api_components.validator.unique_user_identifiers')
        ->class(UniqueUserIdentifiersValidator::class)
        ->args(
            [
                new Reference(ManagerRegistry::class),
                new Reference('silverback.repository.user'),
            ]
        )
        ->tag('validator.constraint_validator');
    $services->alias(UniqueUserIdentifiersValidator::class, 'silverback.api_components.validator.unique_user_identifiers');

    $services
        ->set('silverback.api_components.data_provider.page_data')
        ->class(PageDataProvider::class)
        ->args([
            new Reference(RequestStack::class),
            new Reference('silverback.doctrine.repository.route'),
            new Reference('api_platform.iri_converter'),
            new Reference('silverback.metadata_provider.page_data'),
            new Reference('silverback.doctrine.repository.page_data'),
            new Reference('security.helper'),
        ]);
    $services->alias(PageDataProvider::class, 'silverback.api_components.data_provider.page_data');

    $services
        ->set('silverback.api_components.factory.user.mailer.password_changed_email')
        ->class(PasswordChangedEmailFactory::class)
        ->parent(AbstractUserEmailFactory::class)
        ->tag('kernel.reset', ['method' => 'reset']);
    $services->alias(PasswordChangedEmailFactory::class, 'silverback.api_components.factory.user.mailer.password_changed_email');

    $services
        ->set('silverback.api_components.factory.user.mailer.password_reset_email')
        ->class(PasswordResetEmailFactory::class)
        ->parent(AbstractUserEmailFactory::class)
        ->tag('kernel.reset', ['method' => 'reset']);
    $services->alias(PasswordResetEmailFactory::class, 'silverback.api_components.factory.user.mailer.password_reset_email');

    $services
        ->set(PasswordRequestAction::class)
        ->public()
        ->args(
            [
                new Reference(UserDataProcessor::class),
                new Reference(EntityManagerInterface::class),
                new Reference(UserMailer::class),
                new Reference('silverback.api_components.security.email_request_limiter'),
            ]
        )
        ->tag('controller.service_arguments');
    $services->alias('silverback.api_components.action.user.password_request', PasswordRequestAction::class)->public();

    $services
        ->set('silverback.api_components.form.password_update_type')
        ->class(PasswordUpdateType::class)
        ->args(
            [
                new Reference('request_stack'),
                new Reference('silverback.repository.user'),
                '',
            ]
        )
        ->tag('form.type');
    $services->alias(PasswordUpdateType::class, 'silverback.api_components.form.password_update_type');

    $services
        ->set('silverback.api_components.event_listener.form.password_update')
        ->class(PasswordUpdateListener::class)
        ->parent(EntityPersistFormListener::class)
        ->args(
            [
                new Reference(UserDataProcessor::class),
            ]
        )
        ->tag('kernel.event_listener', ['event' => FormSuccessEvent::class]);
    $services->alias(PasswordUpdateListener::class, 'silverback.api_components.event_listener.form.password_update');

    $services
        ->set('silverback.api_components.attribute_reader.publishable')
        ->class(PublishableAttributeReader::class)
        ->parent(AttributeReader::class);
    $services->alias(PublishableAttributeReader::class, 'silverback.api_components.attribute_reader.publishable');

    $services
        ->set('silverback.api_components.attribute_reader.explicit_allow_only')
        ->class(ExplicitAllowOnlyAttributeReader::class)
        ->parent(AttributeReader::class);
    $services->alias(ExplicitAllowOnlyAttributeReader::class, 'silverback.api_components.attribute_reader.explicit_allow_only');

    $services
        ->set('silverback.api_components.attribute_reader.route_prefix')
        ->class(RoutePrefixAttributeReader::class)
        ->parent(AttributeReader::class);
    $services->alias(RoutePrefixAttributeReader::class, 'silverback.api_components.attribute_reader.route_prefix');

    $services
        ->set('silverback.api_components.helper.route_prefix_resolver')
        ->class(RoutePrefixResolver::class)
        ->args([new Reference(RoutePrefixAttributeReader::class)]);
    $services->alias(RoutePrefixResolver::class, 'silverback.api_components.helper.route_prefix_resolver');

    $services
        ->set('silverback.api_components.validator.route_path_start')
        ->class(RoutePathStartValidator::class)
        ->args([
            new Reference(RoutePrefixResolver::class),
            new Reference(ManagerRegistry::class),
        ])
        ->tag('validator.constraint_validator');
    $services->alias(RoutePathStartValidator::class, 'silverback.api_components.validator.route_path_start');

    $services
        ->set('silverback.api_components.validator.route_path_characters')
        ->class(RoutePathCharactersValidator::class)
        ->args([new Reference(ManagerRegistry::class)])
        ->tag('validator.constraint_validator');
    $services->alias(RoutePathCharactersValidator::class, 'silverback.api_components.validator.route_path_characters');

    $services
        ->set('silverback.api_components.serializer.context_builder.publishable')
        ->class(PublishableContextBuilder::class)
        ->decorate('api_platform.serializer.context_builder')
        ->args(
            [
                new Reference('silverback.api_components.serializer.context_builder.publishable.inner'),
                new Reference(PublishableStatusChecker::class),
            ]
        )
        ->autoconfigure(false);
    $services->alias(PublishableContextBuilder::class, 'silverback.api_components.serializer.context_builder.publishable');

    $services
        ->set('silverback.api_components.event_listener.api.publishable')
        ->class(PublishableEventListener::class)
        ->args(
            [
                new Reference(PublishableStatusChecker::class),
                new Reference('doctrine'),
                new Reference('api_platform.validator'),
            ]
        )
        ->tag('kernel.event_listener', ['event' => ResponseEvent::class, 'priority' => EventPriorities::POST_RESPOND, 'method' => 'onPostRespond']);
    $services->alias(PublishableEventListener::class, 'silverback.api_components.event_listener.api.publishable');

    $services
        ->set('silverback.api_components.helper.publishable.draft_merger')
        ->class(PublishableDraftMerger::class)
        ->args(
            [
                new Reference(PublishableStatusChecker::class),
                new Reference('doctrine'),
                new Reference(UploadableFileManager::class),
            ]
        );
    $services->alias(PublishableDraftMerger::class, 'silverback.api_components.helper.publishable.draft_merger');

    $services
        ->set('silverback.api_components.api_platform.state_provider.publishable_read')
        ->class(PublishableReadStateProvider::class)
        ->decorate('api_platform.state_provider.read', null, -30)
        ->args(
            [
                new Reference('silverback.api_components.api_platform.state_provider.publishable_read.inner'),
                new Reference(PublishableStatusChecker::class),
                new Reference(PublishableDraftMerger::class),
            ]
        );
    $services->alias(PublishableReadStateProvider::class, 'silverback.api_components.api_platform.state_provider.publishable_read');

    $services
        ->set('silverback.api_components.api_platform.state_provider.publishable_deserialize')
        ->class(PublishableDeserializeStateProvider::class)
        ->decorate('api_platform.state_provider.deserialize', null, -10)
        ->args(
            [
                new Reference('silverback.api_components.api_platform.state_provider.publishable_deserialize.inner'),
                new Reference(PublishableStatusChecker::class),
                new Reference('doctrine'),
            ]
        );
    $services->alias(PublishableDeserializeStateProvider::class, 'silverback.api_components.api_platform.state_provider.publishable_deserialize');

    $services
        ->set('silverback.api_components.api_platform.state_processor.publishable_write')
        ->class(PublishableWriteStateProcessor::class)
        ->decorate('api_platform.state_processor.locator', null, 10)
        ->args(
            [
                new Reference('silverback.api_components.api_platform.state_processor.publishable_write.inner'),
                new Reference(PublishableStatusChecker::class),
                new Reference(PublishableDraftMerger::class),
            ]
        );
    $services->alias(PublishableWriteStateProcessor::class, 'silverback.api_components.api_platform.state_processor.publishable_write');

    $services
        ->set('silverback.api_components.api_platform.state_provider.resource_version')
        ->class(ResourceVersionStateProvider::class)
        ->decorate('api_platform.state_provider.read', null, -60)
        ->args(
            [
                new Reference('silverback.api_components.api_platform.state_provider.resource_version.inner'),
            ]
        );
    $services->alias(ResourceVersionStateProvider::class, 'silverback.api_components.api_platform.state_provider.resource_version');

    $services
        ->set('silverback.api_components.api_platform.state_processor.resource_version_conflict')
        ->class(ResourceVersionConflictStateProcessor::class)
        ->decorate('api_platform.state_processor.locator', null, 5)
        ->args(
            [
                new Reference('silverback.api_components.api_platform.state_processor.resource_version_conflict.inner'),
                new Reference(ManagerRegistry::class),
                new Reference(PublishableAttributeReader::class),
            ]
        );
    $services->alias(ResourceVersionConflictStateProcessor::class, 'silverback.api_components.api_platform.state_processor.resource_version_conflict');

    $services
        ->set('silverback.api_components.event_listener.api.resource_version_response')
        ->class(ResourceVersionResponseListener::class)
        ->args(
            [
                new Reference(TokenStorageInterface::class),
                new Reference(ManagerRegistry::class),
                new Reference(SubRequestKernel::class),
            ]
        )
        ->tag('kernel.event_listener', ['event' => ResponseEvent::class, 'priority' => -10, 'method' => 'onKernelResponse'])
        ->tag('kernel.event_listener', ['event' => ExceptionEvent::class, 'priority' => 20, 'method' => 'onKernelException']);
    $services->alias(ResourceVersionResponseListener::class, 'silverback.api_components.event_listener.api.resource_version_response');

    $services
        ->set('silverback.api_components.event_listener.http.security_headers')
        ->class(SecurityHeadersListener::class)
        ->tag('kernel.event_listener', ['event' => ResponseEvent::class, 'priority' => -200, 'method' => 'onKernelResponse']);

    $services
        ->set('silverback.api_components.helper.publishable.draft_write_guard')
        ->class(DraftWriteGuard::class)
        ->args([new Reference(PublishableStatusChecker::class), new Reference(ManagerRegistry::class)]);
    $services->alias(DraftWriteGuard::class, 'silverback.api_components.helper.publishable.draft_write_guard');

    $services
        ->set('silverback.api_components.api_platform.state_processor.draft_write')
        ->class(DraftWriteStateProcessor::class)
        ->decorate('api_platform.state_processor.locator', null, 4)
        ->args([new Reference('silverback.api_components.api_platform.state_processor.draft_write.inner'), new Reference(DraftWriteGuard::class)]);
    $services->alias(DraftWriteStateProcessor::class, 'silverback.api_components.api_platform.state_processor.draft_write');

    $services
        ->set('silverback.api_components.helper.publishable.status_checker')
        ->class(PublishableStatusChecker::class)
        ->args(
            [
                new Reference(ManagerRegistry::class),
                new Reference(PublishableAttributeReader::class),
                new Reference(AuthorizationCheckerInterface::class),
                '',
            ]
        );
    $services->alias(PublishableStatusChecker::class, 'silverback.api_components.helper.publishable.status_checker');

    $services
        ->set('silverback.api_components.doctrine.event_listener.publishable')
        ->class(PublishableListener::class)
        ->args([new Reference(PublishableAttributeReader::class)])
        ->tag('doctrine.event_listener', ['event' => 'loadClassMetadata']);
    $services->alias(PublishableListener::class, 'silverback.api_components.doctrine.event_listener.publishable');

    $services
        ->set('silverback.api_components.doctrine.event_listener.mapped_superclass_discriminator_map')
        ->class(MappedSuperclassDiscriminatorMapListener::class)
        ->autoconfigure(false)
        ->tag('doctrine.event_listener', ['event' => 'loadClassMetadata', 'method' => 'loadClassMetadata']);
    $services->alias(MappedSuperclassDiscriminatorMapListener::class, 'silverback.api_components.doctrine.event_listener.mapped_superclass_discriminator_map');

    $services
        ->set('silverback.api_components.doctrine.event_listener.draft_component_reference')
        ->class(DraftComponentReferenceListener::class)
        ->args([new Reference(PublishableAttributeReader::class)])
        ->autoconfigure(false)
        ->tag('doctrine.event_listener', ['event' => DoctrineEvents::onFlush, 'priority' => 100]);
    $services->alias(DraftComponentReferenceListener::class, 'silverback.api_components.doctrine.event_listener.draft_component_reference');

    $services
        ->set('silverback.api_components.doctrine.event_listener.user_session_expiry')
        ->class(UserSessionExpiryListener::class)
        ->args(['', new Reference('security.token_storage')])
        ->autoconfigure(false)
        ->tag('doctrine.event_listener', ['event' => DoctrineEvents::postUpdate]);
    $services->alias(UserSessionExpiryListener::class, 'silverback.api_components.doctrine.event_listener.user_session_expiry');

    $services
        ->set('silverback.api_components.mercure.authorization')
        ->class(MercureAuthorization::class)
        ->args(
            [
                new Reference(ResourceNameCollectionFactoryInterface::class),
                new Reference(ResourceMetadataCollectionFactoryInterface::class),
                new Reference(PublishableStatusChecker::class),
                new Reference('router.request_context'),
                new Reference(Authorization::class),
                new Reference(HubRegistry::class),
                new Reference('request_stack'),
                new Reference(AuthorizationCheckerInterface::class),
                new Reference(RouterInterface::class),
                '%lexik_jwt_authentication.token_ttl%',
                '',
                null,
                false,
                true,
                new Reference('logger', ContainerInterface::NULL_ON_INVALID_REFERENCE),
            ]
        );
    $services->alias(MercureAuthorization::class, 'silverback.api_components.mercure.authorization');

    $services
        ->set(PublishableAwareHubCompilerPass::HUB_ID)
        ->class(PublishableAwareHub::class)
        ->args(
            [
                new Reference('.inner'),
                new Reference(PublishableStatusChecker::class),
                new Reference(IriConverterInterface::class),
                new Reference(ApiResourceRouteFinder::class),
                new Reference(CwaCollectorData::class, ContainerInterface::NULL_ON_INVALID_REFERENCE),
            ]
        )
        ->tag('mercure.hub');
    $services->alias(PublishableAwareHub::class, PublishableAwareHubCompilerPass::HUB_ID);

    $services
        ->set('silverback.api_components.doctrine.orm.extension.publishable')
        ->class(PublishableExtension::class)
        ->args(
            [
                new Reference(PublishableStatusChecker::class),
                new Reference('request_stack'),
                new Reference('doctrine'),
                new Reference(CwaCollectorData::class, ContainerInterface::NULL_ON_INVALID_REFERENCE),
            ]
        )
        ->tag('api_platform.doctrine.orm.query_extension.item', ['priority' => 100])
        ->tag('api_platform.doctrine.orm.query_extension.collection');
    $services->alias(PublishableExtension::class, 'silverback.api_components.doctrine.orm.extension.publishable');

    $services
        ->set('silverback.api_components.validator.publishable')
        ->class(PublishableValidator::class)
        ->decorate('api_platform.validator')
        ->args(
            [
                new Reference('silverback.api_components.validator.publishable.inner'),
                new Reference(PublishableStatusChecker::class),
            ]
        );
    $services->alias(PublishableValidator::class, 'silverback.api_components.validator.publishable');

    $services
        ->set('silverback.api_components.serializer.mapping_loader.publishable')
        ->class(PublishableLoader::class);
    $services->alias(PublishableLoader::class, 'silverback.api_components.serializer.mapping_loader.publishable');

    $services
        ->set(AccessTokenRefreshCompilerPass::CHECKER_ID)
        ->class(AccessTokenRefreshChecker::class)
        ->args(AccessTokenRefreshCompilerPass::lexikArguments())
        ->autowire(false)
        ->autoconfigure(false);
    $services->alias(AccessTokenRefreshChecker::class, AccessTokenRefreshCompilerPass::CHECKER_ID);

    $services
        ->set('silverback.security.jwt_manager')
        ->class(JWTManager::class)
        ->decorate('lexik_jwt_authentication.jwt_manager')
        ->args(
            [
                new Reference('silverback.security.jwt_manager.inner'),
                new Reference('event_dispatcher'),
                '',
                '',
                new Reference(AccessTokenRefreshCompilerPass::CHECKER_ID),
                new Reference('silverback.api_components.security.user_checker'),
                new Reference('logger', ContainerInterface::NULL_ON_INVALID_REFERENCE),
                new Reference('silverback.api_components.session.idle_session_guard'),
                new Reference('silverback.api_components.audit_log'),
            ]
        )
        ->autoconfigure(false);
    $services->alias(JWTManager::class, 'silverback.security.jwt_manager');

    $services
        ->set('silverback.security.jwt_event_listener')
        ->class(JWTEventListener::class)
        ->args(
            [
                new Reference('security.role_hierarchy'),
                '',
                new Reference(MercureAuthorization::class),
                new Reference(CwaCollectorData::class, ContainerInterface::NULL_ON_INVALID_REFERENCE),
                new Reference(TwoFactorProof::class),
            ]
        )
        ->tag('kernel.event_listener', ['event' => Events::AUTHENTICATION_SUCCESS, 'method' => 'onJWTAuthenticationSuccess'])
        ->tag('kernel.event_listener', ['event' => Events::JWT_CREATED, 'method' => 'onJWTCreated'])
        ->tag('kernel.event_listener', ['event' => Events::JWT_AUTHENTICATED, 'method' => 'onJWTAuthenticated'])
        ->tag('kernel.event_listener', ['event' => JWTRefreshedEvent::class, 'method' => 'onJWTRefreshed'])
        ->tag('kernel.event_listener', ['event' => KernelEvents::RESPONSE, 'method' => 'onKernelResponse'])
        ->tag('kernel.reset', ['method' => 'reset']);
    $services->alias(JWTEventListener::class, 'silverback.security.jwt_event_listener');

    $services->set(ClientIpAddressResolver::SERVICE_ID, ClientIpAddressResolver::class);
    $services->alias(ClientIpAddressResolver::class, ClientIpAddressResolver::SERVICE_ID);

    $services
        ->set('silverback.security.jwt_clear_token_listener')
        ->class(JWTClearTokenListener::class)
        ->args([
            '',
            new Reference(MercureAuthorization::class),
            new Reference('api_platform.metadata.resource.metadata_collection_factory'),
            new Reference(CwaCollectorData::class, ContainerInterface::NULL_ON_INVALID_REFERENCE),
        ])
        ->tag('kernel.event_listener', ['event' => Events::JWT_INVALID, 'method' => 'onJwtInvalid'])
        ->tag('kernel.event_listener', ['event' => Events::JWT_EXPIRED, 'method' => 'onJwtExpired'])
        ->tag('kernel.event_listener', ['event' => KernelEvents::RESPONSE, 'method' => 'onKernelResponse']);
    $services->alias(JWTClearTokenListener::class, 'silverback.security.jwt_clear_token_listener');

    $services
        ->set('silverback.security.logout_listener')
        ->class(LogoutListener::class)
        ->args(
            [
                '',
                '',
                new Reference(MercureAuthorization::class),
            ]
        )
        ->tag('kernel.event_listener', ['event' => LogoutEvent::class]);

    $services
        ->set('silverback.security.access_denied_listener')
        ->class(AccessDeniedListener::class)
        ->args(
            [
                new Reference(MercureAuthorization::class),
            ]
        )
        ->tag('kernel.event_listener', ['event' => ResponseEvent::class, 'priority' => EventPriorities::POST_RESPOND, 'method' => 'onPostRespond']);

    $services
        ->set('silverback.api_components.refresh_token.storage.doctrine', DoctrineRefreshTokenStorage::class)
        ->args(
            [
                new Reference('doctrine'),
                '%silverback.api_components.refresh_token.ttl%',
            ]
        );
    $services->alias(DoctrineRefreshTokenStorage::class, 'silverback.api_components.refresh_token.storage.doctrine');

    $services
        ->set('silverback.api_components.validator.resource_iri')
        ->class(ResourceIriValidator::class)
        ->args(
            [
                new Reference(ApiResourceRouteFinder::class),
            ]
        )
        ->tag('validator.constraint_validator');
    $services->alias(ResourceIriValidator::class, 'silverback.api_components.validator.resource_iri');

    $services
        ->set('silverback.api_components.helper.referer_url_resolver')
        ->class(RefererUrlResolver::class)
        ->args(
            [
                '$requestStack' => new Reference(RequestStack::class),
                '$allowedOrigins' => [],
                '$defaultOrigin' => null,
            ]
        );
    $services->alias(RefererUrlResolver::class, 'silverback.api_components.helper.referer_url_resolver');

    $services
        ->set('silverback.command.refresh_tokens_expire')
        ->class(RefreshTokensExpireCommand::class)
        ->tag('console.command')
        ->args(
            [
                '',
                new Reference('silverback.repository.user'),
            ]
        );

    $services
        ->set('silverback.api_components.event_listener.resource_changed')
        ->class(ResourceChangedEventListener::class)
        ->tag('kernel.event_listener', ['event' => ResourceChangedEvent::class])
        ->args(
            [
                '$resourceChangedPropagators' => new TaggedIteratorArgument('cwa_api.resource_changed_propagator'),
            ]
        );
    $services->alias(ResourceChangedEventListener::class, 'silverback.api_components.event_listener.resource_changed');

    $services
        ->set('silverback.api_components.serializer.resource_metadata_provider')
        ->class(ResourceMetadataProvider::class)
        ->tag('kernel.reset', ['method' => 'reset'])
        ->tag('silverback.api_components.caller_scoped_state');
    $services->alias(ResourceMetadataProvider::class, 'silverback.api_components.serializer.resource_metadata_provider');

    $services
        ->set(RouteStateProvider::class)
        ->args(
            [
                new Reference('silverback.doctrine.repository.route'),
                new Reference('api_platform.state_provider'),
                new Reference(RouteLiveResolver::class),
                new Reference(CwaCollectorData::class, ContainerInterface::NULL_ON_INVALID_REFERENCE),
            ]
        )
        ->autoconfigure(false)
        ->tag('api_platform.state_provider');
    $services->alias('silverback.api_components.api_platform.state_provider.route', RouteStateProvider::class);

    $services
        ->set(BundleVersionStateProvider::class)
        ->autoconfigure(false)
        ->tag('api_platform.state_provider');

    $services
        ->set(RouteChildrenStateProvider::class)
        ->args(
            [
                new Reference('silverback.doctrine.repository.route'),
                new Reference(ManagerRegistry::class),
                new Reference(IriConverterInterface::class),
            ]
        )
        ->autoconfigure(false)
        ->tag('api_platform.state_provider');
    $services->alias('silverback.api_components.api_platform.state_provider.route_children', RouteChildrenStateProvider::class);

    $services
        ->set(ComponentGroupStateProvider::class)
        ->args(
            [
                new Reference('silverback.doctrine.repository.component_group'),
                new Reference('api_platform.state_provider'),
            ]
        )
        ->autoconfigure(false)
        ->tag('api_platform.state_provider');
    $services->alias('silverback.api_components.api_platform.state_provider.component_group', ComponentGroupStateProvider::class);

    $services
        ->set(LayoutStateProvider::class)
        ->args(
            [
                new Reference('silverback.api_components.repository.layout'),
                new Reference('api_platform.state_provider'),
            ]
        )
        ->autoconfigure(false)
        ->tag('api_platform.state_provider');
    $services->alias('silverback.api_components.api_platform.state_provider.layout', LayoutStateProvider::class);

    $services
        ->set(FormStateProvider::class)
        ->args(
            [
                new Reference('api_platform.state_provider'),
            ]
        )
        ->autoconfigure(false)
        ->tag('api_platform.state_provider');
    $services->alias('silverback.api_components.api_platform.state_provider.form', FormStateProvider::class);

    $services
        ->set('silverback.api_components.api_platform.state_processor.route_redirect')
        ->class(RouteRedirectStateProcessor::class)
        ->decorate('api_platform.state_processor.locator', null, 50)
        ->args([
            new Reference('silverback.api_components.api_platform.state_processor.route_redirect.inner'),
            new Reference('silverback.helper.route_generator'),
            new Reference(ManagerRegistry::class),
            new Reference(RouteCascadePlanner::class),
        ]);
    $services->alias(RouteRedirectStateProcessor::class, 'silverback.api_components.api_platform.state_processor.route_redirect');

    $services
        ->set('silverback.api_components.api_platform.state_processor.routable_move')
        ->class(RoutableMoveStateProcessor::class)
        ->decorate('api_platform.state_processor.locator', null, 55)
        ->args([
            new Reference('silverback.api_components.api_platform.state_processor.routable_move.inner'),
            new Reference(ManagerRegistry::class),
            new Reference(RouteMovePlanner::class),
            new Reference(RouteCascadePlanner::class),
        ]);
    $services->alias(RoutableMoveStateProcessor::class, 'silverback.api_components.api_platform.state_processor.routable_move');

    $services
        ->set('silverback.api_components.helper.route_cascade_planner')
        ->class(RouteCascadePlanner::class)
        ->args([
            new Reference('silverback.helper.route_generator'),
            new Reference(ValidatorInterface::class),
        ]);
    $services->alias(RouteCascadePlanner::class, 'silverback.api_components.helper.route_cascade_planner');

    $services
        ->set('silverback.api_components.helper.route_move_planner')
        ->class(RouteMovePlanner::class)
        ->args([
            new Reference(RoutePrefixResolver::class),
            new Reference(RouteCascadePlanner::class),
        ]);
    $services->alias(RouteMovePlanner::class, 'silverback.api_components.helper.route_move_planner');

    $services
        ->set('silverback.api_components.doctrine.orm.extension.route')
        ->class(RouteExtension::class)
        ->args(
            [
                '$config' => '',
                '$resourceAccessChecker' => new Reference('api_platform.security.resource_access_checker'),
                '$routeAncestorGateResolver' => new Reference(RouteAncestorGateResolver::class),
                '$routeRepository' => new Reference(RouteRepository::class),
                '$publicationPermission' => '',
            ]
        )
        ->tag('api_platform.doctrine.orm.query_extension.collection');
    $services->alias(RouteExtension::class, 'silverback.api_components.doctrine.orm.extension.route');

    $services
        ->set('silverback.api_components.helper.route.live_resolver')
        ->class(RouteLiveResolver::class)
        ->tag('kernel.reset', ['method' => 'reset']);
    $services->alias(RouteLiveResolver::class, 'silverback.api_components.helper.route.live_resolver');

    $services
        ->set('silverback.api_components.http_cache.response_expiry')
        ->class(ResponseExpiry::class)
        ->args(['$requestStack' => new Reference(RequestStack::class)])
        ->tag('kernel.reset', ['method' => 'reset']);
    $services->alias(ResponseExpiry::class, 'silverback.api_components.http_cache.response_expiry');

    $services
        ->set('silverback.api_components.helper.route.ancestor_gate_resolver')
        ->class(RouteAncestorGateResolver::class)
        ->args([
            new Reference(RouteRepository::class),
        ]);
    $services->alias(RouteAncestorGateResolver::class, 'silverback.api_components.helper.route.ancestor_gate_resolver');

    $services
        ->set('silverback.api_components.helper.route.reachability_resolver')
        ->class(RouteReachabilityResolver::class)
        ->args([
            new Reference('doctrine'),
            new Reference('security.helper'),
        ])
        ->tag('silverback.api_components.caller_scoped_state');
    $services->alias(RouteReachabilityResolver::class, 'silverback.api_components.helper.route.reachability_resolver');

    $services
        ->set('silverback.api_components.event_listener.api.unpublished_route_exception')
        ->class(UnpublishedRouteExceptionListener::class)
        ->tag('kernel.event_listener', ['event' => ExceptionEvent::class, 'priority' => 10, 'method' => 'onKernelException']);
    $services->alias(UnpublishedRouteExceptionListener::class, 'silverback.api_components.event_listener.api.unpublished_route_exception');

    $services
        ->set('silverback.api_components.event_listener.api.publish_permission_exception')
        ->class(PublishPermissionExceptionListener::class)
        ->tag('kernel.event_listener', ['event' => ExceptionEvent::class, 'priority' => 11, 'method' => 'onKernelException']);

    $services
        ->set('silverback.helper.route_generator')
        ->class(RouteGenerator::class)
        ->args([
            new Reference('cocur_slugify'),
            new Reference(ManagerRegistry::class),
            new Reference('silverback.helper.timestamped_data_persister'),
            new Reference('silverback.doctrine.repository.route'),
            new Reference(ValidatorInterface::class),
            new Reference(RoutePrefixResolver::class),
        ]);
    $services->alias(RouteGeneratorInterface::class, 'silverback.helper.route_generator');

    $services
        ->set(RouteRepository::class)
        ->args(
            [
                new Reference(ManagerRegistry::class),
            ]
        )
        ->tag('doctrine.repository_service');
    $services->alias('silverback.doctrine.repository.route', RouteRepository::class);

    $services
        ->set(PageRepository::class)
        ->args(
            [
                new Reference(ManagerRegistry::class),
            ]
        )
        ->tag('doctrine.repository_service');
    $services->alias('silverback.doctrine.repository.page', PageRepository::class);

    $services
        ->set(CollaborationStateRepository::class)
        ->args(
            [
                new Reference(ManagerRegistry::class),
                new Reference(PublishableAttributeReader::class),
            ]
        )
        ->tag('doctrine.repository_service');
    $services->alias('silverback.doctrine.repository.collaboration_state', CollaborationStateRepository::class);

    $services
        ->set(SiteConfigParameterRepository::class)
        ->args(
            [
                new Reference(ManagerRegistry::class),
            ]
        )
        ->tag('doctrine.repository_service');
    $services->alias('silverback.doctrine.repository.site_config_parameter', SiteConfigParameterRepository::class);

    $services
        ->set('silverback.api_components.security.voter.route')
        ->class(RouteVoter::class)
        ->args([
            '',
            new Reference('api_platform.security.resource_access_checker'),
            new Reference(RouteLiveResolver::class),
            '$responseExpiry' => new Reference(ResponseExpiry::class),
            '$publicationPermission' => '',
        ])
        ->tag('security.voter');
    $services->alias(RouteVoter::class, 'silverback.api_components.security.voter.route');

    $services
        ->set('silverback.api_components.security.voter.site_config_parameter')
        ->class(SiteConfigParameterVoter::class)
        ->args([
            '',
            new Reference(AuthorizationCheckerInterface::class),
        ])
        ->tag('security.voter');
    $services->alias(SiteConfigParameterVoter::class, 'silverback.api_components.security.voter.site_config_parameter');

    $services
        ->set('silverback.api_components.security.voter.user_management')
        ->class(UserManagementVoter::class)
        ->args([
            new Reference(RoleHierarchyInterface::class),
        ])
        ->tag('security.voter');
    $services->alias(UserManagementVoter::class, 'silverback.api_components.security.voter.user_management');

    $services
        ->set('silverback.api_components.doctrine.orm.extension.routable')
        ->class(RoutableExtension::class)
        ->args(
            [
                '$securityStr' => '',
                '$resourceAccessChecker' => new Reference('api_platform.security.resource_access_checker'),
                '$routeAncestorGateResolver' => new Reference(RouteAncestorGateResolver::class),
                '$routeRepository' => new Reference(RouteRepository::class),
                '$pageRepository' => new Reference(PageRepository::class),
            ]
        )
        ->tag('api_platform.doctrine.orm.query_extension.collection');
    $services->alias(RoutableExtension::class, 'silverback.api_components.doctrine.orm.extension.routable');

    $services
        ->set('silverback.api_components.security.voter.routable')
        ->class(RoutableVoter::class)
        ->args([
            '$securityStr' => '',
            '$resourceAccessChecker' => new Reference('api_platform.security.resource_access_checker'),
            '$reachabilityResolver' => new Reference(RouteReachabilityResolver::class),
            '$authorizationChecker' => new Reference(AuthorizationCheckerInterface::class),
        ])
        ->tag('security.voter');
    $services->alias(RoutableVoter::class, 'silverback.api_components.security.voter.routable');

    $services
        ->set('silverback.api_components.security.item_read_access')
        ->class(ItemReadAccess::class)
        ->args([new Reference(AuthorizationCheckerInterface::class)]);
    $services->alias(ItemReadAccess::class, 'silverback.api_components.security.item_read_access');

    $services
        ->set('silverback.api_components.security.voter.resource_manifest')
        ->class(ResourceManifestVoter::class)
        ->args([new Reference(Security::class)])
        ->tag('security.voter');
    $services->alias(ResourceManifestVoter::class, 'silverback.api_components.security.voter.resource_manifest');

    $services
        ->set(ResourceManifestStateProvider::class)
        ->args([
            new Reference('silverback.doctrine.repository.route'),
            new Reference(EntityManagerInterface::class),
            new Reference(RouteLiveResolver::class),
        ])
        ->autoconfigure(false)
        ->tag('api_platform.state_provider');
    $services->alias('silverback.api_components.api_platform.state_provider.resource_manifest', ResourceManifestStateProvider::class);

    $services
        ->set('silverback.api_components.api_platform.metadata.resource.routing_prefix_factory')
        ->class(RoutingPrefixResourceMetadataCollectionFactory::class)
        ->decorate('api_platform.metadata.resource.metadata_collection_factory')
        ->args(
            [
                new Reference('silverback.api_components.api_platform.metadata.resource.routing_prefix_factory.inner'),
            ]
        );
    $services->alias(RoutingPrefixResourceMetadataCollectionFactory::class, 'silverback.api_components.api_platform.metadata.resource.routing_prefix_factory');

    $services
        ->set('silverback.api_components.serializer.format_resolver')
        ->class(SerializeFormatResolver::class)
        ->args(
            [
                new Reference(RequestStack::class),
                'jsonld',
            ]
        );
    $services->alias(SerializeFormatResolver::class, 'silverback.api_components.serializer.format_resolver');

    $services
        ->set('silverback.api_components.doctrine.event_listener.table_prefix')
        ->class(TablePrefixExtension::class)
        ->args(
            [
                '',
            ]
        )
        ->tag('doctrine.event_listener', ['event' => 'loadClassMetadata']);
    $services->alias(TablePrefixExtension::class, 'silverback.api_components.doctrine.event_listener.table_prefix');

    $services
        ->set('silverback.api_components.attribute_reader.timestamped')
        ->class(TimestampedAttributeReader::class)
        ->parent(AttributeReader::class);
    $services->alias(TimestampedAttributeReader::class, 'silverback.api_components.attribute_reader.timestamped');

    $services
        ->set('silverback.api_components.serializer.context_builder.timestamped')
        ->class(TimestampedContextBuilder::class)
        ->decorate('api_platform.serializer.context_builder', null, -1)
        ->args(
            [
                new Reference('silverback.api_components.serializer.context_builder.timestamped.inner'),
            ]
        )
        ->autoconfigure(false);
    $services->alias(TimestampedContextBuilder::class, 'silverback.api_components.serializer.context_builder.timestamped');

    $services
        ->set('silverback.helper.timestamped_data_persister')
        ->class(TimestampedDataPersister::class)
        ->args(
            [
                new Reference(ManagerRegistry::class),
                new Reference(TimestampedAttributeReader::class),
            ]
        );
    $services->alias(TimestampedDataPersister::class, 'silverback.helper.timestamped_data_persister');

    $getTimestampedListenerTagArgs = static function ($event) {
        return [
            'event' => $event,
            'method' => $event,
        ];
    };
    $services
        ->set('silverback.api_components.doctrine.event_listener.timestamped')
        ->class(TimestampedListener::class)
        ->args(
            [
                new Reference(TimestampedAttributeReader::class),
            ]
        )
        ->tag('doctrine.event_listener', $getTimestampedListenerTagArgs('loadClassMetadata'));
    $services->alias(TimestampedListener::class, 'silverback.api_components.doctrine.event_listener.timestamped');

    $services
        ->set('silverback.api_components.serializer.mapping_loader.timestamped')
        ->class(TimestampedLoader::class);
    $services->alias(TimestampedLoader::class, 'silverback.api_components.serializer.mapping_loader.timestamped');

    $services
        ->set('silverback.api_components.validator.mapping_loader.timestamped')
        ->class(TimestampedValidatorMappingLoader::class)
        ->args(
            [
                new Reference(TimestampedAttributeReader::class),
            ]
        );
    $services->alias(TimestampedValidatorMappingLoader::class, 'silverback.api_components.validator.mapping_loader.timestamped');

    $services
        ->set('silverback.api_components.validator.mapping_loader.uploadable')
        ->class(UploadableValidatorMappingLoader::class)
        ->args(
            [
                new Reference(UploadableAttributeReader::class),
                new Reference(PublishableAttributeReader::class),
            ]
        );
    $services->alias(UploadableValidatorMappingLoader::class, 'silverback.api_components.validator.mapping_loader.uploadable');

    $services
        ->set('silverback.api_components.validator.requires_uploaded_file')
        ->class(RequiresUploadedFileValidator::class)
        ->tag('validator.constraint_validator');
    $services->alias(RequiresUploadedFileValidator::class, 'silverback.api_components.validator.requires_uploaded_file');

    $services
        ->set('silverback.api_components.validator.uploaded_image')
        ->class(UploadedImageValidator::class)
        ->args(['$limits' => new Reference('silverback.api_components.helper.upload_limits')])
        ->tag('validator.constraint_validator');
    $services->alias(UploadedImageValidator::class, 'silverback.api_components.validator.uploaded_image');

    $services
        ->set('silverback.api_components.helper.upload_limits')
        ->class(UploadLimits::class)
        ->args([
            '$imageMaxPixels' => abstract_arg('uploadable.image_max_pixels'),
            '$imageMaxSize' => abstract_arg('uploadable.image_max_size'),
            '$profiles' => abstract_arg('uploadable.profiles'),
        ]);
    $services->alias(UploadLimits::class, 'silverback.api_components.helper.upload_limits');

    $services
        ->set('silverback.api_components.validator.uploaded_file')
        ->class(UploadedFileValidator::class)
        ->args(['$limits' => new Reference('silverback.api_components.helper.upload_limits')])
        ->tag('validator.constraint_validator');
    $services->alias(UploadedFileValidator::class, 'silverback.api_components.validator.uploaded_file');

    $services
        ->set('silverback.api_components.validator.timestamped')
        ->class(TimestampedValidator::class)
        ->decorate('api_platform.validator')
        ->args(
            [
                new Reference('silverback.api_components.validator.timestamped.inner'),
                new Reference(TimestampedAttributeReader::class),
            ]
        );
    $services->alias(TimestampedValidator::class, 'silverback.api_components.validator.timestamped');

    $services
        ->set(UploadAction::class)
        ->public()
        ->tag('controller.service_arguments')
        ->args([
            '$publishableNormalizer' => new Reference(PublishableNormalizer::class),
        ]);
    $services->alias('silverback.api_components.action.uploadable.upload', UploadAction::class)->public();

    $services
        ->set('silverback.api_components.api_platform.state_provider.upload')
        ->class(UploadStateProvider::class)
        ->decorate('api_platform.state_provider.read', null, -50)
        ->args(
            [
                new Reference('silverback.api_components.api_platform.state_provider.upload.inner'),
                new Reference(UploadAction::class),
                new Reference(UploadableFileManager::class),
                new Reference(PublishableStatusChecker::class),
            ]
        );
    $services->alias(UploadStateProvider::class, 'silverback.api_components.api_platform.state_provider.upload');

    $services
        ->set('silverback.api_components.api_platform.state_provider.download')
        ->class(DownloadStateProvider::class)
        ->decorate('api_platform.state_provider.read', null, -50)
        ->args(
            [
                new Reference('silverback.api_components.api_platform.state_provider.download.inner'),
                new Reference(DownloadAction::class),
                new Reference(UploadableAttributeReader::class),
                new Reference(UploadableFileManager::class),
            ]
        );
    $services->alias(DownloadStateProvider::class, 'silverback.api_components.api_platform.state_provider.download');

    $services
        ->set('silverback.api_components.attribute_reader.uploadable')
        ->class(UploadableAttributeReader::class)
        ->parent(AttributeReader::class);
    $services->alias(UploadableAttributeReader::class, 'silverback.api_components.attribute_reader.uploadable');

    $services
        ->set('silverback.api_components.serializer.context_builder.uploadable')
        ->class(UploadableContextBuilder::class)
        ->decorate('api_platform.serializer.context_builder', null, -1)
        ->args(
            [
                new Reference('silverback.api_components.serializer.context_builder.uploadable.inner'),
            ]
        )
        ->autoconfigure(false);
    $services->alias(UploadableContextBuilder::class, 'silverback.api_components.serializer.context_builder.uploadable');

    $services
        ->set('silverback.api_components.api_platform.state_processor.uploadable_write')
        ->class(UploadableWriteStateProcessor::class)
        ->decorate('api_platform.state_processor.locator', null, 20)
        ->args(
            [
                new Reference('silverback.api_components.api_platform.state_processor.uploadable_write.inner'),
                new Reference(UploadableAttributeReader::class),
                new Reference(UploadableFileManager::class),
            ]
        );
    $services->alias(UploadableWriteStateProcessor::class, 'silverback.api_components.api_platform.state_processor.uploadable_write');

    $services
        ->set('silverback.api_components.helper.uploadable.file_manager')
        ->class(UploadableFileManager::class)
        ->args(
            [
                new Reference(ManagerRegistry::class),
                new Reference(UploadableAttributeReader::class),
                new Reference(FilesystemProvider::class),
                new Reference(FlysystemDataLoader::class),
                new Reference(FileInfoCacheManager::class),
                new Reference(UploadableCacheControl::class),
                null,
                null,
            ]
        );
    $services->alias(UploadableFileManager::class, 'silverback.api_components.helper.uploadable.file_manager');

    $services
        ->set('silverback.api_components.helper.uploadable.cache_control')
        ->class(UploadableCacheControl::class)
        ->args([
            new Reference(FilesystemFactory::class),
            null,
            null,
        ])
        ->tag('kernel.reset', ['method' => 'reset']);
    $services->alias(UploadableCacheControl::class, 'silverback.api_components.helper.uploadable.cache_control');

    $services
        ->set('silverback.api_components.doctrine.event_listener.uploadable')
        ->class(UploadableListener::class)
        ->args(
            [
                new Reference(UploadableAttributeReader::class),
            ]
        )
        ->tag('doctrine.event_listener', ['event' => 'loadClassMetadata']);
    $services->alias(UploadableListener::class, 'silverback.api_components.doctrine.event_listener.uploadable');

    $services
        ->set('silverback.api_components.doctrine.event_listener.uploadable_file_deletion')
        ->class(UploadableFileDeletionListener::class)
        ->args(
            [
                new Reference(UploadableAttributeReader::class),
                new Reference(UploadableFileManager::class),
                new Reference('logger', ContainerInterface::NULL_ON_INVALID_REFERENCE),
            ]
        )
        ->autoconfigure(false)
        ->tag('doctrine.event_listener', ['event' => DoctrineEvents::onFlush])
        ->tag('doctrine.event_listener', ['event' => DoctrineEvents::postFlush])
        ->tag('kernel.reset', ['method' => 'reset']);
    $services->alias(UploadableFileDeletionListener::class, 'silverback.api_components.doctrine.event_listener.uploadable_file_deletion');

    $services
        ->set('silverback.api_components.serializer.mapping_loader.uploadable')
        ->class(UploadableLoader::class)
        ->args(
            [
                new Reference(UploadableAttributeReader::class),
            ]
        );
    $services->alias(UploadableLoader::class, 'silverback.api_components.serializer.mapping_loader.uploadable');

    $services
        ->set('silverback.api_components.api_platform.metadata.resource.uploadable_factory')
        ->class(UploadableResourceMetadataCollectionFactory::class)
        ->decorate('api_platform.metadata.resource.metadata_collection_factory')
        ->args(
            [
                new Reference('silverback.api_components.api_platform.metadata.resource.uploadable_factory.inner'),
                new Reference(UploadableAttributeReader::class),
                new Reference('api_platform.path_segment_name_generator'),
            ]
        )
        ->autoconfigure(false);
    $services->alias(UploadableResourceMetadataCollectionFactory::class, 'silverback.api_components.api_platform.metadata.resource.uploadable_factory');

    $services
        ->set('silverback.api_components.security.user_checker')
        ->class(UserChecker::class)
        ->args(
            [
                '',
            ]
        );
    $services->alias(UserChecker::class, 'silverback.api_components.security.user_checker');

    $services
        ->set('silverback.api_components.serializer.context_builder.user')
        ->class(UserContextBuilder::class)
        ->decorate('api_platform.serializer.context_builder')
        ->args(
            [
                new Reference('silverback.api_components.serializer.context_builder.user.inner'),
                new Reference(AuthorizationCheckerInterface::class),
            ]
        )
        ->autoconfigure(false);
    $services->alias(UserContextBuilder::class, 'silverback.api_components.serializer.context_builder.user');

    $services
        ->set('silverback.api_components.command.user_create')
        ->class(UserCreateCommand::class)
        ->tag('console.command')
        ->args(
            [
                new Reference(UserFactory::class),
                new Reference('validator'),
            ]
        );
    $services->alias(UserCreateCommand::class, 'silverback.api_components.command.user_create');

    $services->set('silverback.api_components.command.generate_fixtures', GenerateFixturesCommand::class)
        ->tag('console.command')
        ->args([
            new Reference('silverback.api_components.fixture.scaffold_generator'),
            new Reference('silverback.api_components.fixture.asset_store_factory'),
        ]);

    $services->alias(GenerateFixturesCommand::class, 'silverback.api_components.command.generate_fixtures');

    $services->set('silverback.api_components.command.prune_fixture_assets', PruneFixtureAssetsCommand::class)
        ->tag('console.command')
        ->args([
            new Reference('silverback.api_components.fixture.asset_store_factory'),
        ]);

    $services->alias(PruneFixtureAssetsCommand::class, 'silverback.api_components.command.prune_fixture_assets');

    $services->set('silverback.api_components.command.delete_stored_files', DeleteStoredFilesCommand::class)
        ->tag('console.command')
        ->args([
            new Reference(FilesystemProvider::class),
        ]);

    $services->alias(DeleteStoredFilesCommand::class, 'silverback.api_components.command.delete_stored_files');

    $services
        ->set(UserStateProvider::class)
        ->args(
            [
                new Reference('silverback.repository.user'),
                new Reference(Security::class),
            ]
        )
        ->autoconfigure(false)
        ->tag('api_platform.state_provider');
    $services->alias('silverback.api_components.api_platform.state_provider.user', UserStateProvider::class);

    $services
        ->set('silverback.api_components.factory.user.mailer.user_enabled_email')
        ->class(UserEnabledEmailFactory::class)
        ->parent(AbstractUserEmailFactory::class)
        ->tag('kernel.reset', ['method' => 'reset']);
    $services->alias(UserEnabledEmailFactory::class, 'silverback.api_components.factory.user.mailer.user_enabled_email');

    $services
        ->set('silverback.api_components.helper.user.write_notifier')
        ->class(UserWriteNotifier::class)
        ->args(
            [
                new Reference(UserMailer::class),
            ]
        );
    $services->alias(UserWriteNotifier::class, 'silverback.api_components.helper.user.write_notifier');

    $services
        ->set('silverback.api_components.api_platform.state_processor.user_notification')
        ->class(UserNotificationStateProcessor::class)
        ->decorate('api_platform.state_processor.locator', null, 15)
        ->args(
            [
                new Reference('silverback.api_components.api_platform.state_processor.user_notification.inner'),
                new Reference(UserWriteNotifier::class),
            ]
        );
    $services->alias(UserNotificationStateProcessor::class, 'silverback.api_components.api_platform.state_processor.user_notification');

    $services
        ->set('silverback.api_components.api_platform.state_processor.user_password')
        ->class(UserPasswordStateProcessor::class)
        ->decorate('api_platform.state_processor.locator', null, 16)
        ->args(
            [
                new Reference('silverback.api_components.api_platform.state_processor.user_password.inner'),
                new Reference(UserDataProcessor::class),
            ]
        );
    $services->alias(UserPasswordStateProcessor::class, 'silverback.api_components.api_platform.state_processor.user_password');

    $services
        ->set('silverback.api_components.api_platform.state_processor.account_change_step_up')
        ->class(AccountChangeStepUpStateProcessor::class)
        ->decorate('api_platform.state_processor.locator', null, 14)
        ->args(
            [
                '$decorated' => new Reference('silverback.api_components.api_platform.state_processor.account_change_step_up.inner'),
                '$factor' => new Reference(AccountChangeFactor::class),
            ]
        );
    $services->alias(AccountChangeStepUpStateProcessor::class, 'silverback.api_components.api_platform.state_processor.account_change_step_up');

    $services
        ->set('silverback.api_components.helper.user.active_super_admins')
        ->class(ActiveSuperAdmins::class)
        ->args(
            [
                new Reference('silverback.repository.user'),
                new Reference(RoleHierarchyInterface::class),
            ]
        );
    $services->alias(ActiveSuperAdmins::class, 'silverback.api_components.helper.user.active_super_admins');

    $services->set(AttemptCountRepository::class)->args([new Reference('doctrine')])->tag('doctrine.repository_service');
    $services->alias('silverback.api_components.repository.attempt_count', AttemptCountRepository::class);
    $services->set('silverback.api_components.security.attempt_counter', AttemptCounter::class)->args([new Reference('silverback.api_components.repository.attempt_count'), new Reference('clock')]);
    $services->alias(AttemptCounter::class, 'silverback.api_components.security.attempt_counter');
    $services->set('silverback.api_components.security.attempt_limiter', AttemptLimiter::class)
        ->args([
            '$counter' => new Reference('silverback.api_components.security.attempt_counter'),
            '$clock' => new Reference('clock'),
            '$logger' => new Reference('logger', ContainerInterface::NULL_ON_INVALID_REFERENCE),
        ]);
    $services->alias(AttemptLimiter::class, 'silverback.api_components.security.attempt_limiter');

    $services
        ->set('silverback.api_components.api_platform.state_processor.last_super_admin')
        ->class(LastSuperAdminStateProcessor::class)
        ->decorate('api_platform.state_processor.locator', null, 17)
        ->args(
            [
                new Reference('silverback.api_components.api_platform.state_processor.last_super_admin.inner'),
                new Reference(ManagerRegistry::class),
                new Reference('silverback.api_components.helper.user.active_super_admins'),
            ]
        );
    $services->alias(LastSuperAdminStateProcessor::class, 'silverback.api_components.api_platform.state_processor.last_super_admin');

    $services
        ->set('silverback.api_components.factory.user')
        ->class(UserFactory::class)
        ->args(
            [
                new Reference(EntityManagerInterface::class),
                new Reference(ValidatorInterface::class),
                new Reference('silverback.repository.user'),
                new Reference('silverback.helper.timestamped_data_persister'),
                new Reference(UserPasswordHasherInterface::class),
                '',
            ]
        );
    $services->alias(UserFactory::class, 'silverback.api_components.factory.user');

    $services
        ->set('silverback.api_components.form.user_login_type')
        ->class(UserLoginType::class)
        ->args([new Reference(RouterInterface::class)])
        ->tag('form.type');
    $services->alias(UserLoginType::class, 'silverback.api_components.form.user_login_type');

    $services
        ->set('silverback.api_components.helper.user.mailer')
        ->class(UserMailer::class)
        ->args(
            [
                new Reference(MailerInterface::class),
                service_locator([
                    PasswordResetEmailFactory::class => new Reference(PasswordResetEmailFactory::class),
                    ChangeEmailConfirmationEmailFactory::class => new Reference(ChangeEmailConfirmationEmailFactory::class),
                    ChangeEmailNoticeEmailFactory::class => new Reference(ChangeEmailNoticeEmailFactory::class),
                    TwoFactorResetEmailFactory::class => new Reference(TwoFactorResetEmailFactory::class),
                    TwoFactorBlockedEmailFactory::class => new Reference(TwoFactorBlockedEmailFactory::class),
                    SsoAccountLinkedEmailFactory::class => new Reference(SsoAccountLinkedEmailFactory::class),
                    SsoAccountUnlinkedEmailFactory::class => new Reference(SsoAccountUnlinkedEmailFactory::class),
                    WelcomeEmailFactory::class => new Reference(WelcomeEmailFactory::class),
                    UserEnabledEmailFactory::class => new Reference(UserEnabledEmailFactory::class),
                    UsernameChangedEmailFactory::class => new Reference(UsernameChangedEmailFactory::class),
                    PasswordChangedEmailFactory::class => new Reference(PasswordChangedEmailFactory::class),
                    VerifyEmailFactory::class => new Reference(VerifyEmailFactory::class),
                    'doctrine.orm.entity_manager' => new Reference('doctrine.orm.entity_manager'),
                    'logger' => new Reference('logger', ContainerInterface::IGNORE_ON_INVALID_REFERENCE),
                ]),
                '',
            ]
        );
    $services->alias(UserMailer::class, 'silverback.api_components.helper.user.mailer');

    $services
        ->set('silverback.api_components.factory.user.mailer.username_changed_email')
        ->class(UsernameChangedEmailFactory::class)
        ->parent(AbstractUserEmailFactory::class)
        ->tag('kernel.reset', ['method' => 'reset']);
    $services->alias(UsernameChangedEmailFactory::class, 'silverback.api_components.factory.user.mailer.username_changed_email');

    $services
        ->set('silverback.api_components.helper.user.data_processor')
        ->class(UserDataProcessor::class)
        ->args(
            [
                new Reference(UserPasswordHasherInterface::class),
                new Reference('silverback.repository.user'),
                new Reference(PasswordHasherFactoryInterface::class),
                '',
                '',
                '',
                86400,
                300,
                300,
            ]
        );
    $services->alias(UserDataProcessor::class, 'silverback.api_components.helper.user.data_processor');

    $services
        ->set('silverback.api_components.validator.user_password')
        ->class(UserPasswordValidator::class)
        ->args([
            new Reference(TokenStorageInterface::class),
            new Reference(PasswordHasherFactoryInterface::class),
            new Reference('silverback.repository.user'),
            new Reference('silverback.api_components.sso.proof'),
        ])
        ->decorate('security.validator.user_password');
    $services->alias(UserPasswordValidator::class, 'silverback.api_components.validator.user_password');

    $services
        ->set('silverback.api_components.event_listener.form.user_register')
        ->class(UserRegisterListener::class)
        ->parent(EntityPersistFormListener::class)
        ->tag('kernel.event_listener', ['event' => FormSuccessEvent::class]);
    $services->alias(UserRegisterListener::class, 'silverback.api_components.event_listener.form.user_register');

    $services
        ->set('silverback.api_components.form.user_register_type')
        ->class(UserRegisterType::class)
        ->args(
            [
                '',
            ]
        )
        ->tag('form.type');
    $services->alias(UserRegisterType::class, 'silverback.api_components.form.user_register_type');

    $services
        ->set(UserRepositoryInterface::class)
        ->class(UserRepository::class)
        ->args(
            [
                new Reference(ManagerRegistry::class),
                '',
                '',
                '',
            ]
        )
        ->tag('doctrine.repository_service');
    $services->alias('silverback.repository.user', UserRepositoryInterface::class);

    $services
        ->set('silverback.api_components.api_platform.metadata.resource.user_factory')
        ->class(UserResourceMetadataCollectionFactory::class)
        ->decorate('api_platform.metadata.resource.metadata_collection_factory')
        ->args(
            [
                new Reference('silverback.api_components.api_platform.metadata.resource.user_factory.inner'),
            ]
        );
    $services->alias(UserResourceMetadataCollectionFactory::class, 'silverback.api_components.api_platform.metadata.resource.user_factory');

    $services
        ->set('silverback.api_components.api_platform.metadata.resource.content_write_security_factory')
        ->class(ContentWriteSecurityResourceMetadataCollectionFactory::class)
        ->decorate('api_platform.metadata.resource.metadata_collection_factory', null, -1)
        ->args(
            [
                new Reference('silverback.api_components.api_platform.metadata.resource.content_write_security_factory.inner'),
                new Reference(PublishableAttributeReader::class),
            ]
        );
    $services->alias(ContentWriteSecurityResourceMetadataCollectionFactory::class, 'silverback.api_components.api_platform.metadata.resource.content_write_security_factory');

    $services
        ->set('silverback.api_components.api_platform.metadata.resource.enabled_components_factory')
        ->class(EnabledComponentsResourceNameCollectionFactory::class)
        ->decorate('api_platform.metadata.resource.name_collection_factory', null, -5)
        ->args([new Reference('silverback.api_components.api_platform.metadata.resource.enabled_components_factory.inner')]);
    $services->alias(EnabledComponentsResourceNameCollectionFactory::class, 'silverback.api_components.api_platform.metadata.resource.enabled_components_factory');

    $services
        ->set(VerifyEmailAddressAction::class)
        ->public()
        ->args(
            [
                new Reference(EmailAddressManager::class),
            ]
        )
        ->tag('controller.service_arguments');
    $services->alias('silverback.api_components.action.user.verify_email_address', VerifyEmailAddressAction::class)->public();

    $services
        ->set(ResendVerifyEmailAddressAction::class)
        ->public()
        ->args([
            new Reference(UserMailer::class),
            new Reference(UserDataProcessor::class),
            new Reference(EntityManagerInterface::class),
            new Reference('silverback.api_components.security.email_request_limiter'),
        ])
        ->tag('controller.service_arguments');
    $services->alias('silverback.api_components.action.user.resend_verify_email_address', ResendVerifyEmailAddressAction::class)->public();

    $services
        ->set(ResendVerifyNewEmailAddressAction::class)
        ->public()
        ->args([
            new Reference(UserMailer::class),
            new Reference(UserDataProcessor::class),
            new Reference(EntityManagerInterface::class),
            new Reference('silverback.api_components.security.email_request_limiter'),
        ])
        ->tag('controller.service_arguments');
    $services->alias('silverback.api_components.action.user.resend_verify_new_email_address', ResendVerifyNewEmailAddressAction::class)->public();

    $services
        ->set('silverback.api_components.factory.user.mailer.verify_email')
        ->class(VerifyEmailFactory::class)
        ->parent(AbstractUserEmailFactory::class)
        ->tag('kernel.reset', ['method' => 'reset']);
    $services->alias(VerifyEmailFactory::class, 'silverback.api_components.factory.user.mailer.verify_email');

    $services
        ->set('silverback.api_components.factory.user.mailer.welcome_email')
        ->class(WelcomeEmailFactory::class)
        ->parent(AbstractUserEmailFactory::class)
        ->tag('kernel.reset', ['method' => 'reset']);
    $services->alias(WelcomeEmailFactory::class, 'silverback.api_components.factory.user.mailer.welcome_email');

    $services
        ->set('silverback.metadata_factory.page_data')
        ->class(PageDataMetadataFactory::class)
        ->args(
            [
                new Reference('doctrine'),
                new Reference('api_platform.metadata.resource.metadata_collection_factory'),
            ]
        );

    $services
        ->alias(PageDataMetadataFactoryInterface::class, 'silverback.metadata_factory.page_data');

    $services
        ->set('silverback.metadata_factory.page_data.cached')
        ->decorate('silverback.metadata_factory.page_data')
        ->class(CachedPageDataMetadataFactory::class)
        ->args(
            [
                new Reference('api_platform.cache.metadata.resource'),
                new Reference('silverback.metadata_factory.page_data.cached.inner'),
            ]
        );

    $services
        ->set('silverback.metadata.api.component_resource_metadata_factory')
        ->class(ComponentResourceMetadataFactory::class)
        ->decorate('api_platform.metadata.resource.metadata_collection_factory')
        ->args(
            [
                new Reference('silverback.metadata.api.component_resource_metadata_factory.inner'),
                new Reference('api_platform.path_segment_name_generator'),
            ]
        );
    $services->alias(ComponentResourceMetadataFactory::class, 'silverback.metadata.api.component_resource_metadata_factory');

    $services
        ->set('silverback.metadata_factory.component_usage')
        ->class(ComponentUsageMetadataFactory::class)
        ->args(
            [
                new Reference('silverback.doctrine.repository.component_position'),
                new Reference(PageDataProvider::class),
                new Reference(PublishableStatusChecker::class),
                new Reference('doctrine'),
                new Reference('silverback.api_components.helper.component_usage_locator'),
                new Reference('silverback.api_components.helper.component_relations'),
            ]
        );

    $services
        ->set('silverback.api_components.helper.component_relations')
        ->class(ComponentRelations::class)
        ->args(
            [
                new Reference('doctrine'),
                new Reference(PublishableAttributeReader::class),
            ]
        );
    $services->alias(ComponentRelations::class, 'silverback.api_components.helper.component_relations');

    $services
        ->set('silverback.api_components.helper.component_placements')
        ->class(ComponentPlacements::class)
        ->args(
            [
                new Reference('doctrine'),
                new Reference('silverback.api_components.helper.component_relations'),
                new Reference(PageDataProvider::class),
            ]
        );
    $services->alias(ComponentPlacements::class, 'silverback.api_components.helper.component_placements');

    $services
        ->set('silverback.api_components.helper.component_usage_locator')
        ->class(ComponentUsageLocator::class)
        ->args(
            [
                new Reference('doctrine'),
                new Reference('silverback.api_components.helper.component_relations'),
                new Reference('api_platform.iri_converter'),
            ]
        );
    $services->alias(ComponentUsageLocator::class, 'silverback.api_components.helper.component_usage_locator');

    $services
        ->set('silverback.api_components.api_platform.state_provider.component_usage')
        ->class(ComponentUsageStateProvider::class)
        ->decorate('api_platform.state_provider.read', null, -40)
        ->args(
            [
                new Reference('silverback.api_components.api_platform.state_provider.component_usage.inner'),
                new Reference('silverback.metadata_factory.component_usage'),
            ]
        );
    $services->alias(ComponentUsageStateProvider::class, 'silverback.api_components.api_platform.state_provider.component_usage');

    $services
        ->set(ComponentPositionRepository::class)
        ->args(
            [
                new Reference(ManagerRegistry::class),
            ]
        )
        ->tag('doctrine.repository_service');
    $services->alias('silverback.doctrine.repository.component_position', ComponentPositionRepository::class);

    $services
        ->set(ComponentGroupRepository::class)
        ->args(
            [
                new Reference(ManagerRegistry::class),
            ]
        )
        ->tag('doctrine.repository_service');
    $services->alias('silverback.doctrine.repository.component_group', ComponentGroupRepository::class);

    $services
        ->set('silverback.api_components.api_platform.state_processor.deleted_resource')
        ->class(DeletedResourceStateProcessor::class)
        ->decorate('api_platform.state_processor.locator', null, 30)
        ->args(
            [
                new Reference('silverback.api_components.api_platform.state_processor.deleted_resource.inner'),
                new Reference('silverback.helper.orphaned_resource_helper'),
            ]
        );
    $services->alias(DeletedResourceStateProcessor::class, 'silverback.api_components.api_platform.state_processor.deleted_resource');

    $services
        ->set('silverback.helper.orphaned_resource_helper')
        ->class(OrphanedResourceHelper::class)
        ->args(
            [
                new Reference('silverback.metadata_factory.page_data'),
                new Reference('silverback.metadata_factory.component_usage'),
                new Reference(ManagerRegistry::class),
                new Reference('silverback.api_components.attribute_reader.publishable'),
                new Reference('silverback.api_components.data_provider.page_data'),
            ]
        );

    $services
        ->set('silverback.event_listener.api.position_remove')
        ->class(ComponentPositionEventListener::class)
        ->tag('kernel.event_listener', ['event' => ResponseEvent::class, 'priority' => EventPriorities::POST_RESPOND, 'method' => 'onPostRespond']);

    $services
        ->set('silverback.api_components.api_platform.state_processor.component_position_removal')
        ->class(ComponentPositionRemovalStateProcessor::class)
        ->decorate('api_platform.state_processor.locator', null, 40)
        ->args(
            [
                new Reference('silverback.api_components.api_platform.state_processor.component_position_removal.inner'),
                new Reference(ManagerRegistry::class),
                new Reference(PublishableStatusChecker::class),
            ]
        );
    $services->alias(ComponentPositionRemovalStateProcessor::class, 'silverback.api_components.api_platform.state_processor.component_position_removal');

    $services
        ->set('silverback.api_components.api_platform.state_processor.component_position_placement')
        ->class(ComponentPositionPlacementStateProcessor::class)
        ->decorate('api_platform.state_processor.locator', null, 60)
        ->args(
            [
                new Reference('silverback.api_components.api_platform.state_processor.component_position_placement.inner'),
                new Reference('silverback.api_components.helper.component_position_placer'),
            ]
        );
    $services->alias(ComponentPositionPlacementStateProcessor::class, 'silverback.api_components.api_platform.state_processor.component_position_placement');

    $services
        ->set('silverback.api_components.event_listener.api.cache_headers')
        ->class(CacheHeadersEventListener::class)
        ->args(
            [
                '$tokenStorage' => new Reference(TokenStorageInterface::class),
                '$routeRepository' => new Reference('silverback.doctrine.repository.route'),
                '$responseExpiry' => new Reference(ResponseExpiry::class),
                '$scheduledExpiryResourceClasses' => [],
            ]
        )
        ->tag('kernel.event_listener', ['event' => ResponseEvent::class, 'priority' => EventPriorities::POST_RESPOND - 1, 'method' => 'onPostRespond']);
    $services->alias(CacheHeadersEventListener::class, 'silverback.api_components.event_listener.api.cache_headers');

    $services
        ->set('silverback.metadata_provider.page_data')
        ->class(PageDataMetadataProvider::class)
        ->args([
            new Reference('api_platform.metadata.resource.name_collection_factory'),
            new Reference('silverback.metadata_factory.page_data'),
        ]);

    $services
        ->set(PageDataMetadataStateProvider::class)
        ->args(
            [
                new Reference('silverback.metadata_factory.page_data'),
                new Reference('silverback.metadata_provider.page_data'),
            ]
        )
        ->autoconfigure(false)
        ->tag('api_platform.state_provider');
    $services->alias('silverback.api_components.api_platform.state_provider.page_data_metadata', PageDataMetadataStateProvider::class);

    $services
        ->set('silverback.api_components.helper.sub_request_kernel')
        ->class(SubRequestKernel::class)
        ->args([
            new Reference('http_kernel'),
            new Reference('debug.stopwatch', ContainerInterface::NULL_ON_INVALID_REFERENCE),
        ]);
    $services->alias(SubRequestKernel::class, 'silverback.api_components.helper.sub_request_kernel');

    $services
        ->set('silverback.api_components.helper.access_controlled_kernel')
        ->class(AccessControlledKernel::class)
        ->autoconfigure(false)
        ->args([
            '$kernel' => new Reference('http_kernel'),
            '$accessListener' => new Reference('security.access_listener'),
        ]);

    $services
        ->set('silverback.api_components.helper.access_controlled_sub_request_kernel')
        ->class(SubRequestKernel::class)
        ->autoconfigure(false)
        ->args([
            '$httpKernel' => new Reference('silverback.api_components.helper.access_controlled_kernel'),
            '$stopwatch' => new Reference('debug.stopwatch', ContainerInterface::NULL_ON_INVALID_REFERENCE),
        ]);

    $services
        ->set('silverback.security.voter.component_voter')
        ->class(ComponentVoter::class)
        ->args([
            new Reference(PageDataProvider::class),
            new Reference('api_platform.iri_converter'),
            new Reference(SubRequestKernel::class),
            new Reference('request_stack'),
            new Reference(PublishableStatusChecker::class),
            new Reference('doctrine'),
            new Reference(RouteReachabilityResolver::class),
            new Reference('silverback.api_components.helper.component_placements'),
            new Reference('api_platform.security.resource_access_checker'),
        ])
        ->tag('security.voter');
    $services->alias(ComponentVoter::class, 'silverback.security.voter.component_voter');

    $services
        ->set('silverback.hydra.normalizer.versioned_documentation')
        ->class(VersionedDocumentationNormalizer::class)
        ->decorate('api_platform.hydra.normalizer.documentation')
        ->args([
            new Reference('silverback.hydra.normalizer.versioned_documentation.inner'),
            new Reference(ResourceNameCollectionFactoryInterface::class),
            new Reference(ResourceMetadataCollectionFactoryInterface::class),
            new Reference(ExplicitAllowOnlyAttributeReader::class),
            new Reference(RoutePrefixAttributeReader::class),
        ]);

    $services
        ->set('silverback.api_components.api_platform.uuid_uri_variable_transformer')
        ->class(UuidUriVariableTransformer::class)
        ->decorate('api_platform.ramsey_uuid.uri_variables.transformer.uuid')
        ->args(
            [
                new Reference('silverback.api_components.api_platform.uuid_uri_variable_transformer.inner'),
            ]
        );
    $services->alias(UuidUriVariableTransformer::class, 'silverback.api_components.api_platform.uuid_uri_variable_transformer');

    $services
        ->set('silverback.api_components.api_platform.iri_converter')
        ->class(IriConverter::class)
        ->decorate('api_platform.iri_converter')
        ->args([
            new Reference('silverback.api_components.api_platform.iri_converter.inner'),
            new Reference('api_platform.metadata.resource.metadata_collection_factory'),
        ]);
    $services->alias('silverback.iri_converter', 'silverback.api_components.api_platform.iri_converter');
    $services->alias(IriConverter::class, 'silverback.api_components.api_platform.iri_converter');
    $services->alias(IriConverterInterface::class, 'silverback.api_components.api_platform.iri_converter');

    $services
        ->set('silverback.api_components.mercure.iri_converter')
        ->class(MercureIriConverter::class)
        ->args([
            new Reference('api_platform.iri_converter'),
            new Reference(PublishableStatusChecker::class),
        ]);
    $services->alias(MercureIriConverter::class, 'silverback.api_components.mercure.iri_converter');

    $services
        ->set('silverback.api_components.doctrine.event_listener.sqlite_foreign_key_enabler')
        ->class(SqlLiteForeignKeyEnabler::class)
        ->tag('doctrine.event_listener', ['event' => DoctrineEvents::preFlush]);
    $services->alias(SqlLiteForeignKeyEnabler::class, 'silverback.api_components.doctrine.event_listener.sqlite_foreign_key_enabler');

    $services
        ->set('silverback.api_components.event_listener.doctrine.propagate_updates_listener')
        ->class(PropagateUpdatesListener::class)
        ->args([
            new Reference('api_platform.iri_converter'),
            new Reference(ManagerRegistry::class),
            new TaggedIteratorArgument('cwa_api.resource_changed_propagator'),
            new Reference('api_platform.resource_class_resolver'),
            new Reference(PageDataProvider::class),
            new Reference('silverback.doctrine.repository.component_position'),
            new Reference(CwaCollectorData::class, ContainerInterface::NULL_ON_INVALID_REFERENCE),
            new Reference('silverback.api_components.event_listener.console.fixture_load'),
            new Reference(PublishableAttributeReader::class),
            new Reference('silverback.api_components.helper.link_holders'),
        ])
        ->tag('doctrine.event_listener', ['event' => DoctrineEvents::onFlush])
        ->tag('doctrine.event_listener', ['event' => DoctrineEvents::postFlush])
        ->tag('kernel.reset', ['method' => 'reset']);
    $services->alias(PropagateUpdatesListener::class, 'silverback.api_components.event_listener.doctrine.propagate_updates_listener');

    $services
        ->set('silverback.api_components.helper.link_holders')
        ->class(LinkHolders::class);
    $services->alias(LinkHolders::class, 'silverback.api_components.helper.link_holders');

    $services
        ->set('silverback.api_components.fixture.cwa_fixture_builder')
        ->class(CwaFixtureBuilder::class)
        ->args([
            new Reference(TimestampedDataPersister::class),
            new Reference(RouteGeneratorInterface::class),
            new Reference(IriConverterInterface::class),
            new Reference(UploadableFileManager::class),
            new Reference(UploadableAttributeReader::class),
            new Reference('logger', ContainerInterface::NULL_ON_INVALID_REFERENCE),
            new Reference('silverback.api_components.event_listener.console.console_output'),
            new Reference(PublishableAttributeReader::class),
            new Reference('silverback.api_components.fixture.asset_loader'),
        ])
        ->tag('kernel.reset', ['method' => 'reset']);
    $services->alias(CwaFixtureBuilder::class, 'silverback.api_components.fixture.cwa_fixture_builder');

    $services
        ->set('silverback.api_components.fixture.asset_store_factory')
        ->class(FixtureAssetStoreFactory::class)
        ->autoconfigure(false)
        ->args([
            '$filesystemProvider' => new Reference(FilesystemProvider::class),
        ]);
    $services->alias(FixtureAssetStoreFactory::class, 'silverback.api_components.fixture.asset_store_factory');

    $services
        ->set('silverback.api_components.fixture.asset_loader')
        ->class(FixtureAssetLoader::class)
        ->autoconfigure(false)
        ->args([
            new Reference('silverback.api_components.fixture.asset_store_factory'),
        ])
        ->tag('kernel.reset', ['method' => 'reset']);
    $services->alias(FixtureAssetLoader::class, 'silverback.api_components.fixture.asset_loader');

    $services
        ->set('silverback.api_components.fixture.scaffold_generator')
        ->class(ScaffoldGenerator::class)
        ->autoconfigure(false)
        ->args([
            new Reference(ManagerRegistry::class),
            new Reference(IriConverterInterface::class),
            new Reference(UploadableAttributeReader::class),
            new Reference(PublishableAttributeReader::class),
            new Reference(TimestampedAttributeReader::class),
            new Reference(FilesystemProvider::class),
        ]);
    $services->alias(ScaffoldGenerator::class, 'silverback.api_components.fixture.scaffold_generator');

    $services
        ->set('silverback.api_components.event_listener.console.console_output')
        ->class(ConsoleOutputListener::class)
        ->autoconfigure(false)
        ->tag('kernel.event_listener', ['event' => ConsoleEvents::COMMAND, 'method' => 'onConsoleCommand'])
        ->tag('kernel.event_listener', ['event' => ConsoleEvents::TERMINATE, 'method' => 'onConsoleTerminate'])
        ->tag('kernel.reset', ['method' => 'reset']);
    $services->alias(ConsoleOutputListener::class, 'silverback.api_components.event_listener.console.console_output');

    $services
        ->set('silverback.api_components.event_listener.console.fixture_load')
        ->class(FixtureLoadListener::class)
        ->autoconfigure(false)
        ->args([
            '$httpCachePurgeAll' => new Reference('silverback.api_components.http_cache.purge_all', ContainerInterface::NULL_ON_INVALID_REFERENCE),
            '$imagineEnabled' => false,
            '$logger' => new Reference('logger', ContainerInterface::NULL_ON_INVALID_REFERENCE),
        ])
        ->tag('kernel.event_listener', ['event' => ConsoleEvents::COMMAND, 'method' => 'onConsoleCommand'])
        ->tag('kernel.event_listener', ['event' => ConsoleEvents::TERMINATE, 'method' => 'onConsoleTerminate'])
        ->tag('kernel.reset', ['method' => 'reset']);
    $services->alias(FixtureLoadListener::class, 'silverback.api_components.event_listener.console.fixture_load');

    $services
        ->set('silverback.api_components.fixture.html_content_placeholder')
        ->class(HtmlContentPlaceholder::class)
        ->public();
    $services->alias(HtmlContentPlaceholder::class, 'silverback.api_components.fixture.html_content_placeholder');

    $services
        ->set('silverback.api_components.uploadable.url_generator.api')
        ->class(ApiUrlGenerator::class)
        ->args([
            new Reference(IriConverterInterface::class),
            new Reference(UrlHelper::class),
        ])
        ->tag(UploadableUrlGeneratorInterface::TAG, ['alias' => 'api']);

    $services
        ->set('silverback.api_components.uploadable.url_generator.public')
        ->class(PublicUrlGenerator::class)
        ->tag(UploadableUrlGeneratorInterface::TAG, ['alias' => 'public']);

    $services
        ->set('silverback.api_components.uploadable.url_generator.temporary')
        ->class(TemporaryUrlGenerator::class)
        ->tag(UploadableUrlGeneratorInterface::TAG, ['alias' => 'temporary']);

    $services
        ->set('silverback.api_components.data_collector.data')
        ->class(CwaCollectorData::class)
        ->tag('kernel.reset', ['method' => 'reset']);
    $services->alias(CwaCollectorData::class, 'silverback.api_components.data_collector.data');

    $services
        ->set('silverback.api_components.data_collector')
        ->class(CwaDataCollector::class)
        ->args([new Reference(CwaCollectorData::class, ContainerInterface::NULL_ON_INVALID_REFERENCE)])
        ->tag('data_collector', [
            'template' => '@CwaApi/Collector/cwa.html.twig',
            'id' => 'cwa',
        ]);
    $services->alias(CwaDataCollector::class, 'silverback.api_components.data_collector');
};
