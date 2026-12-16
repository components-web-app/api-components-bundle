<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Cwa\ApiBundle\Tests\DependencyInjection;

use Cwa\ApiBundle\Action\TwoFactor\StartTotpAction;
use Cwa\ApiBundle\ApiPlatform\Metadata\Resource\ContentWriteSecurityResourceMetadataCollectionFactory;
use Cwa\ApiBundle\ApiResource\ResourceManifest;
use Cwa\ApiBundle\AttributeReader\UploadableAttributeReader;
use Cwa\ApiBundle\Command\ImagineGenerateCommand;
use Cwa\ApiBundle\Command\PrefixPageUiComponentsCommand;
use Cwa\ApiBundle\DataProcessor\StateProcessor\RealtimeEventStateProcessor;
use Cwa\ApiBundle\DependencyInjection\CompilerPass\PublishableAwareHubCompilerPass;
use Cwa\ApiBundle\DependencyInjection\CwaApiExtension;
use Cwa\ApiBundle\Doctrine\Extension\ORM\RoutableExtension;
use Cwa\ApiBundle\Doctrine\Extension\ORM\RouteExtension;
use Cwa\ApiBundle\Doctrine\Extension\ORM\TablePrefixExtension;
use Cwa\ApiBundle\Entity\Core\ComponentPosition;
use Cwa\ApiBundle\Entity\Core\RoutableInterface;
use Cwa\ApiBundle\Entity\Core\Route;
use Cwa\ApiBundle\Entity\Core\SiteConfigParameter;
use Cwa\ApiBundle\Entity\User\AbstractUser;
use Cwa\ApiBundle\EventListener\Console\FixtureLoadListener;
use Cwa\ApiBundle\EventListener\Mailer\MessageEventListener;
use Cwa\ApiBundle\Factory\HealthCheck\ContentOrphansChangedEmailFactory;
use Cwa\ApiBundle\Factory\Uploadable\MediaObjectFactory;
use Cwa\ApiBundle\Factory\User\Mailer\ChangeEmailConfirmationEmailFactory;
use Cwa\ApiBundle\Factory\User\Mailer\ChangeEmailNoticeEmailFactory;
use Cwa\ApiBundle\Factory\User\Mailer\PasswordChangedEmailFactory;
use Cwa\ApiBundle\Factory\User\Mailer\PasswordResetEmailFactory;
use Cwa\ApiBundle\Factory\User\Mailer\UserEnabledEmailFactory;
use Cwa\ApiBundle\Factory\User\Mailer\VerifyEmailFactory;
use Cwa\ApiBundle\Factory\User\Mailer\WelcomeEmailFactory;
use Cwa\ApiBundle\Factory\User\UserFactory;
use Cwa\ApiBundle\Fixture\Asset\FixtureAssetStoreFactory;
use Cwa\ApiBundle\Flysystem\FilesystemProvider;
use Cwa\ApiBundle\Helper\AuditLog\Alert\AuditLogAlerter;
use Cwa\ApiBundle\Helper\HealthCheck\Content\ContentOrphanNotifier;
use Cwa\ApiBundle\Helper\HealthCheck\Uploadable\UploadableConstraintScanner;
use Cwa\ApiBundle\Helper\HealthCheck\Uploadable\UploadableHealthChecker;
use Cwa\ApiBundle\Helper\Page\PageUiComponentPrefixer;
use Cwa\ApiBundle\Helper\Publishable\PublishableStatusChecker;
use Cwa\ApiBundle\Helper\RefererUrlResolver;
use Cwa\ApiBundle\Helper\Sso\IdToken\JwksProvider;
use Cwa\ApiBundle\Helper\Sso\Provider\GitHubProvider;
use Cwa\ApiBundle\Helper\Sso\Provider\GoogleProvider;
use Cwa\ApiBundle\Helper\Sso\Provider\MicrosoftProvider;
use Cwa\ApiBundle\Helper\Uploadable\FileInfoCacheManager;
use Cwa\ApiBundle\Helper\Uploadable\ImagineVariantGenerator;
use Cwa\ApiBundle\Helper\Uploadable\UploadableCacheControl;
use Cwa\ApiBundle\Helper\Uploadable\UploadableFileManager;
use Cwa\ApiBundle\Helper\Uploadable\UploadLimits;
use Cwa\ApiBundle\Helper\User\UserDataProcessor;
use Cwa\ApiBundle\Helper\User\UserMailer;
use Cwa\ApiBundle\Imagine\FlysystemDataLoader;
use Cwa\ApiBundle\Imagine\ImagineFilterGenerator;
use Cwa\ApiBundle\Imagine\PhpMemoryLimit;
use Cwa\ApiBundle\Mercure\MercureAuthorization;
use Cwa\ApiBundle\Repository\Core\PageRepository;
use Cwa\ApiBundle\Repository\Core\RefreshTokenRepository;
use Cwa\ApiBundle\Repository\Core\RouteRepository;
use Cwa\ApiBundle\Repository\User\UserRepositoryInterface;
use Cwa\ApiBundle\Security\UserChecker;
use Cwa\ApiBundle\Security\Voter\ComponentVoter;
use Cwa\ApiBundle\Security\Voter\RoutableVoter;
use Cwa\ApiBundle\Security\Voter\RouteVoter;
use Cwa\ApiBundle\Security\Voter\SiteConfigParameterVoter;
use Cwa\ApiBundle\Serializer\Normalizer\EmbeddedRouteDenormalizer;
use Cwa\ApiBundle\Serializer\Normalizer\MetadataNormalizer;
use Cwa\ApiBundle\Serializer\Normalizer\PageUiComponentNormalizer;
use Cwa\ApiBundle\Serializer\Normalizer\RouteNormalizer;
use Cwa\ApiBundle\Validator\Constraints\UploadedFileValidator;
use Cwa\ApiBundle\Validator\Constraints\UploadedImageValidator;
use Doctrine\Persistence\ManagerRegistry;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Ramsey\Uuid\Doctrine\UuidType;
use Symfony\Bundle\FrameworkBundle\DependencyInjection\Configuration as FrameworkConfiguration;
use Symfony\Bundle\MercureBundle\DependencyInjection\MercureExtension;
use Symfony\Bundle\MercureBundle\EventListener\ClearSubscriberCookieOnLogoutListener;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\Config\Definition\Processor;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\Mailer\Event\MessageEvent;
use Symfony\Component\Mercure\Authorization;
use Symfony\Component\Mercure\HubInterface;
use Symfony\Component\Mercure\HubRegistry;

/**
 * The extension reads `user.email_verification` keys straight out of the processed configuration.
 * Those keys were declared `isRequired()` under a node carrying a default, so they were never
 * enforced and never present: loading the extension emitted undefined-array-key warnings and wired
 * the services with null. These tests load the extension against the smallest configuration an
 * application can supply and assert that neither happens.
 *
 * @author Daniel West <daniel@silverback.is>
 */
#[CoversClass(CwaApiExtension::class)]
class CwaApiExtensionTest extends TestCase
{
    /**
     * `refresh_token.handler_id` deliberately avoids the doctrine storage: that branch reads
     * `refresh_token.options.class`, an unrelated instance of the same latent pattern which is out
     * of scope here and would otherwise trip the error handler below.
     */
    private static function minimalConfig(): array
    {
        return [
            'refresh_token' => [
                'handler_id' => 'app.refresh_token.storage',
                'cookie_name' => 'api_components',
                'ttl' => 604800,
                'database_user_provider' => 'database',
            ],
            'website_name' => 'Test Website',
            'user' => ['class_name' => 'App\Entity\User'],
        ];
    }

    /**
     * Warnings and notices only. Reading a key that is not there raises E_WARNING, which is the
     * symptom under test; deprecations are third-party noise (a lowest-dependencies MakerBundle
     * raises one while its classes autoload here) and are handed back to the normal handler so the
     * phpunit-bridge still accounts for them.
     */
    private const REPORTED_LEVELS = \E_WARNING | \E_NOTICE | \E_USER_WARNING | \E_USER_NOTICE;

    /**
     * @return array{0: ContainerBuilder, 1: list<string>} the built container and any warnings or
     *                                                     notices raised while loading it
     */
    public function test_the_bundle_leaves_api_platforms_exception_statuses_to_api_platform_and_the_application(): void
    {
        $container = new ContainerBuilder();
        $container->prependExtensionConfig('cwa_api', self::minimalConfig());

        (new CwaApiExtension())->prepend($container);

        self::assertSame([], array_column($container->getExtensionConfig('api_platform'), 'exception_to_status'));
    }

