<?php

/*
 * This file is part of the CWA API Bundle
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Cwa\ApiBundle\Tests\DependencyInjection;

use Cwa\ApiBundle\Action\Privacy\UserDeletionAction;
use Cwa\ApiBundle\DependencyInjection\CompilerPass\McpCompilerPass;
use Cwa\ApiBundle\DependencyInjection\Config\EnvAwareScalarNode;
use Cwa\ApiBundle\DependencyInjection\Config\EnvAwareScalarNodeDefinition;
use Cwa\ApiBundle\DependencyInjection\Config\EnvPlaceholder;
use Cwa\ApiBundle\DependencyInjection\Configuration;
use Cwa\ApiBundle\DependencyInjection\CwaApiExtension;
use Cwa\ApiBundle\Fixture\Asset\FixtureAssetStoreFactory;
use Cwa\ApiBundle\Helper\ChangeHistory\ContributorsClaim;
use Cwa\ApiBundle\Helper\HealthCheck\Content\ContentOrphanNotifier;
use Cwa\ApiBundle\Helper\RefererUrlResolver;
use Cwa\ApiBundle\Helper\Sso\Provider\OidcProvider;
use Cwa\ApiBundle\Helper\TwoFactor\TwoFactorPolicy;
use Cwa\ApiBundle\Helper\TwoFactor\TwoFactorSetupSkip;
use Cwa\ApiBundle\Helper\Uploadable\UploadableCacheControl;
use Cwa\ApiBundle\Helper\Uploadable\UploadLimits;
use Cwa\ApiBundle\Helper\User\ActiveSuperAdmins;
use Cwa\ApiBundle\Helper\User\UserDataProcessor;
use Cwa\ApiBundle\Helper\User\UserMailer;
use Cwa\ApiBundle\Imagine\ImagineFilterGenerator;
use Cwa\ApiBundle\Mercure\MercureAuthorization;
use Cwa\ApiBundle\Security\ClientAddressResolverInterface;
use Cwa\ApiBundle\Security\ClientIpAddressResolver;
use Cwa\ApiBundle\Security\UserChecker;
use Cwa\ApiBundle\Tests\Mcp\ApiPlatformMcpSupportTrait;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Config\Definition\BaseNode;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\DependencyInjection\Compiler\MergeExtensionConfigurationPass;
use Symfony\Component\DependencyInjection\Compiler\RegisterEnvVarProcessorsPass;
use Symfony\Component\DependencyInjection\Compiler\ValidateEnvPlaceholdersPass;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Extension\Extension;

#[CoversClass(Configuration::class)]
#[CoversClass(EnvAwareScalarNode::class)]
#[CoversClass(EnvAwareScalarNodeDefinition::class)]
#[CoversClass(EnvPlaceholder::class)]
#[CoversClass(CwaApiExtension::class)]
final class EnvironmentConfigurationTest extends TestCase
{
    use ApiPlatformMcpSupportTrait;

    private const string ENV = 'CWA_CONFIG_TEST';
    private const string WARM_HANDLER = 'cwa_api.message_handler.warm_http_cache';

    protected function tearDown(): void
    {
        BaseNode::resetPlaceholders();
        unset($_ENV[self::ENV]);
    }

    /**
     * @return iterable<string, array{list<string|int>, mixed, string, mixed, string, int|string}>
     */
    public static function optionsFromTheEnvironment(): iterable
    {
        $bool = '%env(bool:CWA_CONFIG_TEST)%';
        $int = '%env(int:CWA_CONFIG_TEST)%';
        $float = '%env(float:CWA_CONFIG_TEST)%';
        $string = '%env(CWA_CONFIG_TEST)%';
        $warm = ['http_cache', 'warm_after_purge'];

        yield 'secure subscriptions' => [['mercure', 'secure_subscriptions'], $bool, '1', true, MercureAuthorization::class, '$secureSubscriptions'];
        yield 'deny unverified login' => [['user', 'email_verification', 'deny_unverified_login'], $bool, '1', true, UserChecker::class, '$denyUnverifiedLogin'];
        yield 'deny unverified login for the last super admin check' => [['user', 'email_verification', 'deny_unverified_login'], $bool, '1', true, ActiveSuperAdmins::class, '$denyUnverifiedLogin'];
        yield 'password reset throttle' => [['user', 'password_reset', 'repeat_ttl_seconds'], $int, '60', 60, UserDataProcessor::class, '$passwordResetRepeatTtl'];
        yield 'new email throttle' => [['user', 'new_email_confirmation', 'repeat_ttl_seconds'], $int, '60', 60, UserDataProcessor::class, '$newEmailConfirmationRepeatTtl'];
        yield 'email verification throttle' => [['user', 'email_verification', 'repeat_ttl_seconds'], $int, '60', 60, UserDataProcessor::class, '$emailVerificationRepeatTtl'];
        yield 'warm base url' => [[...$warm, 'base_url'], $string, 'http://cache', 'http://cache', self::WARM_HANDLER, '$baseUrl'];
        yield 'warm base url around a variable' => [[...$warm, 'base_url'], 'http://%env(CWA_CONFIG_TEST)%:80', 'cache', 'http://cache:80', self::WARM_HANDLER, '$baseUrl'];
        yield 'warm concurrency' => [[...$warm, 'concurrency'], $int, '5', 5, self::WARM_HANDLER, '$concurrency'];
        yield 'warm maximum time' => [[...$warm, 'max_time'], $float, '5.5', 5.5, self::WARM_HANDLER, '$maxTime'];
        yield 'warm timeout' => [[...$warm, 'timeout'], $float, '5.5', 5.5, self::WARM_HANDLER, '$timeout'];
        yield 'warm limit' => [[...$warm, 'limit'], $int, '5', 5, self::WARM_HANDLER, '$limit'];
        yield 'optional warm limit' => [[...$warm, 'limit'], '%env(default::int:CWA_CONFIG_TEST)%', '5', 5, self::WARM_HANDLER, '$limit'];
        yield 'warm requests per connection' => [[...$warm, 'requests_per_connection'], $int, '5', 5, self::WARM_HANDLER, '$requestsPerConnection'];
        yield 'contributors public key' => [['change_history', 'contributors', 'public_key'], $string, 'key', 'key', ContributorsClaim::class, '$publicKey'];
        yield 'imagine memory limit' => [['imagine', 'memory_limit'], $string, '512M', '512M', ImagineFilterGenerator::class, '$memoryLimitCeiling'];
        yield 'upload cache control' => [['uploadable', 'cache_control', 'original'], $string, 'public', 'public', UploadableCacheControl::class, '$original'];
        yield 'uploaded image pixels' => [['uploadable', 'image_max_pixels'], $int, '5', 5, UploadLimits::class, '$imageMaxPixels'];
        yield 'uploaded image size' => [['uploadable', 'image_max_size'], $string, '20M', '20M', UploadLimits::class, '$imageMaxSize'];
        yield 'upload profile size' => [['uploadable', 'profiles', 'document', 'max_size'], $string, '10M', ['document' => ['max_size' => '10M', 'mime_types' => []]], UploadLimits::class, '$profiles'];
        yield 'upload profile type' => [['uploadable', 'profiles', 'document', 'mime_types'], [$string], 'application/pdf', ['document' => ['mime_types' => ['application/pdf'], 'max_size' => null]], UploadLimits::class, '$profiles'];
        yield 'fixture asset store' => [['fixtures', 'assets', 'store'], $string, 'local', 'local', FixtureAssetStoreFactory::class, '$store'];
        yield 'default origin' => [['user', 'email_links', 'default_origin'], $string, 'https://a.test', 'https://a.test', RefererUrlResolver::class, '$defaultOrigin'];
        yield 'default origin around a variable' => [['user', 'email_links', 'default_origin'], 'https://%env(CWA_CONFIG_TEST)%', 'a.test', 'https://a.test', RefererUrlResolver::class, '$defaultOrigin'];
        yield 'allowed origin' => [['user', 'email_links', 'allowed_origins'], [$string], 'https://a', ['https://a'], RefererUrlResolver::class, '$allowedOrigins'];
        yield 'change history age' => [['change_history', 'max_age_days'], $int, '7', 7, 'cwa_api.change_history.purger', '$maxAgeDays'];
        yield 'bin age' => [['bin', 'max_age_days'], $int, '7', 7, 'cwa_api.component_bin.retention', '$maxAgeDays'];
        yield 'password minimum length' => [['user', 'password_policy', 'min_length'], $int, '14', 14, 'cwa_api.security.password_policy_validator', '$minLength'];
        yield 'self deletion' => [['user', 'self_delete', 'enabled'], $bool, '0', false, UserDeletionAction::class, '$selfDeleteEnabled'];
        yield 'session maximum age' => [['user', 'session_max_age_days'], $int, '30', 30, 'cwa_api.session.max_age', '$days'];
        yield 'idle timeout default' => [['user', 'idle_timeout', 'default_minutes'], $int, '15', 15, 'cwa_api.session.idle_timeout', '$defaultMinutes'];
        yield 'breached password check' => [['user', 'password_policy', 'not_compromised'], $bool, '0', false, 'cwa_api.security.password_policy_validator', '$notCompromised'];
        yield 'login throttling' => [['user', 'login_throttling', 'enabled'], $bool, '0', false, 'cwa_api.security.login_throttle_listener', '$enabled'];
        yield 'sign-in limit per user' => [['user', 'login_throttling', 'user_limit'], $int, '8', 8, 'cwa_api.security.login_throttle_listener', '$userLimit'];
        yield 'sign-in limit per network' => [['user', 'login_throttling', 'network_limit'], $int, '200', 200, 'cwa_api.security.login_throttle_listener', '$networkLimit'];
        yield 'email request limit per network' => [['user', 'email_request_limit', 'network_limit'], $int, '30', 30, 'cwa_api.security.email_request_limiter', '$limit'];
        yield 'audit log age' => [['audit_log', 'max_age_days'], $int, '30', 30, 'cwa_api.audit_log.purger', '$maxAgeDays'];
        yield 'audit log address age' => [['audit_log', 'client_address_max_age_days'], $int, '7', 7, 'cwa_api.audit_log.purger', '$clientAddressMaxAgeDays'];
        yield 'change history entries' => [['change_history', 'max_entries'], $int, '500', 500, 'cwa_api.change_history.purger', '$maxEntries'];
        yield 'recipients' => [['health_check', 'content', 'notify', 'recipients'], $string, 'a@a.test,b@b.test', 'a@a.test,b@b.test', ContentOrphanNotifier::class, '$recipients'];
        yield 'two-factor required roles enforced' => [['two_factor', 'enforce_required_roles'], $bool, '0', false, TwoFactorPolicy::class, '$enforceRequiredRoles'];
        yield 'two-factor required roles' => [['two_factor', 'required_roles'], [$string], 'ROLE_ADMIN', ['ROLE_ADMIN'], TwoFactorPolicy::class, '$requiredRoles'];
        yield 'two-factor setup deadline' => [['two_factor', 'enforce_setup_deadline'], $bool, '1', true, TwoFactorSetupSkip::class, '$deadlineEnforced'];
        yield 'two-factor setup deadline in the store' => [['two_factor', 'enforce_setup_deadline'], $bool, '1', true, 'cwa_api.two_factor.store', '$keepFirstSetupSkip'];
        yield 'two-factor setup skip days' => [['two_factor', 'setup_skip_days'], $int, '7', 7, TwoFactorSetupSkip::class, '$configuredDays'];
        yield 'trusted device days' => [['two_factor', 'trusted_device', 'lifetime_days'], $int, '7', 7, TwoFactorPolicy::class, '$trustedDeviceDays'];
        yield 'trusted device for required roles' => [['two_factor', 'trusted_device', 'required_roles'], $bool, '1', true, TwoFactorPolicy::class, '$trustedDeviceForRequiredRoles'];
        yield 'passkey relying party' => [['two_factor', 'passkeys', 'rp_id'], $string, 'example.com', 'example.com', 'cwa_api.two_factor.passkeys', '$rpId'];
        yield 'passkey default origin' => [['user', 'email_links', 'default_origin'], $string, 'https://a.test', 'https://a.test', 'cwa_api.two_factor.passkeys', '$defaultOrigin'];
        yield 'passkey origin' => [['two_factor', 'passkeys', 'allowed_origins'], [$string], 'https://a.test', ['https://a.test'], 'cwa_api.two_factor.passkeys', '$allowedOrigins'];
        yield 'impersonation window' => [['audit_log', 'alerts', 'impersonation_started', 'window_minutes'], $int, '30', 30, 'cwa_api.audit_log.impersonation_listener', '$windowMinutes'];
        yield 'audit log alert recipients' => [['audit_log', 'alerts', 'recipients'], $string, 'a@a.test,b@b.test', 'a@a.test,b@b.test', 'cwa_api.audit_log.alert_mailer', '$recipients'];
        yield 'a recipient in a list' => [['health_check', 'content', 'notify', 'recipients'], [$string, 'b@b.test'], 'a@a.test', ['a@a.test', 'b@b.test'], ContentOrphanNotifier::class, '$recipients'];
    }

    /**
     * @param list<string> $path
     */
    #[DataProvider('optionsFromTheEnvironment')]
    public function test_an_option_can_come_from_the_environment(array $path, mixed $value, string $env, mixed $expected, string $service, int|string $argument): void
    {
        $container = self::compileConfiguration(self::at($path, $value));
        $_ENV[self::ENV] = $env;

        self::assertSame($expected, $container->resolveEnvPlaceholders($container->findDefinition($service)->getArgument($argument), true));
    }

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function switchValues(): iterable
    {
        yield 'on' => ['1', true];
        yield 'off' => ['0', false];
    }

    #[DataProvider('switchValues')]
    public function test_the_warm_after_purging_all_follows_a_switch_from_the_environment(string $env, bool $enabled): void
    {
        $_ENV[self::ENV] = $env;
        $container = self::compileConfiguration(self::at(['http_cache', 'warm_after_purge', 'enabled'], '%env(bool:CWA_CONFIG_TEST)%'));

        self::assertSame($enabled, $container->resolveEnvPlaceholders($container->getDefinition('cwa_api.http_cache.warm_dispatcher')->getArgument('$enabled'), true));
        if ($enabled) {
            self::assertArrayHasKey('$warmDispatcher', $container->getDefinition('cwa_api.http_cache.purge_all')->getArguments());
        }
    }

    public function test_the_refresh_token_ttl_from_the_environment_keeps_its_value(): void
    {
        $container = self::compileConfiguration(['refresh_token' => ['ttl' => '%env(int:CWA_CONFIG_TEST)%']]);
        $_ENV[self::ENV] = '3600';

        self::assertSame(3600, $container->resolveEnvPlaceholders($container->getParameter('cwa_api.refresh_token.ttl'), true));
    }

    public function test_a_typed_option_can_be_a_container_parameter(): void
    {
        $container = self::compileConfiguration(
            ['mercure' => ['secure_subscriptions' => '%app.secure%'], 'enabled_components' => ['form' => '%app.form%'], 'website_name' => '%app.name%'],
            ['app.secure' => true, 'app.form' => false, 'app.name' => 'Tom & Jerry']
        );

        self::assertTrue($container->findDefinition(MercureAuthorization::class)->getArgument('$secureSubscriptions'));
        self::assertSame('Tom & Jerry', $container->findDefinition(UserMailer::class)->getArgument('$context')['website_name']);
    }

    /**
     * @return iterable<string, array{list<string>, mixed, string}>
     */
    public static function compileTimeOptions(): iterable
    {
        yield 'hub name' => [['mercure', 'hub_name'], '%env(CWA_CONFIG_TEST)%', 'mercure.hub_name'];
        yield 'realtime hub' => [['realtime', 'hub'], '%env(CWA_CONFIG_TEST)%', 'realtime.hub'];
        yield 'refresh token handler' => [['refresh_token', 'handler_id'], '%env(CWA_CONFIG_TEST)%', 'refresh_token.handler_id'];
        yield 'refresh token cookie' => [['refresh_token', 'cookie_name'], '%env(CWA_CONFIG_TEST)%', 'refresh_token.cookie_name'];
        yield 'refresh token user provider' => [['refresh_token', 'database_user_provider'], 'users_%env(CWA_CONFIG_TEST)%', 'refresh_token.database_user_provider'];
        yield 'form component' => [['enabled_components', 'form'], '%env(bool:CWA_CONFIG_TEST)%', 'enabled_components.form'];
        yield 'collection component' => [['enabled_components', 'collection'], '%env(bool:CWA_CONFIG_TEST)%', 'enabled_components.collection'];
        yield 'MCP tools' => [['mcp', 'enabled'], '%env(bool:CWA_CONFIG_TEST)%', 'mcp.enabled'];
        yield 'assistant sign-in' => [['mcp', 'sign_in', 'enabled'], '%env(bool:CWA_CONFIG_TEST)%', 'mcp.sign_in.enabled'];
        yield 'live changes by assistants' => [['mcp', 'sign_in', 'live_changes'], '%env(bool:CWA_CONFIG_TEST)%', 'mcp.sign_in.live_changes'];
        yield 'client address resolver' => [['client_address_resolver'], '%env(CWA_CONFIG_TEST)%', 'client_address_resolver'];
        yield 'change history' => [['change_history', 'enabled'], '%env(bool:CWA_CONFIG_TEST)%', 'change_history.enabled'];
        yield 'realtime channel' => [['realtime', 'enabled'], '%env(bool:CWA_CONFIG_TEST)%', 'realtime.enabled'];
        yield 'sign-in with a provider' => [['sso', 'google', 'enabled'], '%env(bool:CWA_CONFIG_TEST)%', 'sso.google.enabled'];
        yield 'sign-in with an OpenID Connect provider' => [['sso', 'oidc', 'okta', 'enabled'], '%env(bool:CWA_CONFIG_TEST)%', 'sso.oidc.<name>.enabled'];
    }

    /**
     * @param list<string> $path
     */
    #[DataProvider('compileTimeOptions')]
    public function test_an_option_fixed_at_compile_time_refuses_an_environment_variable_by_name(array $path, mixed $value, string $name): void
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage($name . ' is fixed when the container is compiled');

        self::compileConfiguration(self::at($path, $value));
    }

    public function test_the_assistant_sign_in_takes_its_origins_from_the_environment(): void
    {
        self::skipIfApiPlatformDoesNotFitTheMcpSdk();
        $origin = '%env(CWA_CONFIG_TEST)%';
        $container = self::compileConfiguration(['mcp' => ['enabled' => true, 'api_origin' => $origin, 'sign_in' => true], 'user' => ['email_links' => ['default_origin' => 'https://www.a.test']]]);
        $_ENV[self::ENV] = 'https://a.test';
        $urls = $container->findDefinition('cwa_api.mcp.sign_in.urls');

        self::assertSame('https://a.test', $container->resolveEnvPlaceholders($urls->getArgument('$apiOrigin'), true));
        self::assertSame('https://www.a.test', $urls->getArgument('$frontEndOrigin'));
        self::assertSame('https://www.a.test', $container->findDefinition('cwa_api.mcp.site_links')->getArgument('$frontEndOrigin'));
        self::assertSame('/_cwa/connect', $urls->getArgument('$connectPath'));

        $container = self::compileConfiguration(['mcp' => ['enabled' => true, 'api_origin' => 'https://a.test', 'front_end_origin' => $origin, 'sign_in' => ['built_in_hosts' => [$origin, 'claude.ai']]]]);
        self::assertSame(['https://a.test', 'claude.ai'], $container->resolveEnvPlaceholders($container->findDefinition('cwa_api.mcp.sign_in.allowed_hosts')->getArgument('$builtIn'), true));
        self::assertSame('https://a.test', $container->resolveEnvPlaceholders($container->findDefinition('cwa_api.mcp.sign_in.urls')->getArgument('$frontEndOrigin'), true));
        self::assertSame('https://a.test', $container->resolveEnvPlaceholders($container->findDefinition('cwa_api.mcp.site_links')->getArgument('$frontEndOrigin'), true));
    }

    /**
     * @return iterable<string, array{?string, ?string, ?string}>
     */
    public static function mcpApiOrigins(): iterable
    {
        yield 'a literal origin' => ['https://api.a.test:8443', null, 'https://api.a.test:8443'];
        yield 'an origin from the environment' => ['%env(CWA_CONFIG_TEST)%', 'https://api.a.test', 'https://api.a.test'];
        yield 'an origin around a variable' => ['https://%env(CWA_CONFIG_TEST)%', 'api.a.test', 'https://api.a.test'];
        yield 'no origin' => [null, null, null];
    }

    #[DataProvider('mcpApiOrigins')]
    public function test_the_mcp_server_allows_the_host_of_the_api_origin(?string $origin, ?string $env, ?string $expected): void
    {
        self::skipIfApiPlatformDoesNotFitTheMcpSdk();
        $container = self::compileConfiguration(['mcp' => ['enabled' => true, 'api_origin' => $origin]]);
        if (null !== $env) {
            $_ENV[self::ENV] = $env;
        }

        self::assertSame($expected, $container->resolveEnvPlaceholders($container->findDefinition(McpCompilerPass::DNS_REBINDING_HOSTS_ID)->getArgument('$apiOrigin'), true));
    }

    public function test_the_mcp_server_hosts_are_not_registered_with_mcp_off(): void
    {
        self::assertFalse(self::compileConfiguration(['mcp' => ['enabled' => false, 'api_origin' => 'https://api.a.test']])->has(McpCompilerPass::DNS_REBINDING_HOSTS_ID));
    }

    public function test_the_cwa_mcp_server_is_prepended_with_its_path_and_tools_only(): void
    {
        self::skipIfApiPlatformDoesNotFitTheMcpSdk();
        $container = new ContainerBuilder();
        $container->registerExtension($extension = new CwaApiExtension());
        $container->registerExtension(new class extends Extension {
            public function load(array $configs, ContainerBuilder $container): void
            {
            }

            public function getAlias(): string
            {
                return 'mcp';
            }
        });
        $container->loadFromExtension('cwa_api', ['website_name' => 'Test Website', 'user' => ['class_name' => 'App\\Entity\\User'], 'mcp' => ['enabled' => true, 'api_origin' => 'https://api.a.test']]);

        $extension->prepend($container);

        self::assertSame([['servers' => ['cwa' => ['http' => ['path' => '/mcp'], 'registry' => ['tools' => [McpCompilerPass::TOOLS_ID]]]]]], $container->getExtensionConfig('mcp'));
    }

    public function test_the_sign_in_and_two_factor_limits_take_the_address_from_the_configured_resolver(): void
    {
        self::assertSame(ClientIpAddressResolver::SERVICE_ID, (string) self::compileConfiguration([])->getAlias(ClientAddressResolverInterface::SERVICE_ID));
        self::assertSame('app.visitor_address', (string) self::compileConfiguration(['client_address_resolver' => 'app.visitor_address'])->getAlias(ClientAddressResolverInterface::SERVICE_ID));

        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('client_address_resolver is fixed when the container is compiled');
        $config = ['client_address_resolver' => '%app.resolver%'];
        self::compileConfiguration($config, ['app.resolver' => '%env(CWA_CONFIG_TEST)%']);
    }

    public function test_sign_in_with_a_provider_takes_its_secrets_and_origins_from_the_environment(): void
    {
        $env = '%env(CWA_CONFIG_TEST)%';
        $container = self::compileConfiguration([
            'sso' => [
                'api_origin' => $env,
                'google' => ['enabled' => true, 'client_id' => $env, 'client_secret' => $env, 'allowed_domains' => ['A.test']],
                'microsoft' => ['enabled' => true, 'client_id' => 'id', 'client_secret' => 'secret', 'tenant' => $env, 'allowed_tenants' => ['AAAAAAAA-1111-4111-8111-111111111111']],
            ],
            'user' => ['email_links' => ['default_origin' => 'https://www.a.test']],
        ]);
        $_ENV[self::ENV] = 'https://api.a.test';

        $google = $container->getDefinition('cwa_api.sso.provider.google');
        self::assertSame(['https://api.a.test', 'https://api.a.test', ['a.test']], $container->resolveEnvPlaceholders([$google->getArgument('$clientId'), $google->getArgument('$clientSecret'), $google->getArgument('$allowedDomains')], true));
        self::assertSame(['aaaaaaaa-1111-4111-8111-111111111111'], $container->getDefinition('cwa_api.sso.provider.microsoft')->getArgument('$allowedTenants'));
        self::assertFalse($container->hasDefinition('cwa_api.sso.provider.github'));
        $urls = $container->getDefinition('cwa_api.sso.urls');
        self::assertSame(['https://api.a.test', 'https://www.a.test', '/login', '/'], $container->resolveEnvPlaceholders([$urls->getArgument('$apiOrigin'), $urls->getArgument('$frontEndOrigin'), $urls->getArgument('$loginPath'), $urls->getArgument('$defaultRedirectPath')], true));
        self::assertTrue($container->getParameter('cwa_api.sso.enabled'));
    }

    public function test_an_oidc_provider_takes_its_issuer_and_client_from_the_environment(): void
    {
        $env = '%env(CWA_CONFIG_TEST)%';
        $container = self::compileConfiguration([
            'sso' => [
                'api_origin' => 'https://api.a.test',
                'oidc' => [
                    'okta' => ['label' => 'Company', 'issuer' => $env, 'client_id' => $env, 'client_secret' => $env, 'scopes' => ['openid', 'email', 'openid'], 'allowed_domains' => ['A.test', 'a.test'], 'auto_link' => false, 'trust_email_without_verified_claim' => true, 'claims' => ['subject' => 'oid']],
                    'off' => false,
                ],
            ],
            'user' => ['email_links' => ['default_origin' => 'https://www.a.test']],
        ]);
        $_ENV[self::ENV] = 'https://idp.a.test';

        $okta = $container->getDefinition('cwa_api.sso.provider.oidc.okta');
        self::assertSame(OidcProvider::class, $okta->getClass());
        self::assertSame(
            ['okta', 'Company', 'https://idp.a.test', 'https://idp.a.test', 'https://idp.a.test', ['openid', 'email'], ['subject' => 'oid', 'email' => 'email', 'email_verified' => 'email_verified'], ['a.test'], false, true],
            $container->resolveEnvPlaceholders([$okta->getArgument('$name'), $okta->getArgument('$label'), $okta->getArgument('$issuer'), $okta->getArgument('$clientId'), $okta->getArgument('$clientSecret'), $okta->getArgument('$scopes'), $okta->getArgument('$claims'), $okta->getArgument('$allowedDomains'), $okta->getArgument('$isAutoLinkEnabled'), $okta->getArgument('$isEmailTrustedWithoutVerifiedClaim')], true),
        );
        self::assertSame(['cwa_api.sso.oidc_discovery', 'cwa_api.sso.http', 'cwa_api.sso.id_tokens'], array_map(strval(...), [$okta->getArgument('$discovery'), $okta->getArgument('$http'), $okta->getArgument('$idTokens')]));
        self::assertFalse($container->hasDefinition('cwa_api.sso.provider.oidc.off'));
        self::assertSame(['cwa_api.sso.provider.oidc.okta'], array_map(strval(...), $container->getDefinition('cwa_api.sso.providers')->getArgument('$providers')));
        self::assertTrue($container->getParameter('cwa_api.sso.enabled'));
    }

    public function test_the_mcp_tools_keep_images_of_the_configured_hosts_only(): void
    {
        self::skipIfApiPlatformDoesNotFitTheMcpSdk();
        $container = self::compileConfiguration(['mcp' => ['enabled' => true, 'api_origin' => 'https://api.a.test', 'image_hosts' => ['%env(CWA_CONFIG_TEST)%', 'cdn.b.test']], 'user' => ['email_links' => ['default_origin' => 'https://www.a.test']]]);
        $_ENV[self::ENV] = 'cdn.a.test';

        self::assertSame(['https://api.a.test', 'https://www.a.test', 'cdn.a.test', 'cdn.b.test'], $container->resolveEnvPlaceholders($container->findDefinition('cwa_api.helper.rich_text_cleaner')->getArgument('$imageHosts'), true));
        self::assertSame(['cwa_api.helper.rich_text_cleaner'], array_map(strval(...), $container->findDefinition('cwa_api.mcp.input_cleaner')->getArguments()));
    }

    public function test_the_last_configuration_wins_when_prepending(): void
    {
        $container = new ContainerBuilder();
        $container->registerExtension($extension = new CwaApiExtension());
        $container->loadFromExtension('cwa_api', ['website_name' => 'First', 'user' => ['class_name' => 'App\\Entity\\User'], 'realtime' => ['enabled' => true]]);
        $container->loadFromExtension('cwa_api', ['website_name' => '%env(CWA_CONFIG_TEST)%', 'realtime' => false]);
        $container->loadFromExtension('cwa_api', ['table_prefix' => 'app_']);

        $extension->prepend($container);

        $config = $container->getExtensionConfig('api_platform')[0];
        self::assertSame('%env(CWA_CONFIG_TEST)%', $config['title']);
        self::assertSame('API for %env(CWA_CONFIG_TEST)%', $config['description']);
        self::assertSame([], array_filter($config['mapping']['paths'], static fn (string $path): bool => str_ends_with($path, '/Realtime/ApiResource')));
    }

    /**
     * @param list<string> $path
     *
     * @return array<string, mixed>
     */
    private static function at(array $path, mixed $value): array
    {
        foreach (array_reverse($path) as $key) {
            $value = [$key => $value];
        }

        return $value;
    }

    /**
     * @param array<string, mixed> $config
     * @param array<string, mixed> $parameters
     */
    private static function compileConfiguration(array $config, array $parameters = []): ContainerBuilder
    {
        $container = new ContainerBuilder();
        foreach (['kernel.project_dir' => sys_get_temp_dir(), 'kernel.debug' => false, 'cwa_api.imagine_enabled' => true, ...$parameters] as $name => $value) {
            $container->setParameter($name, $value);
        }
        $container->registerExtension(new CwaApiExtension());
        $container->registerExtension(new class extends Extension {
            public function load(array $configs, ContainerBuilder $container): void
            {
            }

            public function getAlias(): string
            {
                return 'mcp';
            }
        });
        $container->loadFromExtension('cwa_api', [
            'refresh_token' => ['handler_id' => 'app.refresh_token.storage', 'cookie_name' => 'api_components', 'ttl' => 604800, 'database_user_provider' => 'database'],
            'website_name' => 'Test Website',
            'user' => ['class_name' => 'App\Entity\User'],
        ]);
        $container->loadFromExtension('cwa_api', $config);

        (new MergeExtensionConfigurationPass())->process($container);
        (new RegisterEnvVarProcessorsPass())->process($container);
        (new ValidateEnvPlaceholdersPass())->process($container);

        return $container;
    }
}
