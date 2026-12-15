<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\DependencyInjection;

use Composer\InstalledVersions;
use Doctrine\Persistence\ManagerRegistry;
use Ramsey\Uuid\Doctrine\UuidType;
use Silverback\ApiComponentsBundle\Action\ChangeHistory\ChangeHistoryRouteLoader;
use Silverback\ApiComponentsBundle\Action\Privacy\UserDeletionAction;
use Silverback\ApiComponentsBundle\Action\Session\SignOutEverywhereAction;
use Silverback\ApiComponentsBundle\Action\Sso\SsoRouteLoader;
use Silverback\ApiComponentsBundle\Action\TwoFactor\ManageAction;
use Silverback\ApiComponentsBundle\ApiPlatform\Metadata\Resource\ContentWriteSecurityResourceMetadataCollectionFactory;
use Silverback\ApiComponentsBundle\ApiPlatform\Metadata\Resource\EnabledComponentsResourceNameCollectionFactory;
use Silverback\ApiComponentsBundle\ApiPlatform\Metadata\Resource\RoutableResourceMetadataCollectionFactory;
use Silverback\ApiComponentsBundle\AttributeReader\UploadableAttributeReader;
use Silverback\ApiComponentsBundle\Command\ImagineGenerateCommand;
use Silverback\ApiComponentsBundle\DataProcessor\StateProcessor\RealtimeEventStateProcessor;
use Silverback\ApiComponentsBundle\DependencyInjection\CompilerPass\McpCompilerPass;
use Silverback\ApiComponentsBundle\DependencyInjection\CompilerPass\PublishableAwareHubCompilerPass;
use Silverback\ApiComponentsBundle\DependencyInjection\CompilerPass\RefreshTokenStorageCompilerPass;
use Silverback\ApiComponentsBundle\Doctrine\Extension\ORM\RoutableExtension;
use Silverback\ApiComponentsBundle\Doctrine\Extension\ORM\RouteExtension;
use Silverback\ApiComponentsBundle\Doctrine\Extension\ORM\TablePrefixExtension;
use Silverback\ApiComponentsBundle\Entity\Component\Collection;
use Silverback\ApiComponentsBundle\Entity\Component\Form;
use Silverback\ApiComponentsBundle\Event\FormSuccessEvent;
use Silverback\ApiComponentsBundle\EventListener\Console\FixtureLoadListener;
use Silverback\ApiComponentsBundle\EventListener\Form\FormSuccessEventListenerInterface;
use Silverback\ApiComponentsBundle\EventListener\Mailer\MessageEventListener;
use Silverback\ApiComponentsBundle\Exception\ApiPlatformAuthenticationException;
use Silverback\ApiComponentsBundle\Exception\HttpCacheFlushFailedException;
use Silverback\ApiComponentsBundle\Exception\HttpCachePurgeFailedException;
use Silverback\ApiComponentsBundle\Exception\UnparseableRequestHeaderException;
use Silverback\ApiComponentsBundle\Exception\UserDisabledException;
use Silverback\ApiComponentsBundle\Factory\OrphanedResource\OrphanedResourcesChangedEmailFactory;
use Silverback\ApiComponentsBundle\Factory\Uploadable\MediaObjectFactory;
use Silverback\ApiComponentsBundle\Factory\User\Mailer\ChangeEmailConfirmationEmailFactory;
use Silverback\ApiComponentsBundle\Factory\User\Mailer\ChangeEmailNoticeEmailFactory;
use Silverback\ApiComponentsBundle\Factory\User\Mailer\PasswordChangedEmailFactory;
use Silverback\ApiComponentsBundle\Factory\User\Mailer\PasswordResetEmailFactory;
use Silverback\ApiComponentsBundle\Factory\User\Mailer\SsoAccountLinkedEmailFactory;
use Silverback\ApiComponentsBundle\Factory\User\Mailer\SsoAccountUnlinkedEmailFactory;
use Silverback\ApiComponentsBundle\Factory\User\Mailer\TwoFactorBlockedEmailFactory;
use Silverback\ApiComponentsBundle\Factory\User\Mailer\TwoFactorResetEmailFactory;
use Silverback\ApiComponentsBundle\Factory\User\Mailer\UserEnabledEmailFactory;
use Silverback\ApiComponentsBundle\Factory\User\Mailer\UsernameChangedEmailFactory;
use Silverback\ApiComponentsBundle\Factory\User\Mailer\VerifyEmailFactory;
use Silverback\ApiComponentsBundle\Factory\User\Mailer\WelcomeEmailFactory;
use Silverback\ApiComponentsBundle\Factory\User\UserFactory;
use Silverback\ApiComponentsBundle\Fixture\AbstractCwaScaffold;
use Silverback\ApiComponentsBundle\Fixture\Asset\FixtureAssetStoreFactory;
use Silverback\ApiComponentsBundle\Flysystem\FilesystemProvider;
use Silverback\ApiComponentsBundle\Form\FormTypeInterface;
use Silverback\ApiComponentsBundle\Form\Type\User\ChangePasswordType;
use Silverback\ApiComponentsBundle\Form\Type\User\NewEmailAddressType;
use Silverback\ApiComponentsBundle\Form\Type\User\PasswordUpdateType;
use Silverback\ApiComponentsBundle\Form\Type\User\UserRegisterType;
use Silverback\ApiComponentsBundle\Helper\AuditLog\Alert\AuditLogAlerter;
use Silverback\ApiComponentsBundle\Helper\OrphanedFile\OrphanedFileDetector;
use Silverback\ApiComponentsBundle\Helper\OrphanedFile\StoredFileConstraintChecker;
use Silverback\ApiComponentsBundle\Helper\OrphanedResource\OrphanedResourceNotifier;
use Silverback\ApiComponentsBundle\Helper\Publishable\PublishableStatusChecker;
use Silverback\ApiComponentsBundle\Helper\RefererUrlResolver;
use Silverback\ApiComponentsBundle\Helper\Sso\IdToken\IdTokenValidator;
use Silverback\ApiComponentsBundle\Helper\Sso\IdToken\JwksProvider;
use Silverback\ApiComponentsBundle\Helper\Sso\Oidc\OidcDiscovery;
use Silverback\ApiComponentsBundle\Helper\Sso\Provider\GitHubProvider;
use Silverback\ApiComponentsBundle\Helper\Sso\Provider\GoogleProvider;
use Silverback\ApiComponentsBundle\Helper\Sso\Provider\MicrosoftProvider;
use Silverback\ApiComponentsBundle\Helper\Sso\Provider\OAuthHttp;
use Silverback\ApiComponentsBundle\Helper\Sso\Provider\OidcProvider;
use Silverback\ApiComponentsBundle\Helper\Sso\SsoProviders;
use Silverback\ApiComponentsBundle\Helper\Uploadable\FileInfoCacheManager;
use Silverback\ApiComponentsBundle\Helper\Uploadable\ImagineVariantGenerator;
use Silverback\ApiComponentsBundle\Helper\Uploadable\UploadableCacheControl;
use Silverback\ApiComponentsBundle\Helper\Uploadable\UploadableFileManager;
use Silverback\ApiComponentsBundle\Helper\Uploadable\UploadProfiles;
use Silverback\ApiComponentsBundle\Helper\User\ActiveSuperAdmins;
use Silverback\ApiComponentsBundle\Helper\User\UserDataProcessor;
use Silverback\ApiComponentsBundle\Helper\User\UserMailer;
use Silverback\ApiComponentsBundle\HttpCache\ResourceChangedPropagatorInterface;
use Silverback\ApiComponentsBundle\Imagine\FlysystemDataLoader;
use Silverback\ApiComponentsBundle\Imagine\ImagineFilterGenerator;
use Silverback\ApiComponentsBundle\Imagine\PhpMemoryLimit;
use Silverback\ApiComponentsBundle\Mcp\LiveChanges;
use Silverback\ApiComponentsBundle\Mcp\SignIn\SignInRouteLoader;
use Silverback\ApiComponentsBundle\Mercure\MercureAuthorization;
use Silverback\ApiComponentsBundle\Repository\Core\RefreshTokenRepository;
use Silverback\ApiComponentsBundle\Repository\User\UserRepositoryInterface;
use Silverback\ApiComponentsBundle\Security\AdminRoles;
use Silverback\ApiComponentsBundle\Security\ClientAddressResolverInterface;
use Silverback\ApiComponentsBundle\Security\PublishablePermissions;
use Silverback\ApiComponentsBundle\Security\RequestLimiter;
use Silverback\ApiComponentsBundle\Security\UserChecker;
use Silverback\ApiComponentsBundle\Security\Voter\ComponentVoter;
use Silverback\ApiComponentsBundle\Security\Voter\RoutableVoter;
use Silverback\ApiComponentsBundle\Security\Voter\RouteVoter;
use Silverback\ApiComponentsBundle\Security\Voter\SiteConfigParameterVoter;
use Silverback\ApiComponentsBundle\Serializer\Normalizer\MetadataNormalizer;
use Silverback\ApiComponentsBundle\Serializer\Normalizer\RouteNormalizer;
use Silverback\ApiComponentsBundle\Validator\Constraints\UploadedImageValidator;
use Symfony\Bundle\MercureBundle\EventListener\ClearSubscriberCookieOnLogoutListener;
use Symfony\Component\Config\Definition\Processor;
use Symfony\Component\Config\FileLocator;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\DependencyInjection\Extension\Extension;
use Symfony\Component\DependencyInjection\Extension\PrependExtensionInterface;
use Symfony\Component\DependencyInjection\Loader\PhpFileLoader;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\HttpClient\HttpClient;
use Symfony\Component\Mercure\HubInterface;
use Symfony\Component\Security\Http\Event\LogoutEvent;