    public function test_doctrine_resolves_the_abstract_user_to_the_configured_user_class(): void
    {
        $container = new ContainerBuilder();
        $container->prependExtensionConfig('cwa_api', self::minimalConfig());

        (new CwaApiExtension())->prepend($container);

        self::assertSame([['dbal' => ['types' => ['uuid' => UuidType::class]], 'orm' => ['resolve_target_entities' => [AbstractUser::class => 'App\Entity\User']]]], $container->getExtensionConfig('doctrine'));
    }

    public function test_the_assistant_sign_in_admin_looks_up_users_of_the_configured_class(): void
    {
        [$container] = $this->load(['mcp' => ['enabled' => true, 'api_origin' => 'https://api.example.com', 'sign_in' => ['enabled' => true]]] + self::minimalConfig());

        self::assertSame('App\Entity\User', $container->getDefinition('cwa_api.mcp.sign_in.admin')->getArgument('$userClass'));
    }

    public function test_the_mercure_bundle_leaves_the_subscriber_cookie_to_this_bundle_on_logout(): void
    {
        $container = new ContainerBuilder();
        $container->prependExtensionConfig('cwa_api', self::minimalConfig());
        (new CwaApiExtension())->prepend($container);
        self::assertSame([], $container->getExtensionConfig('mercure'));

        $container->registerExtension(new MercureExtension());
        (new CwaApiExtension())->prepend($container);
        self::assertSame(class_exists(ClearSubscriberCookieOnLogoutListener::class) ? [['clear_cookie_on_logout' => false]] : [], $container->getExtensionConfig('mercure'));
    }

    private const array APPLICATION_HUB = ['url' => '%env(MERCURE_URL)%', 'public_url' => '%env(MERCURE_PUBLIC_URL)%', 'protocol_version' => '1.0', 'cookie_name' => '__Secure-mercure_access_token', 'jwt' => ['secret' => '%env(MERCURE_JWT_SECRET)%', 'publish' => '*', 'claims' => ['iss' => 'cwa', 'sub' => 'cwa-api', 'client_id' => 'cwa-api']]];

    /**
     * @param array<string, mixed> $bundleConfig
     */
    private static function mercureContainer(array $bundleConfig = []): ContainerBuilder
    {
        $container = new ContainerBuilder();
        $container->setParameter('kernel.debug', false);
        $container->setParameter('kernel.bundles', []);
        $container->registerExtension(new MercureExtension());
        $container->loadFromExtension('mercure', ['hubs' => ['default' => self::APPLICATION_HUB, 'other' => ['url' => 'https://other.example.com/.well-known/mercure', 'jwt' => ['value' => 'other']]]]);
        $container->prependExtensionConfig('cwa_api', $bundleConfig + self::minimalConfig());

        (new CwaApiExtension())->prepend($container);

        return $container;
    }

    public function test_the_realtime_channel_publishes_through_a_copy_of_the_default_hub_with_a_bounded_client(): void
    {
        $container = self::mercureContainer();

        self::assertSame(['realtime' => ['hub' => 'cwa_realtime']], $container->getExtensionConfig('cwa_api')[0]);
        self::assertSame(['base_uri' => '%env(MERCURE_URL)%', 'timeout' => 1, 'max_duration' => 1, 'retry_failed' => false], $container->getExtensionConfig('framework')[0]['http_client']['scoped_clients']['cwa_realtime.mercure_client']);

        (new MercureExtension())->load($container->getExtensionConfig('mercure'), $container);

        $default = $container->getDefinition('mercure.hub.default')->getArguments();
        $realtime = $container->getDefinition('mercure.hub.cwa_realtime')->getArguments();
        self::assertSame([$default[0], $default[3], $default[5], $default[6]], [$realtime[0], $realtime[3], $realtime[5], $realtime[6]]);
        self::assertEquals(new Reference('cwa_realtime.mercure_client'), $realtime[4]);
        self::assertEquals($container->getDefinition('mercure.hub.default.jwt.factory')->getArguments(), $container->getDefinition('mercure.hub.cwa_realtime.jwt.factory')->getArguments());
    }

