<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

use Symfony\Bundle\FrameworkBundle\Kernel\MicroKernelTrait;
use Symfony\Component\Config\Loader\LoaderInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\HttpKernel\Kernel;
use Symfony\Component\Routing\Loader\Configurator\RoutingConfigurator;

/**
 * AppKernel for tests.
 *
 * @author Kévin Dunglas <dunglas@gmail.com>
 */
class AppKernel extends Kernel
{
    use MicroKernelTrait;

    private const CONFIG_EXTS = '.{php,xml,yaml,yml}';

    public function __construct(string $environment, bool $debug, private readonly string $routePrefix = '', private readonly bool $profilerCollect = true, private readonly bool $realtimeEnabled = true, private readonly array $bundleConfig = [], private readonly bool $httpCacheInvalidation = true, private readonly bool $messengerEnabled = true)
    {
        parent::__construct($environment, $debug);

        $this->environment = $_SERVER['APP_ENV'] ?? $environment;
    }

    public function registerBundles(): Iterator
    {
        $contents = require $this->getProjectDir() . '/config/bundles.php';
        foreach ($contents as $class => $envs) {
            if (isset($envs['all']) || isset($envs[$this->environment])) {
                yield new $class();
            }
        }
        if ($this->isMcpEnabled()) {
            self::treatObjectMapperAsARuntimeRequirement();
            yield new Symfony\AI\McpBundle\McpBundle();
        }
    }

    private static function treatObjectMapperAsARuntimeRequirement(): void
    {
        Composer\InstalledVersions::getAllRawData();
        $property = new ReflectionProperty(Composer\InstalledVersions::class, 'installedByVendor');
        $installed = $property->getValue();
        foreach ($installed as $vendorDir => $data) {
            if (isset($data['versions']['symfony/object-mapper'])) {
                $installed[$vendorDir]['versions']['symfony/object-mapper']['dev_requirement'] = false;
            }
        }
        $property->setValue(null, $installed);
    }

    private function isMcpEnabled(): bool
    {
        return $this->bundleConfig['mcp']['enabled'] ?? false;
    }

    private function isAssistantSignInEnabled(): bool
    {
        return $this->isMcpEnabled() && ($this->bundleConfig['mcp']['sign_in']['enabled'] ?? false);
    }

    public function getCacheDir(): string
    {
        return $this->getVarDir() . '/cache/' . $this->environment . self::symfonyListenersSuffix() . self::databaseSuffix() . $this->getRoutePrefixSuffix() . ($this->profilerCollect ? '' : '_no_profiler_collect') . $this->getRealtimeSuffix() . $this->getBundleConfigSuffix() . $this->getHttpCacheInvalidationSuffix() . $this->getMessengerSuffix();
    }

    public static function useSymfonyListeners(): ?bool
    {
        $value = getenv('API_PLATFORM_USE_SYMFONY_LISTENERS');
        if (false === $value || '' === $value) {
            return null;
        }

        return filter_var($value, \FILTER_VALIDATE_BOOL);
    }

    private static function symfonyListenersSuffix(): string
    {
        return match (self::useSymfonyListeners()) {
            null => '',
            true => '_listeners',
            false => '_controller',
        };
    }

    private static function usesDatabaseUrl(): bool
    {
        return !in_array(getenv('FUNCTIONAL_DATABASE_URL'), [false, ''], true);
    }

    private static function databaseSuffix(): string
    {
        return self::usesDatabaseUrl() ? '_database_url' : '';
    }

    private static function processSuffix(): string
    {
        $token = preg_replace('/[^A-Za-z0-9]+/', '', (string) getenv('TEST_TOKEN'));

        return '' === $token ? '' : '/paratest-' . $token;
    }

    private function getVarDir(): string
    {
        return $this->getProjectDir() . '/var' . self::processSuffix();
    }

    protected function getContainerClass(): string
    {
        return parent::getContainerClass() . $this->getRoutePrefixSuffix() . $this->getRealtimeSuffix() . $this->getBundleConfigSuffix() . $this->getHttpCacheInvalidationSuffix() . $this->getMessengerSuffix();
    }

    private function getMessengerSuffix(): string
    {
        return $this->messengerEnabled ? '' : '_no_messenger';
    }

    private function getHttpCacheInvalidationSuffix(): string
    {
        return $this->httpCacheInvalidation ? '' : '_no_cache_invalidation';
    }

    private function getBundleConfigSuffix(): string
    {
        return [] === $this->bundleConfig ? '' : '_config_' . hash('xxh32', serialize($this->bundleConfig));
    }

    private function getRealtimeSuffix(): string
    {
        return $this->realtimeEnabled ? '' : '_realtime_disabled';
    }