/**
 * @author Daniel West <daniel@silverback.is>
 */
class SilverbackApiComponentsExtension extends Extension implements PrependExtensionInterface
{
    private const array BUILT_IN_COMPONENTS = ['form' => Form::class, 'collection' => Collection::class];

    /**
     * @throws \Exception
     */
    public function load(array $configs, ContainerBuilder $container): void
    {
        $configuration = new Configuration();
        $config = $this->processConfiguration($configuration, $configs);

        $this->loadServiceConfig($container);
        $container->getDefinition('silverback.api_components.helper.rich_text_cleaner')->setArgument('$imageHosts', [$config['mcp']['api_origin'], self::frontEndOrigin($config), ...$config['mcp']['image_hosts']]);
        if ($config['mcp']['enabled']) {
            (new PhpFileLoader($container, new FileLocator(__DIR__ . '/../Resources/config')))->load('services_mcp.php');
            $container->getDefinition(McpCompilerPass::DNS_REBINDING_HOSTS_ID)->setArgument('$apiOrigin', $config['mcp']['api_origin']);
        }
        $container->setAlias(ClientAddressResolverInterface::SERVICE_ID, $config['client_address_resolver']);
        $this->loadAssistantSignIn($container, $config);
        $this->loadChangeHistory($container, $config);
        $this->loadTwoFactor($container, $config);
        $container->getDefinition('silverback.api_components.audit_log.purger')
            ->setArgument(2, $config['audit_log']['max_age_days'])
            ->setArgument(3, $config['audit_log']['client_address_max_age_days']);
        $container->getDefinition('silverback.api_components.audit_log.reader')->setArgument(2, $config['user']['class_name']);
        $container->getDefinition('silverback.api_components.security.password_policy_validator')
            ->setArgument(0, $config['user']['password_policy']['min_length'])
            ->setArgument(1, $config['user']['password_policy']['not_compromised']);
        $container->getDefinition('silverback.api_components.security.password_policy_action')
            ->setArgument(0, $config['user']['password_policy']['min_length'])
            ->setArgument(1, $config['user']['password_policy']['not_compromised']);
        $container->getDefinition('silverback.api_components.security.login_throttle_listener')
            ->setArgument(4, $config['user']['login_throttling']['enabled'])
            ->setArgument(5, $config['user']['login_throttling']['user_limit'])
            ->setArgument(6, $config['user']['login_throttling']['network_limit']);
        $container->getDefinition('silverback.api_components.security.email_request_limiter')
            ->setArgument(3, $config['user']['email_request_limit']['network_limit']);
        $container->getDefinition('silverback.api_components.security.unknown_user_timing_listener')
            ->setArgument(1, $config['user']['class_name']);
        $this->loadSso($container, $config);
        $alerts = $config['audit_log']['alerts'];
        $container->getDefinition('silverback.api_components.audit_log.alerter')->setArgument(3, array_intersect_key($alerts, array_flip(AuditLogAlerter::RULES)));
        $container->getDefinition('silverback.api_components.audit_log.impersonation_listener')->setArgument(3, $alerts[AuditLogAlerter::IMPERSONATION_STARTED]['window_minutes']);
        $container->getDefinition('silverback.api_components.audit_log.alert_mailer')
            ->setArgument(5, $alerts['recipients'])
            ->setArgument(6, $alerts['admin_page_path']);
        $container->getDefinition('silverback.api_components.audit_log.alert_email_factory')
            ->setArgument(1, $alerts['subject'])
            ->setArgument(2, self::emailContext($config));

        $definition = $container->findDefinition(TablePrefixExtension::class);
        $definition->setArgument('$prefix', $config['table_prefix']);

        $definition = $container->findDefinition(UserRepositoryInterface::class);
        $definition->setArgument('$entityClass', $config['user']['class_name']);
        $definition->setArgument('$passwordRequestTimeout', $config['user']['password_reset']['request_timeout_seconds']);
        $definition->setArgument('$newEmailConfirmTimeout', $config['user']['new_email_confirmation']['request_timeout_seconds']);

        $cookieProvider = new Reference('lexik_jwt_authentication.cookie_provider.' . $config['refresh_token']['cookie_name']);
        $definition = $container->getDefinition('silverback.security.jwt_event_listener');
        $definition->setArgument('$cookieProvider', $cookieProvider);
        $container->setParameter('silverback.api_components.refresh_token.ttl', $config['refresh_token']['ttl']);

        $container->setParameter(RefreshTokenStorageCompilerPass::HANDLER_ID_PARAMETER, $config['refresh_token']['handler_id']);
        $container->setParameter(RefreshTokenStorageCompilerPass::OPTIONS_PARAMETER, $config['refresh_token']['options']);

        if ('silverback.api_components.refresh_token.storage.doctrine' === $config['refresh_token']['handler_id']) {
            $container
                ->register(RefreshTokenRepository::class)
                ->setArguments([new Reference('doctrine'), $config['refresh_token']['options']['class']])
                ->addTag('doctrine.repository_service');
        }

        $definition = $container->getDefinition('silverback.command.refresh_tokens_expire');
        $definition->setArgument('$storage', new Reference($config['refresh_token']['handler_id']));

        $definition = $container->getDefinition('silverback.api_components.doctrine.event_listener.user_session_expiry');
        $definition->setArgument('$storage', new Reference($config['refresh_token']['handler_id']));
        $container->getDefinition('silverback.api_components.session.liveness_listener')->setArgument(0, new Reference($config['refresh_token']['handler_id']));
        $container->getDefinition('silverback.api_components.session.idle_session_guard')->setArgument(0, new Reference($config['refresh_token']['handler_id']));
        $container->getDefinition('silverback.api_components.session.current_session_end')->setArgument(1, new Reference($config['refresh_token']['handler_id']));
        $container->getDefinition('silverback.api_components.session.sign_out_everywhere')->setArgument(0, new Reference($config['refresh_token']['handler_id']));
        $container->getDefinition(SignOutEverywhereAction::class)->setArgument(3, $cookieProvider);
        $container->getDefinition(UserDeletionAction::class)
            ->setArgument(7, $cookieProvider)
            ->setArgument(8, $config['user']['self_delete']['enabled']);
        $container->getDefinition('silverback.api_components.serializer.normalizer.user')
            ->setArgument('$selfDeleteEnabled', $config['user']['self_delete']['enabled']);
        $container->getDefinition('silverback.api_components.privacy.erasure')
            ->setArgument(4, $config['user']['class_name'])
            ->setArgument(6, $config['change_history']['enabled']);
        $container->getDefinition('silverback.api_components.command.user_forget')->setArgument(2, $config['user']['class_name']);
        $container->getDefinition('silverback.api_components.privacy.export')
            ->setArgument(5, $config['refresh_token']['options']['class'] ?? null)
            ->setArgument(6, $config['change_history']['enabled']);
        $container->getDefinition('silverback.api_components.session.idle_timeout')
            ->setArgument(1, $config['user']['idle_timeout']['default_minutes'])
            ->setArgument(2, array_values(array_unique($config['user']['idle_timeout']['roles'])));
        $container->getDefinition('silverback.api_components.session.max_age')->setArgument(0, $config['user']['session_max_age_days']);

        if (class_exists(LogoutEvent::class)) {
            $definition = $container->getDefinition('silverback.security.logout_listener');
            $definition->setArgument('$storage', new Reference($config['refresh_token']['handler_id']));
            $definition->setArgument('$cookieProvider', $cookieProvider);
        } else {
            $definition = $container->getDefinition('silverback.security.logout_handler');
            $definition->setArgument('$storage', new Reference($config['refresh_token']['handler_id']));
            $definition->setArgument('$cookieProvider', $cookieProvider);
        }

        $definition = $container->getDefinition('silverback.security.jwt_clear_token_listener');
        $definition->setArgument('$cookieProvider', $cookieProvider);

        $definition = $container->getDefinition('silverback.security.jwt_manager');
        $definition->setArgument('$userProvider', new Reference(\sprintf('security.user.provider.concrete.%s', $config['refresh_token']['database_user_provider'])));
        $definition->setArgument('$storage', new Reference($config['refresh_token']['handler_id']));

        $draftPermission = $config['publishable']['draft_permission'];
        $publishPermission = $config['publishable']['publish_permission'] ?? $config['publishable']['permission'];
        $draftReadPermission = new PublishablePermissions($draftPermission, $publishPermission)->draft(null);
        $routableSecurity = \array_key_exists('routable_security', $config) ? $config['routable_security'] : $draftReadPermission;

        $definition = $container->findDefinition(PublishableStatusChecker::class);
        $definition->setArgument('$draftPermission', $draftPermission);
        $definition->setArgument('$publishPermission', $publishPermission);

        $definition = $container->getDefinition('silverback.api_components.event_listener.api.cache_headers');
        $definition->setArgument('$personalisedResourceClasses', $config['http_cache']['personalised_resource_classes']);
        $definition->setArgument('$scheduledExpiryResourceClasses', $config['http_cache']['scheduled_expiry_resource_classes']);

        $definition = $container->getDefinition('silverback.api_components.http_cache.purger');
        $definition->setArgument('$purgeRenderedHtmlClasses', $config['http_cache']['purge_rendered_html_classes']);

        $warmAfterFlush = $config['http_cache']['warm_after_flush'];
        $definition = $container->getDefinition('silverback.api_components.message_handler.warm_http_cache');
        $definition->setArgument('$baseUrl', $warmAfterFlush['base_url']);
        $definition->setArgument('$concurrency', $warmAfterFlush['concurrency']);
        $definition->setArgument('$maxTime', $warmAfterFlush['max_time']);
        $definition->setArgument('$timeout', $warmAfterFlush['timeout']);
        $definition->setArgument('$limit', $warmAfterFlush['limit']);
        $definition->setArgument('$requestsPerConnection', $warmAfterFlush['requests_per_connection']);
        $container->getDefinition('silverback.api_components.http_cache.warm_dispatcher')->setArgument('$enabled', $warmAfterFlush['enabled']);
        if (false !== $warmAfterFlush['enabled']) {
            $container->getDefinition('silverback.api_components.http_cache.flusher')->setArgument('$warmDispatcher', new Reference('silverback.api_components.http_cache.warm_dispatcher'));
        }

        $definition = $container->findDefinition(MetadataNormalizer::class);
        $definition->setArgument('$metadataKey', $config['metadata_key']);

        $definition = $container->findDefinition(RefererUrlResolver::class);
        $definition->setArgument('$allowedOrigins', $config['user']['email_links']['allowed_origins']);
        $definition->setArgument('$defaultOrigin', $config['user']['email_links']['default_origin']);

        $definition = $container->findDefinition(OrphanedResourceNotifier::class);
        $definition->setArgument('$recipients', $config['orphaned_resources']['notify']['recipients']);
        $definition->setArgument('$adminPagePath', $config['orphaned_resources']['notify']['admin_page_path']);

        $definition = $container->findDefinition(OrphanedResourcesChangedEmailFactory::class);
        $definition->setArgument('$subject', $config['orphaned_resources']['notify']['subject']);
        $definition->setArgument('$context', self::emailContext($config));

        $definition = $container->findDefinition(UploadableCacheControl::class);
        $definition->setArgument('$original', $config['uploadable']['cache_control']['original']);
        $definition->setArgument('$imagine', $config['uploadable']['cache_control']['imagine']);

        $definition = $container->findDefinition(UploadedImageValidator::class);
        $definition->setArgument('$defaultMaxPixels', $config['uploadable']['image_max_pixels']);
        $definition->setArgument('$defaultMaxSize', $config['uploadable']['image_max_size']);
        $definition = $container->findDefinition(StoredFileConstraintChecker::class);
        $definition->setArgument('$defaultMaxPixels', $config['uploadable']['image_max_pixels']);
        $definition->setArgument('$defaultMaxSize', $config['uploadable']['image_max_size']);
        $container->findDefinition(UploadProfiles::class)->setArgument('$profiles', $config['uploadable']['profiles']);

        $definition = $container->findDefinition(FixtureAssetStoreFactory::class);
        $definition->setArgument('$enabled', $config['fixtures']['assets']['enabled']);
        $definition->setArgument('$store', $config['fixtures']['assets']['store']);
        $definition->setArgument('$path', $config['fixtures']['assets']['path']);
        $definition->setArgument('$adapter', $config['fixtures']['assets']['adapter']);
        $definition->setArgument('$prefix', $config['fixtures']['assets']['prefix']);

        $definition = $container->findDefinition(OrphanedFileDetector::class);
        $definition->setArgument('$minimumAge', $config['orphaned_files']['minimum_age']);
        $definition->setArgument('$excludedPaths', $config['orphaned_files']['excluded_paths']);

        $container->findDefinition('silverback.api_components.api_platform.uuid_uri_variable_transformer')->setArgument('$acceptAnyIdentifier', $config['uuid_uri_variables']['accept_any_identifier']);

        $container->findDefinition(EnabledComponentsResourceNameCollectionFactory::class)->setArgument('$disabledClasses', array_values(array_diff_key(self::BUILT_IN_COMPONENTS, array_filter($config['enabled_components']))));

        $this->setEmailVerificationArguments($container, $config['user']);
        $this->setUserClassArguments($container, $config['user']['class_name']);
        $this->setMailerServiceArguments($container, $config);

        $imagineEnabled = $container->getParameter('api_components.imagine_enabled');
        $definition = $container->findDefinition(UploadableAttributeReader::class);
        $definition->setArgument('$imagineBundleEnabled', $imagineEnabled);
        $container->findDefinition(FixtureLoadListener::class)->setArgument('$imagineEnabled', $imagineEnabled);

        if ($imagineEnabled) {
            $container->register('silverback.api_components.imagine.filter_generator', ImagineFilterGenerator::class)
                ->setArguments([
                    new Reference('liip_imagine.service.filter'),
                    new Reference('liip_imagine.cache.manager'),
                    new Reference(PhpMemoryLimit::class),
                    '%liip_imagine.driver_service%',
                    $config['imagine']['memory_limit'],
                    new Reference('logger', ContainerInterface::NULL_ON_INVALID_REFERENCE),
                ]);
            $container->setAlias(ImagineFilterGenerator::class, 'silverback.api_components.imagine.filter_generator');

            $container->register('silverback.api_components.helper.uploadable.imagine_variant_generator', ImagineVariantGenerator::class)
                ->setAutoconfigured(false)
                ->setArguments([
                    new Reference(ManagerRegistry::class),
                    new Reference(UploadableAttributeReader::class),
                    new Reference(FilesystemProvider::class),
                    new Reference(FlysystemDataLoader::class),
                    new Reference(FileInfoCacheManager::class),
                    new Reference(UploadableCacheControl::class),
                    new Reference(ImagineFilterGenerator::class),
                    50,
                    new Reference('logger', ContainerInterface::NULL_ON_INVALID_REFERENCE),
                ]);
            $container->setAlias(ImagineVariantGenerator::class, 'silverback.api_components.helper.uploadable.imagine_variant_generator');

            $container->register('silverback.api_components.command.imagine_generate', ImagineGenerateCommand::class)
                ->setAutoconfigured(false)
                ->setArguments([new Reference(ImagineVariantGenerator::class), new Reference('liip_imagine.filter.configuration')])
                ->addTag('console.command', ['command' => ImagineGenerateCommand::NAME]);
            $container->setAlias(ImagineGenerateCommand::class, 'silverback.api_components.command.imagine_generate');

            $definition = $container->findDefinition(UploadableFileManager::class);
            $definition->setArgument('$imagineFilterGenerator', new Reference(ImagineFilterGenerator::class));
            $definition->setArgument('$imagineCacheManager', new Reference('liip_imagine.cache.manager'));

            $definition = $container->findDefinition(MediaObjectFactory::class);
            $definition->setArgument('$imagineFilterGenerator', new Reference(ImagineFilterGenerator::class));
            $definition->setArgument('$cacheControl', new Reference(UploadableCacheControl::class));
        }

        $definition = $container->findDefinition(RouteExtension::class);
        $definition->setArgument('$config', $config['route_security']);
        $definition->setArgument('$publicationPermission', $draftReadPermission);

        $definition = $container->findDefinition(RouteVoter::class);
        $definition->setArgument('$config', $config['route_security']);
        $definition->setArgument('$publicationPermission', $draftReadPermission);

        $container->getDefinition('silverback.api_components.http_cache.public_content_reader')->setArgument('$routeSecurity', $config['route_security']);

        $definition = $container->findDefinition(RouteNormalizer::class);
        $definition->setArgument('$publicationPermission', $draftReadPermission);

        $definition = $container->findDefinition(SiteConfigParameterVoter::class);
        $definition->setArgument('$permission', $publishPermission);

        $definition = $container->findDefinition(RoutableExtension::class);
        $definition->setArgument('$config', $config['route_security']);
        $definition->setArgument('$securityStr', $routableSecurity);

        $definition = $container->findDefinition(RoutableVoter::class);
        $definition->setArgument('$securityStr', $routableSecurity);

        $definition = $container->findDefinition(ComponentVoter::class);
        $definition->setArgument('$securityStr', $routableSecurity);

        $definition = $container->findDefinition(RoutableResourceMetadataCollectionFactory::class);
        $definition->setArgument('$securityStr', $routableSecurity);

        $definition = $container->findDefinition(ContentWriteSecurityResourceMetadataCollectionFactory::class);
        $definition->setArgument('$draftPermission', $draftPermission);
        $definition->setArgument('$publishPermission', $publishPermission);

        $definition = $container->findDefinition(MercureAuthorization::class);
        $definition->setArgument('$cookieSameSite', $config['mercure']['cookie']['samesite']);
        $definition->setArgument('$hubName', $config['mercure']['hub_name']);
        $definition->setArgument('$secureSubscriptions', $config['mercure']['secure_subscriptions']);
        $definition->setArgument('$realtimeEnabled', $config['realtime']['enabled']);
        $definition->setArgument('$realtimeSecurity', $draftReadPermission);

        $container->setParameter(PublishableAwareHubCompilerPass::HUB_NAME_PARAMETER, $config['mercure']['hub_name']);
        $realtimeHub = $config['realtime']['hub'] ?? $config['mercure']['hub_name'];
        $container->setAlias(RealtimeEventStateProcessor::HUB_ID, null === $realtimeHub ? HubInterface::class : \sprintf('mercure.hub.%s', $realtimeHub));
    }