    public function test_the_application_default_hub_stays_the_default_hub_beside_the_realtime_copy(): void
    {
        $container = self::mercureContainer();

        (new MercureExtension())->load($container->getExtensionConfig('mercure'), $container);

        self::assertSame('mercure.hub.default', (string) $container->getAlias(HubInterface::class));
        self::assertEquals(new Reference('mercure.hub.default'), $container->getDefinition(HubRegistry::class)->getArgument(0));
        self::assertEquals(new Reference(HubRegistry::class), $container->getDefinition(Authorization::class)->getArgument(0));
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function realtimeConfigsWithoutACopy(): iterable
    {
        yield 'a realtime hub named' => [['realtime' => ['hub' => 'other']]];
        yield 'the realtime channel switched off' => [['realtime' => ['enabled' => false]]];
    }

    /**
     * @param array<string, mixed> $bundleConfig
     */
    #[DataProvider('realtimeConfigsWithoutACopy')]
    public function test_no_realtime_hub_is_copied_when_one_is_named_or_the_channel_is_off(array $bundleConfig): void
    {
        $container = self::mercureContainer($bundleConfig);

        self::assertSame([], array_values(array_filter(array_column($container->getExtensionConfig('mercure'), 'hubs'), static fn (array $hubs): bool => isset($hubs['cwa_realtime']))));
        self::assertSame([], array_column($container->getExtensionConfig('framework'), 'http_client'));
    }

    public function test_the_realtime_copy_follows_the_hub_the_bundle_is_configured_with(): void
    {
        $container = self::mercureContainer(['mercure' => ['hub_name' => 'other']]);

        (new MercureExtension())->load($container->getExtensionConfig('mercure'), $container);

        self::assertSame('https://other.example.com/.well-known/mercure', $container->getDefinition('mercure.hub.cwa_realtime')->getArgument(0));
        self::assertSame('mercure.hub.default', (string) $container->getAlias(HubInterface::class));
    }

    public function test_the_bundle_leaves_use_symfony_listeners_to_api_platform_and_the_application(): void
    {
        $container = new ContainerBuilder();
        $container->prependExtensionConfig('cwa_api', self::minimalConfig());

        (new CwaApiExtension())->prepend($container);

        $enabled = array_column($container->getExtensionConfig('api_platform'), 'use_symfony_listeners');

        self::assertSame([], $enabled);
    }

    public function test_api_platform_maps_the_realtime_resource_by_default(): void
    {
        self::assertContains(realpath(__DIR__ . '/../../src/Realtime/ApiResource'), self::apiPlatformMappingPaths(self::minimalConfig()));
    }

    public function test_api_platform_does_not_map_the_realtime_resource_when_the_channel_is_switched_off(): void
    {
        $config = self::minimalConfig();
        $config['realtime'] = ['enabled' => false];

        $paths = self::apiPlatformMappingPaths($config);

        self::assertNotContains(realpath(__DIR__ . '/../../src/Realtime/ApiResource'), $paths);
        self::assertContains(realpath(__DIR__ . '/../../src/ApiResource'), $paths);
    }

    /**
     * @param array<string, mixed> $config
     *
     * @return list<string|false>
     */
    private static function apiPlatformMappingPaths(array $config): array
    {
        $container = new ContainerBuilder();
        $container->prependExtensionConfig('cwa_api', $config);

        (new CwaApiExtension())->prepend($container);

        return array_map('realpath', array_merge(...array_column(array_column($container->getExtensionConfig('api_platform'), 'mapping'), 'paths')));
    }

    public function test_the_realtime_switch_from_an_env_var_is_refused_by_name_when_mapping_api_platform(): void
    {
        $config = self::minimalConfig();
        $config['realtime'] = ['enabled' => '%env(bool:CWA_REALTIME_ENABLED)%'];

        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('realtime.enabled is fixed when the container is compiled');

        self::apiPlatformMappingPaths($config);
    }

    /**
     * @param array<string, mixed> $config
     */
    #[DataProvider('realtimeHubs')]
    public function test_the_realtime_channel_publishes_through_the_hub_it_names_else_the_configured_hub_else_the_default_hub(array $config, string $hubId): void
    {
        [$container] = $this->load($config + self::minimalConfig());

        self::assertSame($hubId, (string) $container->getAlias(RealtimeEventStateProcessor::HUB_ID));
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string}>
     */
    public static function realtimeHubs(): iterable
    {
        yield 'nothing configured' => [[], HubInterface::class];
        yield 'the configured hub' => [['mercure' => ['hub_name' => 'main']], 'mercure.hub.main'];
        yield 'a realtime hub' => [['mercure' => ['hub_name' => 'main'], 'realtime' => ['hub' => 'realtime']], 'mercure.hub.realtime'];
    }

    public function test_the_realtime_rate_limiter_pool_is_a_framework_pool_over_cache_app_by_default(): void
    {
        self::assertSame(['cache.app'], self::frameworkPoolAdapters([])[RealtimeEventStateProcessor::RATE_LIMITER_POOL]);
    }

    public function test_an_application_can_point_the_realtime_rate_limiter_pool_at_another_adapter(): void
    {
        $pools = self::frameworkPoolAdapters(['cache' => ['pools' => [RealtimeEventStateProcessor::RATE_LIMITER_POOL => ['adapter' => 'cache.adapter.redis']]]]);

        self::assertSame(['cache.adapter.redis'], $pools[RealtimeEventStateProcessor::RATE_LIMITER_POOL]);
    }

    /**
     * @param array<string, mixed> $applicationConfig
     *
     * @return array<string, list<string>>
     */
    private static function frameworkPoolAdapters(array $applicationConfig): array
    {
        $container = new ContainerBuilder();
        $container->prependExtensionConfig('cwa_api', self::minimalConfig());

        (new CwaApiExtension())->prepend($container);

        $pools = (new Processor())->processConfiguration(new FrameworkConfiguration(false), [...$container->getExtensionConfig('framework'), $applicationConfig])['cache']['pools'];

        return array_map(static fn (array $pool): array => $pool['adapters'] ?? [$pool['adapter']], $pools);
    }

    private function load(array $config, bool $imagineEnabled = false): array
    {
        $container = new ContainerBuilder();
        $container->setParameter('kernel.project_dir', sys_get_temp_dir());
        $container->setParameter('kernel.debug', false);
        $container->setParameter('cwa_api.imagine_enabled', $imagineEnabled);

        $errors = [];
        set_error_handler(static function (int $errno, string $message) use (&$errors): bool {
            if (!($errno & self::REPORTED_LEVELS)) {
                return false;
            }

            $errors[] = $message;

            return true;
        });

        try {
            (new CwaApiExtension())->load([$config], $container);
        } finally {
            restore_error_handler();
        }

        return [$container, $errors];
    }

    private function argument(ContainerBuilder $container, string $id, string $argument): mixed
    {
        $definition = $container->findDefinition($id);
        self::assertInstanceOf(Definition::class, $definition);

        return $definition->getArgument($argument);
    }

    public function test_by_default_purging_all_dispatches_no_warm(): void
    {
        [$container] = $this->load(self::minimalConfig());

        self::assertArrayNotHasKey('$warmDispatcher', $container->findDefinition('cwa_api.http_cache.purge_all')->getArguments());
    }

    public function test_an_enabled_warm_after_purge_reaches_the_purge_all_service_and_the_handler(): void
    {
        $config = self::minimalConfig();
        $config['http_cache']['warm_after_purge'] = ['base_url' => 'https://cache.test', 'max_time' => 15, 'concurrency' => 3, 'timeout' => 9, 'limit' => 50, 'requests_per_connection' => 3];

        [$container, $errors] = $this->load($config);

        self::assertSame([], $errors);
        $dispatcher = $this->argument($container, 'cwa_api.http_cache.purge_all', '$warmDispatcher');
        self::assertInstanceOf(Reference::class, $dispatcher);
        self::assertSame('cwa_api.http_cache.warm_dispatcher', (string) $dispatcher);
        $handler = 'cwa_api.message_handler.warm_http_cache';
        self::assertSame('https://cache.test', $this->argument($container, $handler, '$baseUrl'));
        self::assertSame(15.0, $this->argument($container, $handler, '$maxTime'));
        self::assertSame(3, $this->argument($container, $handler, '$concurrency'));
        self::assertSame(9.0, $this->argument($container, $handler, '$timeout'));
        self::assertSame(50, $this->argument($container, $handler, '$limit'));
        self::assertSame(3, $this->argument($container, $handler, '$requestsPerConnection'));
    }

    public function test_with_imagine_enabled_both_filter_callers_generate_through_the_memory_guard(): void
    {
        [$container] = $this->load(self::minimalConfig(), true);

        $generator = $container->findDefinition(ImagineFilterGenerator::class);
        self::assertSame(ImagineFilterGenerator::class, $generator->getClass());
        self::assertEquals(
            [
                '$filterService' => new Reference('liip_imagine.service.filter'),
                '$cacheManager' => new Reference('liip_imagine.cache.manager'),
                '$cacheControl' => new Reference(UploadableCacheControl::class),
                '$memoryLimit' => new Reference(PhpMemoryLimit::class),
                '$driverService' => '%liip_imagine.driver_service%',
                '$memoryLimitCeiling' => '320M',
                '$logger' => new Reference('logger', ContainerInterface::NULL_ON_INVALID_REFERENCE),
            ],
            $generator->getArguments()
        );
        self::assertEquals(new Reference(ImagineFilterGenerator::class), $this->argument($container, MediaObjectFactory::class, '$imagineFilterGenerator'));
        self::assertEquals(new Reference(ImagineFilterGenerator::class), $this->argument($container, UploadableFileManager::class, '$imagineFilterGenerator'));
        self::assertEquals(new Reference('liip_imagine.cache.manager'), $this->argument($container, UploadableFileManager::class, '$imagineCacheManager'));
    }

    public function test_the_upload_cache_control_reaches_its_service_and_every_writer(): void
    {
        $config = self::minimalConfig();
        $config['uploadable']['cache_control'] = ['original' => 'public, max-age=60', 'imagine' => null];

        [$container] = $this->load($config, true);

        self::assertSame('public, max-age=60', $this->argument($container, UploadableCacheControl::class, '$original'));
        self::assertNull($this->argument($container, UploadableCacheControl::class, '$imagine'));
        self::assertEquals(new Reference(UploadableCacheControl::class), $this->argument($container, UploadableFileManager::class, 5));
        self::assertEquals(new Reference(UploadableCacheControl::class), $this->argument($container, ImagineFilterGenerator::class, '$cacheControl'));
    }

    public function test_the_default_upload_cache_control_reaches_its_service(): void
    {
        [$container] = $this->load(self::minimalConfig());

        self::assertSame('public, max-age=31536000, immutable', $this->argument($container, UploadableCacheControl::class, '$original'));
        self::assertSame('public, max-age=2592000', $this->argument($container, UploadableCacheControl::class, '$imagine'));
    }

    public function test_the_upload_limits_are_one_service_given_to_the_upload_validators_and_the_orphaned_file_scan(): void
    {
        $config = self::minimalConfig();
        $config['uploadable']['image_max_pixels'] = 300000;
        $config['uploadable']['image_max_size'] = '20M';
        $config['uploadable']['profiles'] = ['document' => ['max_size' => '10M', 'mime_types' => ['application/pdf']]];

        [$container] = $this->load($config);

        $limits = $container->findDefinition(UploadLimits::class);
        self::assertSame(UploadLimits::class, $limits->getClass());
        self::assertSame('cwa_api.helper.upload_limits', (string) $container->getAlias(UploadLimits::class));
        self::assertSame(['$imageMaxPixels' => 300000, '$imageMaxSize' => '20M', '$profiles' => ['document' => ['max_size' => '10M', 'mime_types' => ['application/pdf']]]], $limits->getArguments());
        foreach ([UploadedImageValidator::class => 'cwa_api.validator.uploaded_image', UploadedFileValidator::class => 'cwa_api.validator.uploaded_file'] as $class => $id) {
            $validator = $container->findDefinition($class);
            self::assertSame($class, $validator->getClass());
            self::assertTrue($validator->hasTag('validator.constraint_validator'));
            self::assertSame($id, (string) $container->getAlias($class));
            self::assertSame(['$limits' => 'cwa_api.helper.upload_limits'], array_map('strval', $validator->getArguments()));
        }
        self::assertSame('cwa_api.helper.upload_limits', (string) $this->argument($container, UploadableConstraintScanner::class, '$limits'));
    }

    public function test_by_default_the_upload_limits_are_the_default_pixel_limit_with_no_size_limit_and_no_profiles(): void
    {
        [$container] = $this->load(self::minimalConfig());

        self::assertSame(['$imageMaxPixels' => 30000000, '$imageMaxSize' => null, '$profiles' => []], $container->findDefinition(UploadLimits::class)->getArguments());
    }

    public function test_with_imagine_enabled_the_generate_command_is_registered_with_its_helper(): void
    {
        [$container] = $this->load(self::minimalConfig(), true);

        $command = $container->findDefinition(ImagineGenerateCommand::class);
        self::assertSame(ImagineGenerateCommand::class, $command->getClass());
        self::assertFalse($command->isAutoconfigured());
        self::assertSame([['command' => ImagineGenerateCommand::NAME]], $command->getTag('console.command'));
        self::assertEquals(['$generator' => new Reference(ImagineVariantGenerator::class), '$filterConfiguration' => new Reference('liip_imagine.filter.configuration')], $command->getArguments());
        self::assertSame('cwa_api.command.imagine_generate', (string) $container->getAlias(ImagineGenerateCommand::class));

        $generator = $container->findDefinition(ImagineVariantGenerator::class);
        self::assertSame(ImagineVariantGenerator::class, $generator->getClass());
        self::assertFalse($generator->isAutoconfigured());
        self::assertEquals(
            [
                '$registry' => new Reference(ManagerRegistry::class),
                '$uploadableAttributeReader' => new Reference(UploadableAttributeReader::class),
                '$filesystemProvider' => new Reference(FilesystemProvider::class),
                '$flysystemDataLoader' => new Reference(FlysystemDataLoader::class),
                '$fileInfoCacheManager' => new Reference(FileInfoCacheManager::class),
                '$imagineFilterGenerator' => new Reference(ImagineFilterGenerator::class),
                '$batchSize' => 50,
                '$logger' => new Reference('logger', ContainerInterface::NULL_ON_INVALID_REFERENCE),
            ],
            $generator->getArguments()
        );
        self::assertSame('cwa_api.helper.uploadable.imagine_variant_generator', (string) $container->getAlias(ImagineVariantGenerator::class));
    }

    public function test_the_configured_imagine_memory_limit_reaches_the_filter_generator(): void
    {
        $config = self::minimalConfig();
        $config['imagine']['memory_limit'] = null;

        [$container] = $this->load($config, true);

        self::assertNull($container->findDefinition(ImagineFilterGenerator::class)->getArgument('$memoryLimitCeiling'));
    }

    public function test_the_page_ui_component_prefix_command_is_registered_with_its_helper(): void
    {
        [$container] = $this->load(self::minimalConfig());

        $command = $container->findDefinition(PrefixPageUiComponentsCommand::class);
        self::assertSame([['command' => 'cwa:api:prefix-page-ui-components']], $command->getTag('console.command'));
        self::assertEquals([new Reference(PageUiComponentPrefixer::class)], $command->getArguments());
        $prefixer = $container->findDefinition(PageUiComponentPrefixer::class);
        self::assertSame(PageUiComponentPrefixer::class, $prefixer->getClass());
        self::assertEquals([new Reference(PageRepository::class)], $prefixer->getArguments());
    }

    public function test_each_bundle_normalizer_has_its_own_priority_in_a_fixed_order(): void
    {
        [$container] = $this->load(self::minimalConfig());

        $priorities = [];
        foreach ($container->findTaggedServiceIds('serializer.normalizer') as $id => $tags) {
            if (str_starts_with($id, 'cwa_api.serializer.normalizer.')) {
                self::assertCount(1, $tags, $id);
                $priorities[substr($id, \strlen('cwa_api.serializer.normalizer.'))] = $tags[0]['priority'];
            }
        }
        arsort($priorities);

        self::assertSame([
            'unresolvable_relation' => -390,
            'rich_text' => -398,
            'nested_write' => -399,
            'publishable' => -400,
            'component_group' => -470,
            'layout_manifest' => -471,
            'abstract_resource' => -480,
            'collection' => -481,
            'component_position' => -482,
            'data_uri' => -483,
            'link' => -484,
            'persisted' => -485,
            'page_data' => -486,
            'resource_manifest' => -487,
            'route_children' => -488,
            'route' => -489,
            'template_page' => -490,
            'page_ui_component' => -491,
            'embedded_route' => -492,
            'timestamped' => -493,
            'uploadable' => -494,
            'user' => -495,
            'metadata' => -500,
        ], $priorities);
    }

    public function test_the_page_ui_component_normalizer_runs_before_the_item_denormalizers(): void
    {
        [$container] = $this->load(self::minimalConfig());

        $normalizer = $container->findDefinition(PageUiComponentNormalizer::class);
        self::assertSame(PageUiComponentNormalizer::class, $normalizer->getClass());
        self::assertSame([['priority' => -491]], $normalizer->getTag('serializer.normalizer'));
        self::assertFalse($normalizer->isAutoconfigured());
    }

    public function test_the_embedded_route_denormalizer_runs_before_the_item_denormalizers_with_the_route_repository(): void
    {
        [$container] = $this->load(self::minimalConfig());

        $denormalizer = $container->findDefinition(EmbeddedRouteDenormalizer::class);
        self::assertSame(EmbeddedRouteDenormalizer::class, $denormalizer->getClass());
        self::assertSame([['priority' => -492]], $denormalizer->getTag('serializer.normalizer'));
        self::assertFalse($denormalizer->isAutoconfigured());
        self::assertEquals([new Reference(RouteRepository::class)], $denormalizer->getArguments());
    }

    public function test_the_fixture_load_listener_says_to_generate_variants_only_with_imagine_enabled(): void
    {
        [$withImagine] = $this->load(self::minimalConfig(), true);
        [$withoutImagine] = $this->load(self::minimalConfig());

        self::assertTrue($this->argument($withImagine, FixtureLoadListener::class, '$imagineEnabled'));
        self::assertFalse($this->argument($withoutImagine, FixtureLoadListener::class, '$imagineEnabled'));
    }

    public function test_without_imagine_no_filter_generator_is_registered(): void
    {
        [$container] = $this->load(self::minimalConfig());

        self::assertFalse($container->has(ImagineFilterGenerator::class));
        self::assertFalse($container->has(ImagineVariantGenerator::class));
        self::assertFalse($container->has(ImagineGenerateCommand::class));
        self::assertArrayNotHasKey('$imagineFilterGenerator', $container->findDefinition(MediaObjectFactory::class)->getArguments());
        self::assertArrayNotHasKey('$imagineFilterGenerator', $container->findDefinition(UploadableFileManager::class)->getArguments());
    }

    public function test_loading_the_minimal_config_raises_no_php_errors(): void
    {
        [, $errors] = $this->load(self::minimalConfig());

        self::assertSame([], $errors);
    }

    public function test_email_verification_services_are_never_wired_with_null(): void
    {
        [$container] = $this->load(self::minimalConfig());

        self::assertFalse($this->argument($container, UserChecker::class, '$denyUnverifiedLogin'));
        self::assertFalse($this->argument($container, UserDataProcessor::class, '$initialEmailVerifiedState'));
        self::assertFalse($this->argument($container, UserDataProcessor::class, '$verifyEmailOnRegister'));
        self::assertFalse($this->argument($container, UserDataProcessor::class, '$verifyEmailOnChange'));
    }

    public function test_an_explicit_email_verification_config_reaches_the_services(): void
    {
        $config = self::minimalConfig();
        $config['user']['email_verification'] = [
            'default_value' => false,
            'verify_on_register' => true,
            'verify_on_change' => true,
            'deny_unverified_login' => true,
            'email' => ['default_redirect_path' => '/verify-email/{{ username }}/{{ token }}'],
        ];

        [$container, $errors] = $this->load($config);

        self::assertSame([], $errors);
        self::assertTrue($this->argument($container, UserChecker::class, '$denyUnverifiedLogin'));
        self::assertFalse($this->argument($container, UserDataProcessor::class, '$initialEmailVerifiedState'));
        self::assertTrue($this->argument($container, UserDataProcessor::class, '$verifyEmailOnRegister'));
        self::assertTrue($this->argument($container, UserDataProcessor::class, '$verifyEmailOnChange'));
        self::assertSame(
            '/verify-email/{{ username }}/{{ token }}',
            $this->argument($container, VerifyEmailFactory::class, '$defaultRedirectPath')
        );
    }

    public function test_disabling_email_verification_disables_the_verification_email(): void
    {
        $config = self::minimalConfig();
        $config['user']['email_verification'] = false;

        [$container] = $this->load($config);

        self::assertFalse($this->argument($container, VerifyEmailFactory::class, '$enabled'));
    }

    public function test_the_verification_email_is_enabled_by_default(): void
    {
        [$container] = $this->load(self::minimalConfig());

        self::assertTrue($this->argument($container, VerifyEmailFactory::class, '$enabled'));
    }

    public function test_defaulted_configuration_reaches_the_services_that_consume_it(): void
    {
        [$container] = $this->load(self::minimalConfig());

        self::assertSame('_acb_', $this->argument($container, TablePrefixExtension::class, '$prefix'));
        self::assertSame('_metadata', $this->argument($container, MetadataNormalizer::class, '$metadataKey'));
        self::assertSame(3600, $this->argument($container, UserRepositoryInterface::class, '$passwordRequestTimeout'));
        self::assertSame(86400, $this->argument($container, UserRepositoryInterface::class, '$newEmailConfirmTimeout'));
        self::assertSame(86400, $this->argument($container, UserDataProcessor::class, '$passwordResetRepeatTtl'));
        self::assertSame(300, $this->argument($container, UserDataProcessor::class, '$newEmailConfirmationRepeatTtl'));
        self::assertSame(300, $this->argument($container, UserDataProcessor::class, '$emailVerificationRepeatTtl'));
        self::assertSame(604800, $container->getParameter('cwa_api.refresh_token.ttl'));

        self::assertSame([], $this->argument($container, RouteExtension::class, '$config'));
        self::assertSame([], $this->argument($container, RouteVoter::class, '$config'));
        foreach ([RoutableExtension::class, RoutableVoter::class, ComponentVoter::class] as $routableSecured) {
            self::assertSame("(is_granted('ROLE_CMS_EDITOR')) or (is_granted('ROLE_CMS_ADMIN'))", $this->argument($container, $routableSecured, '$securityStr'));
        }
        foreach ([[PublishableStatusChecker::class, '$publishPermission'], [SiteConfigParameterVoter::class, '$permission'], [ContentWriteSecurityResourceMetadataCollectionFactory::class, '$publishPermission']] as [$published, $argument]) {
            self::assertSame("is_granted('ROLE_CMS_ADMIN')", $this->argument($container, $published, $argument));
        }
        foreach ([[PublishableStatusChecker::class, '$draftPermission'], [ContentWriteSecurityResourceMetadataCollectionFactory::class, '$draftPermission']] as [$drafted, $argument]) {
            self::assertSame("is_granted('ROLE_CMS_EDITOR')", $this->argument($container, $drafted, $argument));
        }
        foreach ([[RouteExtension::class, '$publicationPermission'], [RouteVoter::class, '$publicationPermission'], [RouteNormalizer::class, '$publicationPermission'], [MercureAuthorization::class, '$realtimeSecurity']] as [$draftRead, $argument]) {
            self::assertSame("(is_granted('ROLE_CMS_EDITOR')) or (is_granted('ROLE_CMS_ADMIN'))", $this->argument($container, $draftRead, $argument));
        }

        self::assertSame('%lexik_jwt_authentication.token_ttl%', $container->findDefinition(MercureAuthorization::class)->getArgument(9));
        self::assertSame('cookieLifetime', new \ReflectionMethod(MercureAuthorization::class, '__construct')->getParameters()[9]->getName());
        self::assertEquals(new Reference(HubRegistry::class), $container->findDefinition(MercureAuthorization::class)->getArgument(5));
        self::assertSame('hubRegistry', new \ReflectionMethod(MercureAuthorization::class, '__construct')->getParameters()[5]->getName());
        self::assertEquals(new Reference('logger', ContainerInterface::NULL_ON_INVALID_REFERENCE), $container->findDefinition(MercureAuthorization::class)->getArgument(14));
        self::assertSame('logger', new \ReflectionMethod(MercureAuthorization::class, '__construct')->getParameters()[14]->getName());
        self::assertSame(Cookie::SAMESITE_STRICT, $this->argument($container, MercureAuthorization::class, '$cookieSameSite'));
        self::assertNull($this->argument($container, MercureAuthorization::class, '$hubName'));
        self::assertNull($container->getParameter(PublishableAwareHubCompilerPass::HUB_NAME_PARAMETER));
        self::assertTrue($this->argument($container, MercureAuthorization::class, '$realtimeEnabled'));
        self::assertTrue($container->hasDefinition(RealtimeEventStateProcessor::class));
        self::assertFalse($this->argument($container, MercureAuthorization::class, '$secureSubscriptions'));

        self::assertSame(
            [Route::class, RoutableInterface::class, ResourceManifest::class],
            $this->argument($container, 'cwa_api.event_listener.api.cache_headers', '$scheduledExpiryResourceClasses')
        );

        self::assertSame(
            [SiteConfigParameter::class],
            $this->argument($container, 'cwa_api.http_cache.tags', '$purgeRenderedHtmlClasses')
        );

        self::assertFalse($this->argument($container, UploadableAttributeReader::class, '$imagineBundleEnabled'));
    }

    public function test_explicit_configuration_reaches_the_services_that_consume_it(): void
    {
        $config = self::minimalConfig();
        $config['table_prefix'] = 'app_';
        $config['metadata_key'] = '_meta';
        $config['routable_security'] = "is_granted('ROLE_ADMIN')";
        $config['publishable'] = ['permission' => "is_granted('ROLE_ADMIN')"];
        $config['route_security'] = [['route' => '/user-area*', 'security' => "is_granted('ROLE_USER')"]];
        $config['mercure'] = ['hub_name' => 'default', 'secure_subscriptions' => true, 'cookie' => ['samesite' => Cookie::SAMESITE_LAX]];
        $config['realtime'] = ['enabled' => false];
        $config['http_cache'] = ['scheduled_expiry_resource_classes' => [ResourceManifest::class], 'purge_rendered_html_classes' => [ComponentPosition::class]];
        $config['user']['password_reset'] = ['repeat_ttl_seconds' => 60, 'request_timeout_seconds' => 120];
        $config['user']['new_email_confirmation'] = ['request_timeout_seconds' => 180, 'repeat_ttl_seconds' => 240];
        $config['user']['email_verification'] = ['repeat_ttl_seconds' => 270];

        [$container, $errors] = $this->load($config);

        self::assertSame([], $errors);
        self::assertSame('app_', $this->argument($container, TablePrefixExtension::class, '$prefix'));
        self::assertSame('_meta', $this->argument($container, MetadataNormalizer::class, '$metadataKey'));
        self::assertSame('App\Entity\User', $this->argument($container, UserRepositoryInterface::class, '$entityClass'));
        self::assertSame('App\Entity\User', $this->argument($container, UserFactory::class, '$userClass'));
        self::assertSame(120, $this->argument($container, UserRepositoryInterface::class, '$passwordRequestTimeout'));
        self::assertSame(180, $this->argument($container, UserRepositoryInterface::class, '$newEmailConfirmTimeout'));
        self::assertSame(60, $this->argument($container, UserDataProcessor::class, '$passwordResetRepeatTtl'));
        self::assertSame(240, $this->argument($container, UserDataProcessor::class, '$newEmailConfirmationRepeatTtl'));
        self::assertSame(270, $this->argument($container, UserDataProcessor::class, '$emailVerificationRepeatTtl'));

        self::assertSame($config['route_security'], $this->argument($container, RouteVoter::class, '$config'));
        self::assertSame("is_granted('ROLE_ADMIN')", $this->argument($container, RoutableVoter::class, '$securityStr'));
        self::assertSame("is_granted('ROLE_CMS_EDITOR')", $this->argument($container, PublishableStatusChecker::class, '$draftPermission'));
        self::assertSame("is_granted('ROLE_ADMIN')", $this->argument($container, PublishableStatusChecker::class, '$publishPermission'));
        self::assertSame("is_granted('ROLE_ADMIN')", $this->argument($container, SiteConfigParameterVoter::class, '$permission'));

        self::assertSame(Cookie::SAMESITE_LAX, $this->argument($container, MercureAuthorization::class, '$cookieSameSite'));
        self::assertSame('default', $this->argument($container, MercureAuthorization::class, '$hubName'));
        self::assertSame('default', $container->getParameter(PublishableAwareHubCompilerPass::HUB_NAME_PARAMETER));
        self::assertFalse($this->argument($container, MercureAuthorization::class, '$realtimeEnabled'));
        self::assertTrue($this->argument($container, MercureAuthorization::class, '$secureSubscriptions'));
        self::assertSame([Route::class, RoutableInterface::class, ResourceManifest::class], $this->argument($container, 'cwa_api.event_listener.api.cache_headers', '$scheduledExpiryResourceClasses'));
        self::assertSame([SiteConfigParameter::class, ComponentPosition::class], $this->argument($container, 'cwa_api.http_cache.tags', '$purgeRenderedHtmlClasses'));
    }

    public function test_a_draft_permission_apart_from_publishing_reaches_draft_reads_and_publishing_stays_with_the_publish_permission(): void
    {
        $config = self::minimalConfig();
        $config['publishable'] = ['permission' => "is_granted('ROLE_ADMIN')", 'draft_permission' => "is_granted('ROLE_DRAFTER')"];

        [$container, $errors] = $this->load($config);

        self::assertSame([], $errors);
        $draft = "(is_granted('ROLE_DRAFTER')) or (is_granted('ROLE_ADMIN'))";
        self::assertSame("is_granted('ROLE_DRAFTER')", $this->argument($container, PublishableStatusChecker::class, '$draftPermission'));
        self::assertSame("is_granted('ROLE_ADMIN')", $this->argument($container, PublishableStatusChecker::class, '$publishPermission'));
        self::assertSame("is_granted('ROLE_DRAFTER')", $this->argument($container, ContentWriteSecurityResourceMetadataCollectionFactory::class, '$draftPermission'));
        self::assertSame("is_granted('ROLE_ADMIN')", $this->argument($container, ContentWriteSecurityResourceMetadataCollectionFactory::class, '$publishPermission'));
        self::assertSame($draft, $this->argument($container, RouteExtension::class, '$publicationPermission'));
        self::assertSame($draft, $this->argument($container, RouteVoter::class, '$publicationPermission'));
        self::assertSame($draft, $this->argument($container, RouteNormalizer::class, '$publicationPermission'));
        self::assertSame($draft, $this->argument($container, MercureAuthorization::class, '$realtimeSecurity'));
        self::assertSame($draft, $this->argument($container, RoutableVoter::class, '$securityStr'));
        self::assertSame("is_granted('ROLE_ADMIN')", $this->argument($container, SiteConfigParameterVoter::class, '$permission'));
    }

    public function test_a_routable_security_switched_off_with_null_stays_off(): void
    {
        $config = self::minimalConfig();
        $config['routable_security'] = null;

        [$container, $errors] = $this->load($config);

        self::assertSame([], $errors);
        foreach ([RoutableExtension::class, RoutableVoter::class, ComponentVoter::class] as $routableSecured) {
            self::assertNull($this->argument($container, $routableSecured, '$securityStr'));
        }
    }

    public function test_the_mailer_subjects_default_and_can_be_overridden(): void
    {
        [$container] = $this->load(self::minimalConfig());

        self::assertSame('Please verify your email', $this->argument($container, VerifyEmailFactory::class, '$subject'));
        self::assertSame('Your password reset request', $this->argument($container, PasswordResetEmailFactory::class, '$subject'));
        self::assertSame('Please confirm your new email address', $this->argument($container, ChangeEmailConfirmationEmailFactory::class, '$subject'));
        self::assertSame('Welcome to {{ website_name }}', $this->argument($container, WelcomeEmailFactory::class, '$subject'));
        self::assertTrue($this->argument($container, WelcomeEmailFactory::class, '$enabled'));
        self::assertSame(['website_name' => 'Test Website', 'email_logo' => '@CwaApi/assets/images/email_logo.png', 'email_logo_width' => null], $this->argument($container, UserMailer::class, '$context'));

        self::assertTrue($this->argument($container, PasswordResetEmailFactory::class, '$enabled'));
        self::assertTrue($this->argument($container, ChangeEmailConfirmationEmailFactory::class, '$enabled'));
        self::assertSame('Your email address is being changed', $this->argument($container, ChangeEmailNoticeEmailFactory::class, '$subject'));
        self::assertTrue($this->argument($container, ChangeEmailNoticeEmailFactory::class, '$enabled'));
    }

    public function test_the_password_changed_email_subject_and_switch_reach_its_factory(): void
    {
        $config = self::minimalConfig();
        $config['user']['emails'] = ['password_changed' => ['enabled' => false, 'subject' => 'Changed']];

        [$container] = $this->load($config);

        self::assertSame('Changed', $this->argument($container, PasswordChangedEmailFactory::class, '$subject'));
        self::assertFalse($this->argument($container, PasswordChangedEmailFactory::class, '$enabled'));
    }

    public function test_the_personal_data_export_reads_sessions_of_the_refresh_token_class_whatever_the_storage(): void
    {
        $config = self::minimalConfig();
        $config['refresh_token']['options'] = ['class' => 'App\\Entity\\RefreshToken'];
        [$container] = $this->load($config);

        self::assertFalse($container->hasDefinition(RefreshTokenRepository::class));
        self::assertSame('App\\Entity\\RefreshToken', $container->getDefinition('cwa_api.privacy.export')->getArgument('$refreshTokenClass'));
    }

    public function test_the_personal_data_export_reads_no_sessions_without_a_refresh_token_class(): void
    {
        [$container] = $this->load(self::minimalConfig());

        self::assertNull($container->getDefinition('cwa_api.privacy.export')->getArgument('$refreshTokenClass'));
    }

    public function test_the_audit_log_reader_resolves_users_of_the_configured_class(): void
    {
        [$container] = $this->load(self::minimalConfig());

        self::assertSame('App\\Entity\\User', $container->getDefinition('cwa_api.audit_log.reader')->getArgument('$userClass'));
    }

    public function test_the_password_policy_reaches_the_rules_endpoint_and_the_user_class_the_unknown_user_timing(): void
    {
        $config = self::minimalConfig();
        $config['user']['password_policy'] = ['min_length' => 16, 'not_compromised' => false];

        [$container] = $this->load($config);

        $action = $container->getDefinition('cwa_api.security.password_policy_action');
        self::assertSame([16, false], [$action->getArgument('$minLength'), $action->getArgument('$notCompromised')]);
        self::assertSame('App\\Entity\\User', $container->getDefinition('cwa_api.security.unknown_user_timing_listener')->getArgument('$userClass'));
    }

    public function test_every_enabled_provider_is_wired_by_name_to_the_shared_http_client_and_id_token_validator(): void
    {
        [$container] = $this->load([
            'sso' => [
                'api_origin' => 'https://api.a.test',
                'front_end_origin' => 'https://www.a.test',
                'google' => ['enabled' => true, 'client_id' => 'g-id', 'client_secret' => 'g-secret', 'allowed_domains' => ['B.test', 'b.test', 'C.test']],
                'microsoft' => ['enabled' => true, 'client_id' => 'm-id', 'client_secret' => 'm-secret', 'tenant' => 'organizations', 'allowed_tenants' => ['AAAAAAAA-1111-4111-8111-111111111111', 'aaaaaaaa-1111-4111-8111-111111111111', 'bbbbbbbb-1111-4111-8111-111111111111'], 'allowed_domains' => ['B.test']],
                'github' => ['enabled' => true, 'client_id' => 'h-id', 'client_secret' => 'h-secret'],
                'oidc' => ['okta' => ['label' => 'Company', 'issuer' => 'https://idp.a.test', 'client_id' => 'o-id', 'client_secret' => 'o-secret', 'scopes' => ['openid', 'openid', 'email'], 'allowed_domains' => ['D.test', 'd.test', 'E.test']]],
            ],
            'user' => ['class_name' => 'App\Entity\User', 'email_links' => ['default_origin' => 'https://default.a.test']],
        ] + self::minimalConfig());
        $id = 'cwa_api.sso.';

        self::assertTrue($container->getDefinition($id . 'route_loader')->getArgument('$isEnabled'));
        self::assertSame('https://www.a.test', $container->getDefinition($id . 'urls')->getArgument('$frontEndOrigin'));
        self::assertSame('http_client', (string) $container->getAlias($id . 'http_client'));
        self::assertEquals(['$client' => new Reference($id . 'http_client')], $container->getDefinition($id . 'http')->getArguments());
        self::assertEquals(['$client' => new Reference($id . 'http_client'), '$cache' => new Reference(JwksProvider::POOL), '$clock' => new Reference('clock')], $container->getDefinition($id . 'jwks')->getArguments());
        self::assertEquals(['$jwks' => new Reference($id . 'jwks'), '$clock' => new Reference('clock')], $container->getDefinition($id . 'id_tokens')->getArguments());
        self::assertEquals(['$client' => new Reference($id . 'http_client'), '$cache' => new Reference(JwksProvider::POOL), '$logger' => new Reference('logger', ContainerInterface::NULL_ON_INVALID_REFERENCE)], $container->getDefinition($id . 'oidc_discovery')->getArguments());

        $google = $container->getDefinition($id . 'provider.google');
        self::assertSame(GoogleProvider::class, $google->getClass());
        self::assertEquals(['$http' => new Reference($id . 'http'), '$idTokens' => new Reference($id . 'id_tokens'), '$clientId' => 'g-id', '$clientSecret' => 'g-secret', '$allowedDomains' => ['b.test', 'c.test']], $google->getArguments());
        $microsoft = $container->getDefinition($id . 'provider.microsoft');
        self::assertSame(MicrosoftProvider::class, $microsoft->getClass());
        self::assertEquals(['$http' => new Reference($id . 'http'), '$idTokens' => new Reference($id . 'id_tokens'), '$clientId' => 'm-id', '$clientSecret' => 'm-secret', '$tenant' => 'organizations', '$allowedTenants' => ['aaaaaaaa-1111-4111-8111-111111111111', 'bbbbbbbb-1111-4111-8111-111111111111'], '$allowedDomains' => ['b.test']], $microsoft->getArguments());
        $github = $container->getDefinition($id . 'provider.github');
        self::assertSame(GitHubProvider::class, $github->getClass());
        self::assertEquals(['$http' => new Reference($id . 'http'), '$clientId' => 'h-id', '$clientSecret' => 'h-secret'], $github->getArguments());
        $okta = $container->getDefinition($id . 'provider.oidc.okta');
        self::assertSame(['openid', 'email'], $okta->getArgument('$scopes'));
        self::assertSame(['d.test', 'e.test'], $okta->getArgument('$allowedDomains'));
        self::assertSame(
            [$id . 'provider.google', $id . 'provider.microsoft', $id . 'provider.github', $id . 'provider.oidc.okta'],
            array_map(strval(...), $container->getDefinition($id . 'providers')->getArgument('$providers')),
        );
    }

    public function test_the_sso_front_end_origin_defaults_to_the_email_links_default_origin(): void
    {
        [$container] = $this->load([
            'sso' => ['api_origin' => 'https://api.a.test', 'github' => ['enabled' => true, 'client_id' => 'h-id', 'client_secret' => 'h-secret']],
            'user' => ['class_name' => 'App\Entity\User', 'email_links' => ['default_origin' => 'https://default.a.test']],
        ] + self::minimalConfig());

        self::assertSame('https://default.a.test', $container->getDefinition('cwa_api.sso.urls')->getArgument('$frontEndOrigin'));
    }

    public function test_with_no_provider_enabled_the_sso_routes_are_off_and_no_provider_is_wired(): void
    {
        [$container] = $this->load(self::minimalConfig());

        self::assertFalse($container->getDefinition('cwa_api.sso.route_loader')->getArgument('$isEnabled'));
        self::assertSame([], $container->getDefinition('cwa_api.sso.providers')->getArgument('$providers'));
        self::assertFalse($container->hasDefinition('cwa_api.sso.http'));
    }

    public function test_the_audit_log_alerter_gets_only_the_alert_rules(): void
    {
        [$container] = $this->load(self::minimalConfig());

        self::assertSame(AuditLogAlerter::RULES, array_keys($container->getDefinition('cwa_api.audit_log.alerter')->getArgument('$rules')));
    }

    public function test_the_idle_timeout_roles_reach_their_service_once_each_as_a_list(): void
    {
        $config = self::minimalConfig();
        $config['user']['idle_timeout'] = ['roles' => ['ROLE_A', 'ROLE_A', 'ROLE_B']];

        [$container] = $this->load($config);

        self::assertSame(['ROLE_A', 'ROLE_B'], $container->getDefinition('cwa_api.session.idle_timeout')->getArgument('$roles'));
    }

    public function test_the_route_security_reaches_the_public_content_reader(): void
    {
        $config = self::minimalConfig();
        $config['route_security'] = [['route' => '/members*', 'security' => "is_granted('ROLE_USER')"]];

        [$container] = $this->load($config);

        self::assertSame($config['route_security'], $container->getDefinition('cwa_api.http_cache.public_content_reader')->getArgument('$routeSecurity'));
    }

    public function test_the_change_history_routes_are_loaded_and_its_reader_resolves_users_of_the_configured_class(): void
    {
        [$container] = $this->load(self::minimalConfig());

        $loader = $container->getDefinition('cwa_api.change_history.route_loader');
        self::assertTrue($loader->getArgument('$isEnabled'));
        self::assertTrue($loader->hasTag('routing.route_loader'));
        self::assertSame('App\Entity\User', $container->getDefinition('cwa_api.change_history.reader')->getArgument('$userClass'));
    }

    public function test_the_assistant_sign_in_routes_are_loaded_and_its_built_in_hosts_reach_it_once_each_as_a_list(): void
    {
        [$container] = $this->load(['mcp' => ['enabled' => true, 'api_origin' => 'https://api.example.com', 'sign_in' => ['enabled' => true, 'built_in_hosts' => ['a.example.com', 'a.example.com', 'b.example.com']]]] + self::minimalConfig());

        $loader = $container->getDefinition('cwa_api.mcp.sign_in.route_loader');
        self::assertTrue($loader->getArgument('$isEnabled'));
        self::assertTrue($loader->hasTag('routing.route_loader'));
        self::assertSame(['a.example.com', 'b.example.com'], $container->getDefinition('cwa_api.mcp.sign_in.allowed_hosts')->getArgument('$builtIn'));
    }

    public function test_the_two_factor_configuration_reaches_its_services(): void
    {
        $config = self::minimalConfig();
        $config['two_factor'] = [
            'required_roles' => ['ROLE_A', 'ROLE_A', 'ROLE_B'],
            'enforce_required_roles' => false,
            'setup_skip_days' => 14,
            'trusted_device' => ['enabled' => false, 'lifetime_days' => 7, 'required_roles' => true],
            'passkeys' => ['rp_id' => 'example.com', 'allowed_origins' => ['https://a.example.com', 'https://a.example.com', 'https://b.example.com']],
        ];

        [$container, $errors] = $this->load($config);

        self::assertSame([], $errors);
        $id = 'cwa_api.two_factor.';
        $policy = $container->getDefinition($id . 'policy');
        self::assertEquals(new Reference('security.role_hierarchy'), $policy->getArgument('$roleHierarchy'));
        self::assertSame([['ROLE_A', 'ROLE_B'], false, 7, true, false], [$policy->getArgument('$requiredRoles'), $policy->getArgument('$trustedDeviceEnabled'), $policy->getArgument('$trustedDeviceDays'), $policy->getArgument('$trustedDeviceForRequiredRoles'), $policy->getArgument('$enforceRequiredRoles')]);
        self::assertEquals(new Reference($id . 'setup_skip'), $policy->getArgument('$setupSkip'));
        self::assertSame(14, $container->getDefinition($id . 'setup_skip')->getArgument('$configuredDays'));
        $passkeys = $container->getDefinition($id . 'passkeys');
        self::assertSame(['example.com', 'Test Website', ['https://a.example.com', 'https://b.example.com']], [$passkeys->getArgument('$rpId'), $passkeys->getArgument('$rpName'), $passkeys->getArgument('$allowedOrigins')]);
        self::assertSame('App\Entity\User', $container->getDefinition($id . 'requests')->getArgument('$userClass'));
        self::assertSame('cwa_api.jwt_cookie_provider', (string) $container->getDefinition($id . 'cookies')->getArgument('$jwtCookieProvider'));
        self::assertSame('lexik_jwt_authentication.cookie_provider.api_components', (string) $container->getAlias('cwa_api.jwt_cookie_provider'));
        self::assertSame('router', (string) $container->getDefinition($id . 'cookies')->getArgument('$urlGenerator'));
        self::assertSame('cwa_api.jwt_cookie_provider', (string) $container->getDefinition($id . 'session_cookie_guard')->getArgument('$cookieProvider'));
        self::assertSame($id . 'requests', (string) $container->getDefinition($id . 'session_cookie_guard')->getArgument('$requests'));
        self::assertSame('cwa_api.refresh_token.storage', (string) $container->getDefinition($id . 'session_issuer')->getArgument('$refreshTokens'));
        self::assertSame('app.refresh_token.storage', (string) $container->getAlias('cwa_api.refresh_token.storage'));
        self::assertSame($id . 'proof', (string) $container->getDefinition($id . 'session_issuer')->getArgument('$proof'));
        self::assertSame('Test Website', $container->getDefinition(StartTotpAction::class)->getArgument('$issuer'));
    }

    public function test_a_disabled_change_email_notice_is_wired_as_disabled(): void
    {
        $config = self::minimalConfig();
        $config['user']['emails'] = ['change_email_notice' => ['enabled' => false, 'subject' => 'Changing']];

        [$container] = $this->load($config);

        self::assertFalse($this->argument($container, ChangeEmailNoticeEmailFactory::class, '$enabled'));
        self::assertSame('Changing', $this->argument($container, ChangeEmailNoticeEmailFactory::class, '$subject'));
    }

    public function test_the_login_path_of_the_account_enabled_email_is_login_unless_configured(): void
    {
        $config = self::minimalConfig();
        [$container] = $this->load($config);
        self::assertSame('/login', $this->argument($container, UserEnabledEmailFactory::class, '$defaultRedirectPath'));

        $config['user']['emails'] = ['user_enabled' => ['default_redirect_path' => '/members/sign-in']];
        [$container] = $this->load($config);
        self::assertSame('/members/sign-in', $this->argument($container, UserEnabledEmailFactory::class, '$defaultRedirectPath'));
    }

    public function test_a_disabled_welcome_email_is_wired_as_disabled(): void
    {
        $config = self::minimalConfig();
        $config['user']['emails'] = ['welcome' => ['enabled' => false, 'subject' => 'Hi']];

        [$container] = $this->load($config);

        self::assertFalse($this->argument($container, WelcomeEmailFactory::class, '$enabled'));
        self::assertSame('Hi', $this->argument($container, WelcomeEmailFactory::class, '$subject'));
    }

    public function test_the_welcome_email_uses_the_email_verification_redirect(): void
    {
        $config = self::minimalConfig();
        $config['user']['email_verification'] = [
            'verify_on_register' => true,
            'email' => [
                'default_redirect_path' => '/verify/{{ token }}',
                'redirect_path_query' => 'email_redirect',
            ],
        ];

        [$container] = $this->load($config);

        self::assertSame('/verify/{{ token }}', $this->argument($container, WelcomeEmailFactory::class, '$defaultRedirectPath'));
        self::assertSame('email_redirect', $this->argument($container, WelcomeEmailFactory::class, '$redirectPathQueryKey'));
    }

    public function test_email_links_allow_no_origin_by_default(): void
    {
        [$container] = $this->load(self::minimalConfig());

        self::assertSame([], $this->argument($container, RefererUrlResolver::class, '$allowedOrigins'));
        self::assertNull($this->argument($container, RefererUrlResolver::class, '$defaultOrigin'));
    }

    public function test_email_link_configuration_reaches_the_resolver(): void
    {
        $config = self::minimalConfig();
        $config['user']['email_links'] = [
            'allowed_origins' => ['https://www\.example\.com'],
            'default_origin' => 'https://www.example.com',
        ];

        [$container] = $this->load($config);

        self::assertSame(['https://www\.example\.com'], $this->argument($container, RefererUrlResolver::class, '$allowedOrigins'));
        self::assertSame('https://www.example.com', $this->argument($container, RefererUrlResolver::class, '$defaultOrigin'));
    }

    public function test_with_no_fixture_asset_store_configured_the_factory_is_wired_disabled(): void
    {
        [$container] = $this->load(self::minimalConfig());

        self::assertFalse($this->argument($container, FixtureAssetStoreFactory::class, '$enabled'));
        self::assertSame('local', $this->argument($container, FixtureAssetStoreFactory::class, '$store'));
        self::assertNull($this->argument($container, FixtureAssetStoreFactory::class, '$path'));
        self::assertNull($this->argument($container, FixtureAssetStoreFactory::class, '$adapter'));
        self::assertSame('', $this->argument($container, FixtureAssetStoreFactory::class, '$prefix'));
    }

    public function test_the_fixture_asset_store_configuration_reaches_the_factory(): void
    {
        $config = self::minimalConfig();
        $config['fixtures']['assets'] = ['store' => 'flysystem', 'path' => '/app/assets', 'adapter' => 'gcloud', 'prefix' => 'fixtures/'];

        [$container] = $this->load($config);

        self::assertTrue($this->argument($container, FixtureAssetStoreFactory::class, '$enabled'));
        self::assertSame('flysystem', $this->argument($container, FixtureAssetStoreFactory::class, '$store'));
        self::assertSame('/app/assets', $this->argument($container, FixtureAssetStoreFactory::class, '$path'));
        self::assertSame('gcloud', $this->argument($container, FixtureAssetStoreFactory::class, '$adapter'));
        self::assertSame('fixtures/', $this->argument($container, FixtureAssetStoreFactory::class, '$prefix'));
    }

    public function test_the_orphaned_files_configuration_reaches_the_detector(): void
    {
        $config = self::minimalConfig();
        $config['health_check']['uploadable'] = ['minimum_age' => 60, 'excluded_paths' => ['exports/']];

        [$container] = $this->load($config);

        self::assertSame(60, $this->argument($container, UploadableHealthChecker::class, '$minimumAge'));
        self::assertSame(['exports/'], $this->argument($container, UploadableHealthChecker::class, '$excludedPaths'));
    }

    public function test_no_class_accepts_any_uri_identifier_by_default(): void
    {
        [$container] = $this->load(self::minimalConfig());

        self::assertSame([], $this->argument($container, 'cwa_api.api_platform.uuid_uri_variable_transformer', '$acceptAnyIdentifier'));
    }

    public function test_the_classes_that_accept_any_uri_identifier_reach_the_uuid_transformer(): void
    {
        $config = self::minimalConfig();
        $config['uuid_uri_variables']['accept_any_identifier'] = ['App\\Entity\\Foo'];

        [$container] = $this->load($config);

        self::assertSame(['App\\Entity\\Foo'], $this->argument($container, 'cwa_api.api_platform.uuid_uri_variable_transformer', '$acceptAnyIdentifier'));
    }

    public function test_orphaned_resource_notifications_are_wired_with_no_recipients_by_default(): void
    {
        [$container] = $this->load(self::minimalConfig());

        self::assertSame([], $this->argument($container, ContentOrphanNotifier::class, '$recipients'));
        self::assertSame('/_cwa/orphaned', $this->argument($container, ContentOrphanNotifier::class, '$adminPagePath'));
        self::assertSame('Orphaned resources changed on {{ website_name }}', $this->argument($container, ContentOrphansChangedEmailFactory::class, '$subject'));
        self::assertSame(['website_name' => 'Test Website', 'email_logo' => '@CwaApi/assets/images/email_logo.png', 'email_logo_width' => null], $this->argument($container, ContentOrphansChangedEmailFactory::class, '$context'));
    }

    public function test_orphaned_resource_notification_configuration_reaches_the_notifier(): void
    {
        $config = self::minimalConfig();
        $config['health_check']['content']['notify'] = [
            'recipients' => ['admin@example.com'],
            'admin_page_path' => '/admin/orphans',
            'subject' => 'Orphans',
        ];

        [$container] = $this->load($config);

        self::assertSame(['admin@example.com'], $this->argument($container, ContentOrphanNotifier::class, '$recipients'));
        self::assertSame('/admin/orphans', $this->argument($container, ContentOrphanNotifier::class, '$adminPagePath'));
        self::assertSame('Orphans', $this->argument($container, ContentOrphansChangedEmailFactory::class, '$subject'));
    }

    public function test_emails_with_no_from_are_sent_from_mailer_email_by_default(): void
    {
        [$container] = $this->load(self::minimalConfig());

        self::assertSame('%env(default::MAILER_EMAIL)%', $this->argument($container, MessageEventListener::class, '$from'));
    }

    public function test_the_configured_from_address_is_the_default_after_the_mailer_headers_of_the_application(): void
    {
        $config = self::minimalConfig();
        $config['emails'] = ['from' => 'My Website <website@example.com>'];

        [$container] = $this->load($config);

        self::assertSame('My Website <website@example.com>', $this->argument($container, MessageEventListener::class, '$from'));
        self::assertSame([['event' => MessageEvent::class, 'priority' => -10]], $container->findDefinition(MessageEventListener::class)->getTag('kernel.event_listener'));
    }

    public function test_the_configured_email_logo_reaches_every_email_sender(): void
    {
        $config = self::minimalConfig();
        $config['emails'] = ['logo' => 'emails/logo.png', 'logo_width' => 200];

        [$container] = $this->load($config);

        $expected = ['website_name' => 'Test Website', 'email_logo' => 'emails/logo.png', 'email_logo_width' => 200];
        self::assertSame($expected, $this->argument($container, UserMailer::class, '$context'));
        self::assertSame($expected, $this->argument($container, ContentOrphansChangedEmailFactory::class, '$context'));
    }
}