    private function getRoutePrefixSuffix(): string
    {
        return '' === $this->routePrefix ? '' : '_' . preg_replace('/[^A-Za-z0-9]+/', '', $this->routePrefix);
    }

    public function getLogDir(): string
    {
        return $this->getVarDir() . '/log';
    }

    public function getProjectDir(): string
    {
        return parent::getProjectDir() . '/tests/Functional/app';
    }

    protected function configureRoutes(RoutingConfigurator $routes): void
    {
        $routes->import($this->getProjectDir() . '/../../../src/Resources/config/routing/*' . self::CONFIG_EXTS)->prefix($this->routePrefix);

        if ($this->isMcpEnabled()) {
            $routes->import('.', 'mcp')->prefix($this->routePrefix);
        }
        $routes->import($this->getProjectDir() . '/../../../src/Resources/config/routing/root/assistant_discovery.php');

        $configDir = $this->getProjectDir() . '/config';
        if (is_dir($configDir . '/routes/')) {
            $routes->import($configDir . '/routes/*' . self::CONFIG_EXTS)->prefix($this->routePrefix);
        }
        if (is_dir($configDir . '/routes/' . $this->environment)) {
            $routes->import($configDir . '/routes/' . $this->environment . '/**/*' . self::CONFIG_EXTS)->prefix($this->routePrefix);
        }
        $routes->import($configDir . '/routes' . self::CONFIG_EXTS)->prefix($this->routePrefix);
    }

    protected function configureContainer(ContainerConfigurator $container, LoaderInterface $loader, ContainerBuilder $builder): void
    {
        $confDir = $this->getProjectDir() . '/config';
        if ($this->isAssistantSignInEnabled()) {
            $container->extension('security', ['firewalls' => [
                'dev' => [],
                'login' => [],
                'assistant' => [
                    'pattern' => '^(/_api)?/mcp$',
                    'stateless' => true,
                    'provider' => 'database',
                    'custom_authenticators' => ['silverback.api_components.mcp.sign_in.authenticator'],
                ],
                'main' => [],
            ]]);
            $container->services()
                ->set('silverback.api_components.mcp.sign_in.http_client', Symfony\Component\HttpClient\MockHttpClient::class)
                ->args([Symfony\Component\DependencyInjection\Loader\Configurator\inline_service(Silverback\ApiComponentsBundle\Tests\Functional\TestBundle\Stub\ClientMetadataStub::class)]);
        }
        $container->services()
            ->set('silverback.api_components.sso.http_client', Symfony\Component\HttpClient\MockHttpClient::class)
            ->args([Symfony\Component\DependencyInjection\Loader\Configurator\inline_service(Silverback\ApiComponentsBundle\Tests\Functional\TestBundle\Stub\SsoProviderStub::class)]);
        $container->import($confDir . '/packages/*' . self::CONFIG_EXTS);
        $container->import($confDir . '/database/' . (self::usesDatabaseUrl() ? 'url' : 'sqlite') . '.yaml');
        if (is_dir($confDir . '/packages/' . $this->environment)) {
            $container->import($confDir . '/packages/' . $this->environment . '/**/*' . self::CONFIG_EXTS);
        }

        $container->import($confDir . '/services' . self::CONFIG_EXTS);
        $container->import($confDir . '/services_' . $this->environment . self::CONFIG_EXTS);

        if (!$this->profilerCollect) {
            $container->extension('framework', ['profiler' => ['collect' => false]]);
        }

        if (!$this->realtimeEnabled) {
            $container->extension('silverback_api_components', ['realtime' => ['enabled' => false]]);
        }

        if ([] !== $this->bundleConfig) {
            $container->extension('silverback_api_components', $this->bundleConfig);
        }

        if ($this->isMcpEnabled()) {
            $container->extension('mcp', ['servers' => [
                'cwa' => ['http' => ['allowed_hosts' => ['example.com', 'locked.example.com']]],
                'default' => ['http' => ['path' => '/other-mcp', 'allowed_hosts' => ['example.com']], 'registry' => '*'],
            ]]);
            $container->services()
                ->set(Silverback\ApiComponentsBundle\Tests\Functional\TestBundle\Mcp\ApplicationTool::class)
                ->tag('mcp.tool', ['method' => 'greet']);
        }

        if (!$this->messengerEnabled) {
            $container->extension('framework', ['messenger' => ['enabled' => false], 'mailer' => ['message_bus' => false]]);
            $container->extension('api_platform', ['messenger' => ['enabled' => false]]);
        }

        if (!$this->httpCacheInvalidation) {
            $container->extension('api_platform', ['http_cache' => ['invalidation' => ['enabled' => false]]]);
        }

        if (null !== $useSymfonyListeners = self::useSymfonyListeners()) {
            $container->extension('api_platform', ['use_symfony_listeners' => $useSymfonyListeners]);
        }
    }
}