    private function setEmailVerificationArguments(ContainerBuilder $container, array $userConfig): void
    {
        $emailVerificationConfig = $userConfig['email_verification'];
        $definition = $container->findDefinition(UserChecker::class);
        $definition->setArgument('$denyUnverifiedLogin', $emailVerificationConfig['deny_unverified_login']);

        $definition = $container->findDefinition(ActiveSuperAdmins::class);
        $definition->setArgument('$denyUnverifiedLogin', $emailVerificationConfig['deny_unverified_login']);

        $definition = $container->findDefinition(UserDataProcessor::class);
        $definition->setArgument('$initialEmailVerifiedState', $emailVerificationConfig['default_value']);
        $definition->setArgument('$verifyEmailOnRegister', $emailVerificationConfig['verify_on_register']);
        $definition->setArgument('$verifyEmailOnChange', $emailVerificationConfig['verify_on_change']);
        $definition->setArgument('$passwordResetRepeatTtl', $userConfig['password_reset']['repeat_ttl_seconds']);
        $definition->setArgument('$newEmailConfirmationRepeatTtl', $userConfig['new_email_confirmation']['repeat_ttl_seconds']);
        $definition->setArgument('$emailVerificationRepeatTtl', $emailVerificationConfig['repeat_ttl_seconds']);
    }

    private function setUserClassArguments(ContainerBuilder $container, string $userClass): void
    {
        $definition = $container->findDefinition(UserFactory::class);
        $definition->setArgument('$userClass', $userClass);

        $definition = $container->findDefinition(ChangePasswordType::class);
        $definition->setArgument('$userClass', $userClass);

        $definition = $container->findDefinition(NewEmailAddressType::class);
        $definition->setArgument('$userClass', $userClass);

        $definition = $container->findDefinition(UserRegisterType::class);
        $definition->setArgument('$userClass', $userClass);

        $definition = $container->findDefinition(PasswordUpdateType::class);
        $definition->setArgument('$userClass', $userClass);
    }

    private static function emailContext(array $config): array
    {
        return [
            'website_name' => $config['website_name'],
            'email_logo' => $config['emails']['logo'],
            'email_logo_width' => $config['emails']['logo_width'],
        ];
    }

    private function setMailerServiceArguments(ContainerBuilder $container, array $config): void
    {
        $container->findDefinition(MessageEventListener::class)->setArgument('$from', $config['emails']['from']);

        $definition = $container->findDefinition(UserMailer::class);
        $definition->setArgument('$context', self::emailContext($config));

        $mapping = [
            PasswordChangedEmailFactory::class => 'password_changed',
            ChangeEmailNoticeEmailFactory::class => 'change_email_notice',
            TwoFactorResetEmailFactory::class => 'two_factor_reset',
            TwoFactorBlockedEmailFactory::class => 'two_factor_blocked',
            SsoAccountLinkedEmailFactory::class => 'sso_linked',
            SsoAccountUnlinkedEmailFactory::class => 'sso_unlinked',
            UserEnabledEmailFactory::class => 'user_enabled',
            UsernameChangedEmailFactory::class => 'username_changed',
            WelcomeEmailFactory::class => 'welcome',
        ];
        foreach ($mapping as $class => $key) {
            $definition = $container->findDefinition($class);
            $definition->setArgument('$subject', $config['user']['emails'][$key]['subject']);
            $definition->setArgument('$enabled', $config['user']['emails'][$key]['enabled']);
            if (WelcomeEmailFactory::class === $class) {
                $definition->setArgument('$defaultRedirectPath', $config['user']['email_verification']['email']['default_redirect_path']);
                $definition->setArgument('$redirectPathQueryKey', $config['user']['email_verification']['email']['redirect_path_query']);
            }
            if (UserEnabledEmailFactory::class === $class) {
                $definition->setArgument('$defaultRedirectPath', $config['user']['emails'][$key]['default_redirect_path']);
            }
        }

        $mapping = [
            VerifyEmailFactory::class => 'email_verification',
            ChangeEmailConfirmationEmailFactory::class => 'new_email_confirmation',
            PasswordResetEmailFactory::class => 'password_reset',
        ];
        foreach ($mapping as $class => $key) {
            $definition = $container->findDefinition($class);
            $definition->setArgument('$subject', $config['user'][$key]['email']['subject']);
            $definition->setArgument('$enabled', $config['user'][$key]['enabled'] ?? true);
            $definition->setArgument('$defaultRedirectPath', $config['user'][$key]['email']['default_redirect_path']);
            $definition->setArgument('$redirectPathQueryKey', $config['user'][$key]['email']['redirect_path_query']);
        }
    }

    /**
     * @throws \Exception
     */
    private function loadServiceConfig(ContainerBuilder $container): void
    {
        $container->registerForAutoconfiguration(FormTypeInterface::class)
            ->addTag('silverback_api_components.form_type');

        $container->registerForAutoconfiguration(ResourceChangedPropagatorInterface::class)
            ->addTag('silverback_api_components.resource_changed_propagator');

        $container->registerForAutoconfiguration(FormSuccessEventListenerInterface::class)
            ->addTag('kernel.event_listener', ['event' => FormSuccessEvent::class]);

        $container->registerForAutoconfiguration(AbstractCwaScaffold::class)
            ->addTag('doctrine.fixture.orm')
            ->setAutowired(true);

        $loader = new PhpFileLoader($container, new FileLocator(__DIR__ . '/../Resources/config'));
        $loader->load('services.php');
        $loader->load('services_normalizers.php');

        $loader->load('services_doctrine_orm_http_cache_purger.php');
        $loader->load('services_doctrine_orm_mercure_publisher.php');
        $loader->load('services_orphaned_resources.php');
        $loader->load('services_orphaned_files.php');
        $loader->load('services_stored_file_metadata.php');
        $loader->load('services_realtime.php');
        $loader->load('services_audit_log.php');
        $loader->load('services_sign_in_protection.php');
        $loader->load('services_sessions.php');

        if (class_exists(\Symfony\Bundle\MakerBundle\Maker\AbstractMaker::class)) {
            $loader->load('services_maker.php');
        }
    }

    public function prepend(ContainerBuilder $container): void
    {
        $config = (new Processor())->process((new Configuration())->getPrependTreeBuilder()->buildTree(), $container->getExtensionConfig($this->getAlias()));
        $this->prependApiPlatformConfig($container, $config);
        $this->prependDoctrineConfiguration($container);
        $this->prependFrameworkConfiguration($container);
        $this->prependSecurityConfiguration($container);
        $this->prependMercureConfiguration($container);
        $this->prependRealtimeHub($container, $config);
        if ($config['mcp']['enabled']) {
            $this->prependMcpConfiguration($container, $config['mcp']['sign_in']['enabled']);
        }
    }

    private static function frontEndOrigin(array $config): ?string
    {
        return $config['mcp']['front_end_origin'] ?? $config['user']['email_links']['default_origin'];
    }

    private function loadSso(ContainerBuilder $container, array $config): void
    {
        $sso = $config['sso'];
        $isEnabled = Configuration::isSsoEnabled($sso);
        if ($isEnabled && !class_exists(HttpClient::class)) {
            throw new \LogicException('Sign-in with a provider (silverback_api_components.sso) needs symfony/http-client. Run `composer require symfony/http-client`.');
        }
        (new PhpFileLoader($container, new FileLocator(__DIR__ . '/../Resources/config')))->load('services_sso.php');
        $id = 'silverback.api_components.sso.';
        $container->setParameter(SsoRouteLoader::ENABLED_PARAMETER, $isEnabled);
        $container->getDefinition($id . 'route_loader')->replaceArgument(0, $isEnabled);
        $container->getDefinition($id . 'urls')
            ->replaceArgument(1, $sso['api_origin'])
            ->replaceArgument(2, $sso['front_end_origin'] ?? $config['user']['email_links']['default_origin'])
            ->replaceArgument(3, $sso['login_path'])
            ->replaceArgument(4, $sso['default_redirect_path']);
        $container->getDefinition($id . 'user_association_listener')->replaceArgument(0, $config['user']['class_name']);
        $container->getDefinition($id . 'state_cookie')->replaceArgument(1, new Reference('lexik_jwt_authentication.cookie_provider.' . $config['refresh_token']['cookie_name']));
        $container->getDefinition($id . 'proof')->replaceArgument(2, new Reference('lexik_jwt_authentication.cookie_provider.' . $config['refresh_token']['cookie_name']));
        $container->getDefinition($id . 'sso_only_listener')->replaceArgument(0, new Reference($config['refresh_token']['handler_id']));
        if (!$isEnabled) {
            return;
        }

        $container->register($id . 'http', OAuthHttp::class)->setArguments([new Reference($id . 'http_client')]);
        $container->setAlias($id . 'http_client', 'http_client');
        $container->register($id . 'jwks', JwksProvider::class)->setArguments([new Reference($id . 'http_client'), new Reference(JwksProvider::POOL), new Reference('clock')]);
        $container->register($id . 'id_tokens', IdTokenValidator::class)->setArguments([new Reference($id . 'jwks'), new Reference('clock')]);
        $providers = [];
        foreach (array_keys(SsoProviders::PRESETS) as $preset) {
            $provider = $sso[$preset];
            if (!$provider['enabled']) {
                continue;
            }
            $domains = array_values(array_unique(array_map(strtolower(...), $provider['allowed_domains'] ?? [])));
            $arguments = match ($preset) {
                SsoProviders::GOOGLE => [GoogleProvider::class, [new Reference($id . 'http'), new Reference($id . 'id_tokens'), $provider['client_id'], $provider['client_secret'], $domains]],
                SsoProviders::MICROSOFT => [MicrosoftProvider::class, [new Reference($id . 'http'), new Reference($id . 'id_tokens'), $provider['client_id'], $provider['client_secret'], $provider['tenant'], array_values(array_unique(array_map(strtolower(...), $provider['allowed_tenants']))), $domains]],
                default => [GitHubProvider::class, [new Reference($id . 'http'), $provider['client_id'], $provider['client_secret']]],
            };
            $container->register($id . 'provider.' . $preset, $arguments[0])->setArguments($arguments[1]);
            $providers[] = new Reference($id . 'provider.' . $preset);
        }
        $container->register($id . 'oidc_discovery', OidcDiscovery::class)->setArguments([new Reference($id . 'http_client'), new Reference(JwksProvider::POOL), new Reference('logger', ContainerInterface::NULL_ON_INVALID_REFERENCE)]);
        foreach ($sso['oidc'] as $name => $provider) {
            if (!$provider['enabled']) {
                continue;
            }
            $container->register($id . 'provider.oidc.' . $name, OidcProvider::class)->setArguments([
                $name,
                $provider['label'],
                new Reference($id . 'oidc_discovery'),
                new Reference($id . 'http'),
                new Reference($id . 'id_tokens'),
                $provider['issuer'],
                $provider['client_id'],
                $provider['client_secret'],
                array_values(array_unique($provider['scopes'])),
                $provider['claims'],
                array_values(array_unique(array_map(strtolower(...), $provider['allowed_domains']))),
                $provider['auto_link'],
                $provider['trust_email_without_verified_claim'],
            ]);
            $providers[] = new Reference($id . 'provider.oidc.' . $name);
        }
        $container->getDefinition($id . 'providers')->replaceArgument(0, $providers);
    }

    private function loadTwoFactor(ContainerBuilder $container, array $config): void
    {
        (new PhpFileLoader($container, new FileLocator(__DIR__ . '/../Resources/config')))->load('services_two_factor.php');
        $id = 'silverback.api_components.two_factor.';
        $twoFactor = $config['two_factor'];
        $trustedDevice = $twoFactor['trusted_device'];
        $container->getDefinition($id . 'policy')->setArguments([
            new Reference('security.role_hierarchy'),
            array_values(array_unique($twoFactor['required_roles'])),
            $trustedDevice['enabled'],
            $trustedDevice['lifetime_days'],
            $trustedDevice['required_roles'],
            $twoFactor['enforce_required_roles'],
            new Reference($id . 'setup_skip'),
        ]);
        $container->getDefinition($id . 'setup_skip')
            ->replaceArgument(2, $twoFactor['setup_skip_days'])
            ->replaceArgument(3, $twoFactor['enforce_setup_deadline']);
        $container->getDefinition($id . 'store')->replaceArgument(4, $twoFactor['enforce_setup_deadline']);
        $container->getDefinition($id . 'passkeys')
            ->replaceArgument(0, $twoFactor['passkeys']['rp_id'])
            ->replaceArgument(1, $config['website_name'])
            ->replaceArgument(2, array_values(array_unique($twoFactor['passkeys']['allowed_origins'])))
            ->replaceArgument(6, $config['user']['email_links']['default_origin']);
        $container->getDefinition($id . 'requests')->replaceArgument(4, $config['user']['class_name']);
        $container->getDefinition($id . 'user_association_listener')->replaceArgument(0, $config['user']['class_name']);
        $container->getDefinition($id . 'cookies')->replaceArgument(2, new Reference('lexik_jwt_authentication.cookie_provider.' . $config['refresh_token']['cookie_name']));
        $container->getDefinition($id . 'session_cookie_guard')->replaceArgument(0, new Reference('lexik_jwt_authentication.cookie_provider.' . $config['refresh_token']['cookie_name']));
        $container->getDefinition($id . 'session_issuer')->replaceArgument(2, new Reference($config['refresh_token']['handler_id']));
        $container->getDefinition(ManageAction::class)->replaceArgument(7, $config['website_name']);
    }

    private function loadChangeHistory(ContainerBuilder $container, array $config): void
    {
        $history = $config['change_history'];
        $container->register('silverback.api_components.change_history.route_loader', ChangeHistoryRouteLoader::class)
            ->setArgument('$isEnabled', $history['enabled'])
            ->addTag('routing.route_loader');
        $container->setParameter(ChangeHistoryRouteLoader::ENABLED_PARAMETER, $history['enabled']);
        if (!$history['enabled']) {
            return;
        }
        (new PhpFileLoader($container, new FileLocator(__DIR__ . '/../Resources/config')))->load('services_change_history.php');
        $container->getDefinition('silverback.api_components.change_history.reader')->setArgument(4, $config['user']['class_name']);
        $container->getDefinition('silverback.api_components.change_history.user_association_listener')->setArgument(0, $config['user']['class_name']);
        $container->getDefinition('silverback.api_components.change_history.purger')
            ->setArgument(2, $history['max_age_days'])
            ->setArgument(3, $history['max_entries']);
    }

    private function loadAssistantSignIn(ContainerBuilder $container, array $config): void
    {
        $signIn = $config['mcp']['sign_in'];
        $isEnabled = $config['mcp']['enabled'] && $signIn['enabled'];
        $container->register('silverback.api_components.mcp.sign_in.route_loader', SignInRouteLoader::class)
            ->setArguments([$isEnabled])
            ->addTag('routing.route_loader');
        $container->setParameter(SignInRouteLoader::ENABLED_PARAMETER, $isEnabled);
        $container->setParameter(LiveChanges::PARAMETER, $isEnabled && $signIn['live_changes']);
        if (!$isEnabled) {
            return;
        }

        (new PhpFileLoader($container, new FileLocator(__DIR__ . '/../Resources/config')))->load('services_mcp_sign_in.php');
        $container->getDefinition('silverback.api_components.mcp.sign_in.urls')
            ->setArgument('$apiOrigin', $config['mcp']['api_origin'])
            ->setArgument('$frontEndOrigin', self::frontEndOrigin($config))
            ->setArgument('$connectPath', $signIn['connect_path']);
        $container->getDefinition('silverback.api_components.mcp.sign_in.allowed_hosts')->setArgument('$builtIn', array_values(array_unique($signIn['built_in_hosts'])));
        foreach (['admin', 'user_association_listener'] as $name) {
            $container->getDefinition('silverback.api_components.mcp.sign_in.' . $name)->setArgument('$userClass', $config['user']['class_name']);
        }
    }

    private function prependMcpConfiguration(ContainerBuilder $container, bool $isSignInEnabled): void
    {
        McpRequirements::assertMet(class_exists(...), InstalledVersions::isInstalled(...), $container->hasExtension('mcp'), $isSignInEnabled, InstalledVersions::getVersion('api-platform/core'));

        $container->prependExtensionConfig('mcp', [
            'servers' => [
                McpCompilerPass::SERVER => [
                    'http' => ['path' => '/mcp'],
                    'registry' => ['tools' => [McpCompilerPass::TOOLS_ID]],
                ],
            ],
        ]);
    }

    private function prependMercureConfiguration(ContainerBuilder $container): void
    {
        if ($container->hasExtension('mercure') && class_exists(ClearSubscriberCookieOnLogoutListener::class)) {
            $container->prependExtensionConfig('mercure', ['clear_cookie_on_logout' => false]);
        }
    }

    private function prependRealtimeHub(ContainerBuilder $container, array $config): void
    {
        if (!$config['realtime']['enabled'] || null !== $config['realtime']['hub'] || !$container->hasExtension('mercure')) {
            return;
        }
        $prepended = RealtimeHubCopy::prependedConfigs($container->getExtensionConfig('mercure'), $config['mercure']['hub_name']);
        if (null === $prepended) {
            return;
        }
        $container->prependExtensionConfig('mercure', $prepended['mercure']);
        $container->prependExtensionConfig('framework', $prepended['framework']);
        $container->prependExtensionConfig($this->getAlias(), ['realtime' => ['hub' => RealtimeHubCopy::HUB_NAME]]);
    }

    private function prependSecurityConfiguration(ContainerBuilder $container): void
    {
        if (!$container->hasExtension('security')) {
            return;
        }

        $container->prependExtensionConfig('security', ['role_hierarchy' => AdminRoles::HIERARCHY]);
    }

    private function prependFrameworkConfiguration(ContainerBuilder $container): void
    {
        $container->prependExtensionConfig('framework', [
            'cache' => [
                'pools' => [
                    RealtimeEventStateProcessor::RATE_LIMITER_POOL => ['adapter' => 'cache.app'],
                    RequestLimiter::POOL => ['adapter' => 'cache.app'],
                    JwksProvider::POOL => ['adapter' => 'cache.app'],
                ],
            ],
        ]);
    }

    private function prependDoctrineConfiguration(ContainerBuilder $container): void
    {
        $container->prependExtensionConfig(
            'doctrine',
            [
                'dbal' => [
                    'types' => [
                        'uuid' => UuidType::class,
                    ],
                ],
            ]
        );
    }

    private function prependApiPlatformConfig(ContainerBuilder $container, array $config): void
    {
        $srcBase = __DIR__ . '/..';
        $mappingPaths = [
            $srcBase . '/Entity/Core',
            $srcBase . '/Entity/Component',
            $srcBase . '/ApiResource',
            $srcBase . '/Model/Uploadable',
            $srcBase . '/Metadata',
        ];
        if ($config['realtime']['enabled']) {
            $mappingPaths[] = $srcBase . '/Realtime/ApiResource';
        }
        if ($config['mcp']['enabled']) {
            $mappingPaths[] = $srcBase . '/Mcp/ApiResource';
        }

        $websiteName = $config['website_name'];
        $container->prependExtensionConfig(
            'api_platform',
            [
                'title' => $websiteName,
                'description' => \sprintf('API for %s', $websiteName),
                'defaults' => [
                    'pagination_client_items_per_page' => true,
                    'pagination_maximum_items_per_page' => 100,
                ],
                'collection' => [
                    'pagination' => [
                        'items_per_page_parameter_name' => 'perPage',
                        // 'client_items_per_page' => true,
                        // 'maximum_items_per_page' => 100,
                    ],
                ],
                'mapping' => [
                    'paths' => $mappingPaths,
                ],
                'swagger' => [
                    'api_keys' => [
                        'X-AUTH-TOKEN' => [
                            'name' => 'X-AUTH-TOKEN',
                            'type' => 'header',
                        ],
                        'Authorization' => [
                            'name' => 'Authorization',
                            'type' => 'header',
                        ],
                    ],
                ],
                'exception_to_status' => [
                    UnparseableRequestHeaderException::class => 400,
                    ApiPlatformAuthenticationException::class => 401,
                    UserDisabledException::class => 401,
                    HttpCachePurgeFailedException::class => 502,
                    HttpCacheFlushFailedException::class => 502,
                ],
            ]
        );
    }
}
