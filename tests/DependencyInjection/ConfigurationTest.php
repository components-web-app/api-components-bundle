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

use Cwa\ApiBundle\ApiResource\ResourceManifest;
use Cwa\ApiBundle\DependencyInjection\Configuration;
use Cwa\ApiBundle\Entity\Core\RoutableInterface;
use Cwa\ApiBundle\Entity\Core\Route;
use Cwa\ApiBundle\Entity\Core\SiteConfigParameter;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Config\Definition\BaseNode;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\Config\Definition\Processor;

/**
 * `user.email_verification` used to declare `isRequired()` children under a node that carries a
 * default value. ArrayNode::finalizeValue() inserts the default and skips finalisation for an
 * omitted child, so those isRequired() checks never ran — the node resolved to `['enabled' => true]`
 * and CwaApiExtension then read keys that were not there, emitting
 * undefined-array-key warnings and wiring services with null. The same declaration made the node
 * impossible to configure partially: supplying anything at all (including `enabled: false`) ran
 * finalisation and hard-failed on the first missing required child.
 *
 * These tests pin the resolved configuration so every key the extension reads is always present.
 *
 * @author Daniel West <daniel@silverback.is>
 */
#[CoversClass(Configuration::class)]
class ConfigurationTest extends TestCase
{
    /**
     * The smallest configuration an application can supply. Everything the bundle does not force
     * the application to declare must resolve to a usable default from here.
     */
    private static function minimalConfig(): array
    {
        return [
            'refresh_token' => [
                'handler_id' => 'cwa_api.refresh_token.storage.doctrine',
                'cookie_name' => 'api_components',
                'ttl' => 604800,
                'database_user_provider' => 'database',
                'options' => ['class' => 'App\\Entity\\RefreshToken'],
            ],
            'website_name' => 'Test Website',
            'user' => ['class_name' => 'App\Entity\User'],
        ];
    }

    #[DataProvider('requiredNodeProvider')]
    public function test_omitting_a_required_node_is_rejected_by_name(string $node): void
    {
        $config = self::minimalConfig();
        unset($config[$node]);

        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage(\sprintf('The child config "%s" under "cwa_api" must be configured.', $node));

        $this->process($config);
    }

    public static function requiredNodeProvider(): iterable
    {
        yield 'user' => ['user'];
        yield 'refresh_token' => ['refresh_token'];
    }

    public function test_publishing_needs_the_cms_admin_role_by_default(): void
    {
        self::assertSame(['permission' => "is_granted('ROLE_CMS_ADMIN')", 'draft_permission' => "is_granted('ROLE_CMS_EDITOR')", 'publish_permission' => null], $this->process(self::minimalConfig())['publishable']);
    }

    public function test_an_empty_publishable_node_takes_the_cms_admin_permission(): void
    {
        $config = self::minimalConfig();
        $config['publishable'] = [];

        self::assertSame(['permission' => "is_granted('ROLE_CMS_ADMIN')", 'draft_permission' => "is_granted('ROLE_CMS_EDITOR')", 'publish_permission' => null], $this->process($config)['publishable']);
    }

    public function test_an_empty_publishable_permission_is_rejected(): void
    {
        $config = self::minimalConfig();
        $config['publishable'] = ['permission' => ''];

        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('cwa_api.publishable.permission');

        $this->process($config);
    }

    public function test_the_publishable_permission_can_be_configured(): void
    {
        $config = self::minimalConfig();
        $config['publishable'] = ['permission' => "is_granted('ROLE_ADMIN')"];

        self::assertSame(['permission' => "is_granted('ROLE_ADMIN')", 'draft_permission' => "is_granted('ROLE_CMS_EDITOR')", 'publish_permission' => null], $this->process($config)['publishable']);
    }

    public function test_drafts_need_the_cms_editor_role_and_publishing_the_permission_unless_configured(): void
    {
        $config = self::minimalConfig();
        $config['publishable'] = ['permission' => "is_granted('ROLE_ADMIN')", 'draft_permission' => "is_granted('ROLE_DRAFTER')"];
        self::assertSame(['permission' => "is_granted('ROLE_ADMIN')", 'draft_permission' => "is_granted('ROLE_DRAFTER')", 'publish_permission' => null], $this->process($config)['publishable']);

        $config['publishable'] = ['publish_permission' => "is_granted('ROLE_SUPER_ADMIN')"];
        self::assertSame(['publish_permission' => "is_granted('ROLE_SUPER_ADMIN')", 'permission' => "is_granted('ROLE_CMS_ADMIN')", 'draft_permission' => "is_granted('ROLE_CMS_EDITOR')"], $this->process($config)['publishable']);
    }

    #[DataProvider('emptyDraftOrPublishPermissions')]
    public function test_an_empty_draft_or_publish_permission_is_rejected(string $key): void
    {
        $config = self::minimalConfig();
        $config['publishable'] = [$key => ''];

        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('cwa_api.publishable.' . $key);

        $this->process($config);
    }

    public static function emptyDraftOrPublishPermissions(): iterable
    {
        yield 'the draft permission' => ['draft_permission'];
        yield 'the publish permission' => ['publish_permission'];
    }

    public function test_routable_security_is_left_to_the_draft_permission_unless_configured(): void
    {
        self::assertArrayNotHasKey('routable_security', $this->process(self::minimalConfig()));
    }

    public function test_routable_security_can_still_be_switched_off_with_null(): void
    {
        $config = self::minimalConfig();
        $config['routable_security'] = null;

        self::assertNull($this->process($config)['routable_security']);
    }

    public function test_a_required_node_still_resolves_its_defaulted_children(): void
    {
        $user = $this->process(self::minimalConfig())['user'];

        self::assertArrayHasKey('email_verification', $user);
        self::assertSame(86400, $user['password_reset']['repeat_ttl_seconds']);
    }

    public function test_the_doctrine_refresh_token_storage_demands_an_entity_class(): void
    {
        $config = self::minimalConfig();
        unset($config['refresh_token']['options']);

        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('cwa_api.refresh_token.options.class');

        $this->process($config);
    }

    public function test_a_custom_refresh_token_storage_needs_no_entity_class(): void
    {
        $config = self::minimalConfig();
        $config['refresh_token']['handler_id'] = 'app.refresh_token.storage';
        unset($config['refresh_token']['options']);

        self::assertSame([], $this->process($config)['refresh_token']['options']);
    }

    public function test_an_empty_user_class_name_is_rejected(): void
    {
        $config = self::minimalConfig();
        $config['user']['class_name'] = '';

        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('cannot contain an empty value');

        $this->process($config);
    }

    private function process(array $config): array
    {
        return (new Processor())->processConfiguration(new Configuration(), [$config]);
    }

    public function test_email_verification_resolves_every_key_the_extension_reads(): void
    {
        $emailVerification = $this->process(self::minimalConfig())['user']['email_verification'];

        self::assertArrayHasKey('deny_unverified_login', $emailVerification);
        self::assertArrayHasKey('default_value', $emailVerification);
        self::assertArrayHasKey('verify_on_register', $emailVerification);
        self::assertArrayHasKey('verify_on_change', $emailVerification);
    }

    public function test_email_verification_defaults_to_doing_nothing(): void
    {
        $emailVerification = $this->process(self::minimalConfig())['user']['email_verification'];

        self::assertFalse($emailVerification['verify_on_register']);
        self::assertFalse($emailVerification['verify_on_change']);
        self::assertFalse($emailVerification['deny_unverified_login']);
        self::assertFalse($emailVerification['default_value']);
    }

    #[DataProvider('emailNodeProvider')]
    public function test_email_redirect_keys_are_always_resolved(string $node): void
    {
        $email = $this->process(self::minimalConfig())['user'][$node]['email'];

        self::assertArrayHasKey('default_redirect_path', $email);
        self::assertArrayHasKey('redirect_path_query', $email);
        self::assertNull($email['default_redirect_path']);
        self::assertNull($email['redirect_path_query']);
        self::assertNotEmpty($email['subject']);
    }

    public static function emailNodeProvider(): iterable
    {
        yield 'email verification' => ['email_verification'];
        yield 'new email confirmation' => ['new_email_confirmation'];
        yield 'password reset' => ['password_reset'];
    }

    public function test_each_email_flow_has_its_own_repeat_throttle_by_default(): void
    {
        $user = $this->process(self::minimalConfig())['user'];

        self::assertSame(86400, $user['password_reset']['repeat_ttl_seconds']);
        self::assertSame(300, $user['new_email_confirmation']['repeat_ttl_seconds']);
        self::assertSame(300, $user['email_verification']['repeat_ttl_seconds']);
    }

    public function test_each_email_flow_repeat_throttle_can_be_configured(): void
    {
        $config = self::minimalConfig();
        $config['user']['password_reset'] = ['repeat_ttl_seconds' => 60];
        $config['user']['new_email_confirmation'] = ['repeat_ttl_seconds' => 120];
        $config['user']['email_verification'] = ['repeat_ttl_seconds' => 180];

        $user = $this->process($config)['user'];

        self::assertSame(60, $user['password_reset']['repeat_ttl_seconds']);
        self::assertSame(120, $user['new_email_confirmation']['repeat_ttl_seconds']);
        self::assertSame(180, $user['email_verification']['repeat_ttl_seconds']);
        self::assertSame(86400, $user['new_email_confirmation']['request_timeout_seconds']);
        self::assertTrue($user['email_verification']['enabled']);
    }

    public function test_a_disabled_email_verification_still_resolves_its_repeat_throttle(): void
    {
        $config = self::minimalConfig();
        $config['user']['email_verification'] = false;

        self::assertSame(300, $this->process($config)['user']['email_verification']['repeat_ttl_seconds']);
    }

    public function test_email_verification_can_be_disabled(): void
    {
        $config = self::minimalConfig();
        $config['user']['email_verification'] = false;

        self::assertFalse($this->process($config)['user']['email_verification']['enabled']);
    }

    public function test_email_verification_can_be_configured_partially(): void
    {
        $config = self::minimalConfig();
        $config['user']['email_verification'] = ['deny_unverified_login' => true];

        $emailVerification = $this->process($config)['user']['email_verification'];

        self::assertTrue($emailVerification['deny_unverified_login']);
        self::assertFalse($emailVerification['verify_on_register']);
    }

    public function test_an_explicit_email_verification_config_is_preserved(): void
    {
        $config = self::minimalConfig();
        $config['user']['email_verification'] = [
            'default_value' => false,
            'verify_on_register' => true,
            'verify_on_change' => true,
            'deny_unverified_login' => true,
            'email' => [
                'redirect_path_query' => 'email_redirect',
                'default_redirect_path' => '/verify-email/{{ username }}/{{ token }}',
                'subject' => 'Verify please',
            ],
        ];

        $emailVerification = $this->process($config)['user']['email_verification'];

        self::assertTrue($emailVerification['enabled']);
        self::assertFalse($emailVerification['default_value']);
        self::assertTrue($emailVerification['verify_on_register']);
        self::assertTrue($emailVerification['verify_on_change']);
        self::assertTrue($emailVerification['deny_unverified_login']);
        self::assertSame('/verify-email/{{ username }}/{{ token }}', $emailVerification['email']['default_redirect_path']);
        self::assertSame('email_redirect', $emailVerification['email']['redirect_path_query']);
        self::assertSame('Verify please', $emailVerification['email']['subject']);
    }

    #[DataProvider('verificationTriggerProvider')]
    public function test_requesting_verification_emails_without_a_redirect_target_is_rejected(string $trigger): void
    {
        $config = self::minimalConfig();
        $config['user']['email_verification'] = [$trigger => true];

        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('user.email_verification.email.default_redirect_path');

        $this->process($config);
    }

    public static function verificationTriggerProvider(): iterable
    {
        yield 'on register' => ['verify_on_register'];
        yield 'on change' => ['verify_on_change'];
    }

    public function test_requesting_verification_emails_with_only_a_redirect_query_key_is_allowed(): void
    {
        $config = self::minimalConfig();
        $config['user']['email_verification'] = [
            'verify_on_register' => true,
            'email' => ['redirect_path_query' => 'email_redirect'],
        ];

        $emailVerification = $this->process($config)['user']['email_verification'];

        self::assertSame('email_redirect', $emailVerification['email']['redirect_path_query']);
        self::assertNull($emailVerification['email']['default_redirect_path']);
    }

    public function test_a_disabled_email_verification_never_demands_a_redirect_target(): void
    {
        $config = self::minimalConfig();
        $config['user']['email_verification'] = ['enabled' => false, 'verify_on_register' => true];

        self::assertFalse($this->process($config)['user']['email_verification']['enabled']);
    }

    public function test_email_links_allow_no_origin_and_have_no_default_origin_by_default(): void
    {
        $emailLinks = $this->process(self::minimalConfig())['user']['email_links'];

        self::assertSame([], $emailLinks['allowed_origins']);
        self::assertNull($emailLinks['default_origin']);
    }

    public function test_email_links_accept_allowed_origin_patterns_and_a_default_origin(): void
    {
        $config = self::minimalConfig();
        $config['user']['email_links'] = [
            'allowed_origins' => ['https://www\.example\.com', 'https://[a-z]+\.example\.com(:8443)?'],
            'default_origin' => 'https://www.example.com',
        ];

        $emailLinks = $this->process($config)['user']['email_links'];

        self::assertSame(['https://www\.example\.com', 'https://[a-z]+\.example\.com(:8443)?'], $emailLinks['allowed_origins']);
        self::assertSame('https://www.example.com', $emailLinks['default_origin']);
    }

    public function test_an_allowed_origin_that_is_not_a_regular_expression_is_rejected(): void
    {
        $config = self::minimalConfig();
        $config['user']['email_links'] = ['allowed_origins' => ['https://(www']];

        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('is not a valid regular expression');

        $this->process($config);
    }

    #[DataProvider('invalidDefaultOriginProvider')]
    public function test_a_default_origin_that_is_not_an_origin_is_rejected(string $defaultOrigin): void
    {
        $config = self::minimalConfig();
        $config['user']['email_links'] = ['default_origin' => $defaultOrigin];

        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('must be a scheme and host with an optional port');

        $this->process($config);
    }

    public static function invalidDefaultOriginProvider(): iterable
    {
        yield 'no scheme' => ['www.example.com'];
        yield 'not http' => ['ftp://www.example.com'];
        yield 'with a path' => ['https://www.example.com/app'];
        yield 'with a query' => ['https://www.example.com?a=b'];
    }

    public function test_email_link_values_from_environment_variables_are_left_to_run_time(): void
    {
        BaseNode::setPlaceholderUniquePrefix('env_email_links_test');
        try {
            $config = self::minimalConfig();
            $config['user']['email_links'] = [
                'allowed_origins' => ['env_email_links_test_ALLOWED'],
                'default_origin' => 'env_email_links_test_DEFAULT',
            ];

            $emailLinks = $this->process($config)['user']['email_links'];
        } finally {
            BaseNode::resetPlaceholders();
        }

        self::assertSame(['env_email_links_test_ALLOWED'], $emailLinks['allowed_origins']);
        self::assertSame('env_email_links_test_DEFAULT', $emailLinks['default_origin']);
    }

    /**
     * @return iterable<string, array{list<string>}>
     */
    public static function optionsThatDefaultToNull(): iterable
    {
        yield 'default origin' => [['user', 'email_links', 'default_origin']];
        yield 'email logo width' => [['emails', 'logo_width']];
        yield 'warm limit' => [['http_cache', 'warm_after_purge', 'limit']];
        yield 'warm requests per connection' => [['http_cache', 'warm_after_purge', 'requests_per_connection']];
    }

    /**
     * @param list<string> $path
     */
    #[DataProvider('optionsThatDefaultToNull')]
    public function test_a_null_default_can_be_written_out(array $path): void
    {
        $override = null;
        foreach (array_reverse($path) as $key) {
            $override = [$key => $override];
        }

        $processed = $this->process(array_replace_recursive(self::minimalConfig(), $override));
        foreach ($path as $key) {
            self::assertArrayHasKey($key, $processed);
            $processed = $processed[$key];
        }
        self::assertNull($processed);
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function invalidRefreshTokenTtls(): iterable
    {
        yield 'zero' => [0];
        yield 'negative' => [-1];
        yield 'null' => [null];
        yield 'a string' => ['1 week'];
    }

    #[DataProvider('invalidRefreshTokenTtls')]
    public function test_a_refresh_token_ttl_that_is_not_a_positive_integer_is_rejected(mixed $ttl): void
    {
        $config = self::minimalConfig();
        $config['refresh_token']['ttl'] = $ttl;

        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('cwa_api.refresh_token.ttl');
        $this->process($config);
    }

    public function test_an_empty_default_origin_is_accepted_as_no_default(): void
    {
        $config = self::minimalConfig();
        $config['user']['email_links'] = ['default_origin' => ''];

        self::assertSame('', $this->process($config)['user']['email_links']['default_origin']);
    }

    public function test_orphaned_files_are_reported_only_after_an_hour_and_nothing_is_excluded_by_default(): void
    {
        self::assertSame(
            ['minimum_age' => 3600, 'excluded_paths' => []],
            $this->process(self::minimalConfig())['health_check']['uploadable']
        );
    }

    public function test_the_orphaned_files_minimum_age_and_excluded_paths_can_be_configured(): void
    {
        $config = self::minimalConfig();
        $config['health_check']['uploadable'] = ['minimum_age' => 0, 'excluded_paths' => ['exports/', 'avatars/']];

        self::assertSame(
            ['minimum_age' => 0, 'excluded_paths' => ['exports/', 'avatars/']],
            $this->process($config)['health_check']['uploadable']
        );
    }

    public function test_no_class_accepts_any_uri_identifier_by_default(): void
    {
        self::assertSame(['accept_any_identifier' => []], $this->process(self::minimalConfig())['uuid_uri_variables']);
    }

    public function test_there_is_no_list_of_resource_classes_kept_out_of_a_shared_cache_for_a_signed_in_caller(): void
    {
        self::assertArrayNotHasKey('personalised_resource_classes', $this->process(self::minimalConfig())['http_cache']);
    }

    /**
     * @return iterable<string, array{string, list<string>}>
     */
    public static function additiveHttpCacheLists(): iterable
    {
        yield 'scheduled expiry resource classes' => ['scheduled_expiry_resource_classes', [Route::class, RoutableInterface::class, ResourceManifest::class]];
        yield 'purge rendered html classes' => ['purge_rendered_html_classes', [SiteConfigParameter::class]];
    }

    /**
     * @param list<string> $defaults
     */
    #[DataProvider('additiveHttpCacheLists')]
    public function test_an_http_cache_list_has_the_cwa_defaults_when_nothing_is_configured(string $key, array $defaults): void
    {
        self::assertSame($defaults, $this->process(self::minimalConfig())['http_cache'][$key]);
    }

    /**
     * @param list<string> $defaults
     */
    #[DataProvider('additiveHttpCacheLists')]
    public function test_a_class_a_second_bundle_prepends_to_an_http_cache_list_is_added_to_the_cwa_defaults(string $key, array $defaults): void
    {
        $prepended = ['http_cache' => [$key => ['App\\Shop\\Basket']]];
        $application = self::minimalConfig();
        $application['http_cache'] = [$key => ['App\\Entity\\Account', Route::class]];

        $processed = (new Processor())->processConfiguration(new Configuration(), [$prepended, $application])['http_cache'][$key];

        self::assertSame(array_values(array_unique([...$defaults, 'App\\Shop\\Basket', 'App\\Entity\\Account', Route::class])), $processed);
    }

    /**
     * @param list<string> $defaults
     */
    #[DataProvider('additiveHttpCacheLists')]
    public function test_an_empty_http_cache_list_keeps_the_cwa_defaults(string $key, array $defaults): void
    {
        $config = self::minimalConfig();
        $config['http_cache'] = [$key => []];

        self::assertSame($defaults, $this->process($config)['http_cache'][$key]);
    }

    /**
     * @param list<string> $defaults
     */
    #[DataProvider('additiveHttpCacheLists')]
    public function test_an_http_cache_list_says_configured_classes_are_added_to_the_defaults(string $key, array $defaults): void
    {
        self::assertNotSame([], $defaults);
        $node = (new Configuration())->getConfigTreeBuilder()->buildTree()->getChildren()['http_cache']->getChildren()[$key];

        self::assertStringContainsString('always apply; configured classes are added to them', (string) $node->getInfo());
    }

    public function test_classes_that_accept_any_uri_identifier_can_be_configured(): void
    {
        $config = self::minimalConfig();
        $config['uuid_uri_variables'] = ['accept_any_identifier' => ['App\\Entity\\Foo']];

        self::assertSame(['accept_any_identifier' => ['App\\Entity\\Foo']], $this->process($config)['uuid_uri_variables']);
    }

    public function test_the_mcp_tools_are_off_by_default(): void
    {
        self::assertSame([
            'enabled' => false,
            'api_origin' => null,
            'front_end_origin' => null,
            'image_hosts' => [],
            'sign_in' => ['enabled' => false, 'live_changes' => false, 'connect_path' => '/_cwa/connect', 'built_in_hosts' => ['claude.ai', 'claude.com', 'chatgpt.com']],
        ], $this->process(self::minimalConfig())['mcp']);
    }

    public function test_the_assistant_sign_in_needs_the_public_origin_of_the_api(): void
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('mcp.sign_in needs mcp.api_origin');

        $this->process(['mcp' => ['enabled' => true, 'sign_in' => true]] + self::minimalConfig());
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function invalidImageHosts(): iterable
    {
        foreach (['https://cdn.example', 'cdn.example/images', '*.example', 'a b', 'user@cdn.example', '', 1] as $host) {
            yield json_encode($host) => [$host];
        }
    }

    #[DataProvider('invalidImageHosts')]
    public function test_an_image_host_is_a_host(mixed $host): void
    {
        self::assertSame(['cdn.example', 'minio:9000'], $this->process(['mcp' => ['image_hosts' => ['cdn.example', 'minio:9000']]] + self::minimalConfig())['mcp']['image_hosts']);

        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('is not a host such as cdn.example.com.');

        $this->process(['mcp' => ['image_hosts' => [$host]]] + self::minimalConfig());
    }

    public function test_a_built_in_assistant_host_is_a_host(): void
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('is not a host such as assistant.example.');

        $this->process(['mcp' => ['sign_in' => ['built_in_hosts' => ['https://claude.ai']]]] + self::minimalConfig());
    }

    #[DataProvider('requestLimits')]
    public function test_a_request_limit_of_one_is_accepted(array $path): void
    {
        $config = self::minimalConfig();
        $config['user'][$path[0]][$path[1]] = 1;

        self::assertSame(1, $this->process($config)['user'][$path[0]][$path[1]]);
    }

    #[DataProvider('requestLimits')]
    public function test_a_request_limit_of_zero_is_rejected(array $path): void
    {
        $config = self::minimalConfig();
        $config['user'][$path[0]][$path[1]] = 0;

        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage(\sprintf('cwa_api.user.%s.%s', ...$path));

        $this->process($config);
    }

    public static function requestLimits(): iterable
    {
        yield 'wrong passwords per user' => [['login_throttling', 'user_limit']];
        yield 'wrong passwords per network' => [['login_throttling', 'network_limit']];
        yield 'email requests per network' => [['email_request_limit', 'network_limit']];
    }

    public function test_two_factor_is_required_of_editors_and_user_admins_by_default(): void
    {
        self::assertSame(['ROLE_CMS_EDITOR', 'ROLE_USER_ADMIN'], $this->process(self::minimalConfig())['two_factor']['required_roles']);
    }

    public function test_required_roles_are_enforced_by_default(): void
    {
        self::assertTrue($this->process(self::minimalConfig())['two_factor']['enforce_required_roles']);
    }

    public function test_an_empty_required_roles_list_requires_two_factor_of_nobody(): void
    {
        $config = self::minimalConfig();
        $config['two_factor']['required_roles'] = [];

        self::assertSame([], $this->process($config)['two_factor']['required_roles']);
    }

    public function test_setting_up_two_factor_may_be_skipped_for_thirty_days_by_default(): void
    {
        self::assertSame(30, $this->process(self::minimalConfig())['two_factor']['setup_skip_days']);
    }

    public function test_the_setup_skip_deadline_is_not_enforced_by_default(): void
    {
        self::assertFalse($this->process(self::minimalConfig())['two_factor']['enforce_setup_deadline']);
    }

    #[DataProvider('setupSkipDaysAccepted')]
    public function test_setup_skip_days_from_zero_or_null_are_accepted(?int $days): void
    {
        $config = self::minimalConfig();
        $config['two_factor']['setup_skip_days'] = $days;

        self::assertSame($days, $this->process($config)['two_factor']['setup_skip_days']);
    }

    public static function setupSkipDaysAccepted(): iterable
    {
        yield 'no skip' => [0];
        yield 'two years' => [730];
        yield 'never ending' => [null];
    }

    #[DataProvider('setupSkipDaysRefused')]
    public function test_setup_skip_days_that_are_not_whole_days_from_zero_are_rejected(mixed $days): void
    {
        $config = self::minimalConfig();
        $config['two_factor']['setup_skip_days'] = $days;

        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('The value must be a whole number of days from 0, or null for a skip that never ends');

        $this->process($config);
    }

    public static function setupSkipDaysRefused(): iterable
    {
        yield 'negative' => [-1];
        yield 'a string' => ['7'];
        yield 'a fraction' => [1.5];
    }

    public function test_a_trusted_browser_is_trusted_for_thirty_days_by_default(): void
    {
        self::assertSame(['enabled' => true, 'lifetime_days' => 30, 'required_roles' => false], $this->process(self::minimalConfig())['two_factor']['trusted_device']);
    }

    #[DataProvider('trustedBrowserLifetimesInBounds')]
    public function test_a_trusted_browser_lifetime_from_one_day_to_a_year_is_accepted(int $days): void
    {
        $config = self::minimalConfig();
        $config['two_factor']['trusted_device']['lifetime_days'] = $days;

        self::assertSame($days, $this->process($config)['two_factor']['trusted_device']['lifetime_days']);
    }

    public static function trustedBrowserLifetimesInBounds(): iterable
    {
        yield 'one day' => [1];
        yield 'a year' => [365];
    }

    #[DataProvider('trustedBrowserLifetimesOutOfBounds')]
    public function test_a_trusted_browser_lifetime_outside_one_day_to_a_year_is_rejected(int $days): void
    {
        $config = self::minimalConfig();
        $config['two_factor']['trusted_device']['lifetime_days'] = $days;

        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('cwa_api.two_factor.trusted_device.lifetime_days');

        $this->process($config);
    }

    public static function trustedBrowserLifetimesOutOfBounds(): iterable
    {
        yield 'no days' => [0];
        yield 'over a year' => [366];
    }

    public function test_the_client_address_resolver_can_name_a_service(): void
    {
        $config = self::minimalConfig();
        $config['client_address_resolver'] = 'app.visitor_address';

        self::assertSame('app.visitor_address', $this->process($config)['client_address_resolver']);
    }

    public function test_a_client_address_resolver_written_as_an_environment_variable_is_refused_by_name(): void
    {
        $config = self::minimalConfig();
        $config['client_address_resolver'] = 'app.%env(RESOLVER)%';

        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('client_address_resolver is fixed when the container is compiled, so it cannot be an environment variable.');

        $this->process($config);
    }

    public function test_the_realtime_channel_is_enabled_by_default(): void
    {
        self::assertSame(['enabled' => true, 'hub' => null], $this->process(self::minimalConfig())['realtime']);
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function disabledRealtimeConfigs(): iterable
    {
        yield 'enabled: false' => [['enabled' => false]];
        yield 'false' => [false];
    }

    #[DataProvider('disabledRealtimeConfigs')]
    public function test_the_realtime_channel_can_be_switched_off(mixed $realtime): void
    {
        $config = self::minimalConfig();
        $config['realtime'] = $realtime;

        self::assertSame(['enabled' => false, 'hub' => null], $this->process($config)['realtime']);
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public function test_the_realtime_channel_names_the_hub_it_publishes_through(): void
    {
        $config = self::minimalConfig();
        $config['realtime'] = ['hub' => 'realtime'];

        self::assertSame(['hub' => 'realtime', 'enabled' => true], $this->process($config)['realtime']);
    }

    public static function realtimeConfigsFromTheEnvironment(): iterable
    {
        yield 'enabled from an env var' => [['enabled' => '%env(bool:CWA_REALTIME_ENABLED)%']];
        yield 'the node from an env var' => ['%env(bool:CWA_REALTIME_ENABLED)%'];
        yield 'enabled as a string' => [['enabled' => 'true']];
    }

    #[DataProvider('realtimeConfigsFromTheEnvironment')]
    public function test_the_realtime_switch_must_be_a_literal_boolean(mixed $realtime): void
    {
        $config = self::minimalConfig();
        $config['realtime'] = $realtime;

        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('realtime.enabled is fixed when the container is compiled, so it must be a literal boolean, not an environment variable.');

        $this->process($config);
    }

    public function test_fixture_assets_have_no_store_by_default(): void
    {
        self::assertSame(
            ['assets' => ['enabled' => false, 'store' => 'local', 'path' => null, 'adapter' => null, 'prefix' => '']],
            $this->process(self::minimalConfig())['fixtures']
        );
    }

    public function test_a_local_fixture_asset_store_can_be_configured(): void
    {
        $config = self::minimalConfig();
        $config['fixtures']['assets'] = ['store' => 'local', 'path' => '/app/fixtures/assets'];

        self::assertSame(
            ['store' => 'local', 'path' => '/app/fixtures/assets', 'enabled' => true, 'adapter' => null, 'prefix' => ''],
            $this->process($config)['fixtures']['assets']
        );
    }

    public function test_a_flysystem_fixture_asset_store_can_be_configured(): void
    {
        $config = self::minimalConfig();
        $config['fixtures']['assets'] = ['store' => 'flysystem', 'adapter' => 'gcloud', 'prefix' => 'fixtures/'];

        self::assertSame(
            ['store' => 'flysystem', 'adapter' => 'gcloud', 'prefix' => 'fixtures/', 'enabled' => true, 'path' => null],
            $this->process($config)['fixtures']['assets']
        );
    }

    public static function invalidFixtureAssetStores(): iterable
    {
        yield 'an unknown store' => [['store' => 's3'], 'is not one of "local" or "flysystem"'];
        yield 'a flysystem store with no adapter' => [['store' => 'flysystem'], 'The flysystem fixture asset store needs an adapter.'];
        yield 'a flysystem store with an empty adapter' => [['store' => 'flysystem', 'adapter' => ''], 'The flysystem fixture asset store needs an adapter.'];
    }

    #[DataProvider('invalidFixtureAssetStores')]
    public function test_an_invalid_fixture_asset_store_is_rejected(array $assets, string $message): void
    {
        $config = self::minimalConfig();
        $config['fixtures']['assets'] = $assets;

        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage($message);
        $this->process($config);
    }

    public function test_a_fixture_asset_store_from_environment_variables_is_left_to_run_time(): void
    {
        $config = self::minimalConfig();

        BaseNode::setPlaceholderUniquePrefix('env_fixture_assets_test');
        try {
            $config['fixtures']['assets'] = ['store' => 'env_fixture_assets_test_STORE'];

            self::assertSame('env_fixture_assets_test_STORE', $this->process($config)['fixtures']['assets']['store']);
        } finally {
            BaseNode::resetPlaceholders();
        }
    }

    public function test_the_warm_after_purging_all_is_off_by_default_and_bounded_when_enabled(): void
    {
        self::assertSame(
            ['enabled' => false, 'base_url' => 'http://localhost', 'max_time' => 60.0, 'concurrency' => 2, 'timeout' => 30.0, 'limit' => null, 'requests_per_connection' => null],
            $this->process(self::minimalConfig())['http_cache']['warm_after_purge']
        );

        $config = self::minimalConfig();
        $config['http_cache']['warm_after_purge'] = true;
        self::assertTrue($this->process($config)['http_cache']['warm_after_purge']['enabled']);
    }

    public function test_the_warm_after_purging_all_can_be_configured(): void
    {
        $config = self::minimalConfig();
        $config['http_cache']['warm_after_purge'] = ['base_url' => 'https://cache.test', 'max_time' => 15, 'concurrency' => 4, 'timeout' => 10.5, 'limit' => 20, 'requests_per_connection' => 1];

        self::assertSame(
            ['base_url' => 'https://cache.test', 'max_time' => 15.0, 'concurrency' => 4, 'timeout' => 10.5, 'limit' => 20, 'requests_per_connection' => 1, 'enabled' => true],
            $this->process($config)['http_cache']['warm_after_purge']
        );
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function invalidWarmAfterPurge(): iterable
    {
        yield 'no maximum time' => [['max_time' => null]];
        yield 'zero maximum time' => [['max_time' => 0]];
        yield 'zero concurrency' => [['concurrency' => 0]];
        yield 'zero timeout' => [['timeout' => 0]];
        yield 'zero limit' => [['limit' => 0]];
        yield 'zero requests per connection' => [['requests_per_connection' => 0]];
        yield 'fractional requests per connection' => [['requests_per_connection' => 1.5]];
        yield 'relative base url' => [['base_url' => 'localhost']];
    }

    #[DataProvider('invalidWarmAfterPurge')]
    public function test_an_unbounded_or_invalid_warm_after_purging_all_is_rejected(array $warm): void
    {
        $config = self::minimalConfig();
        $config['http_cache']['warm_after_purge'] = $warm;

        $this->expectException(InvalidConfigurationException::class);
        $this->process($config);
    }

    public function test_a_negative_orphaned_files_minimum_age_is_rejected(): void
    {
        $config = self::minimalConfig();
        $config['health_check']['uploadable']['minimum_age'] = -1;

        $this->expectException(InvalidConfigurationException::class);
        $this->process($config);
    }

    public function test_imagine_filters_are_generated_under_320m_by_default(): void
    {
        self::assertSame(['memory_limit' => '320M'], $this->process(self::minimalConfig())['imagine']);
    }

    /**
     * @return iterable<string, array{?string}>
     */
    public static function validImagineMemoryLimits(): iterable
    {
        yield 'gigabytes' => ['1G'];
        yield 'megabytes' => ['384M'];
        yield 'bytes' => ['402653184'];
        yield 'disabled' => [null];
    }

    #[DataProvider('validImagineMemoryLimits')]
    public function test_the_imagine_memory_limit_can_be_configured(?string $limit): void
    {
        $config = self::minimalConfig();
        $config['imagine']['memory_limit'] = $limit;

        self::assertSame($limit, $this->process($config)['imagine']['memory_limit']);
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function invalidImagineMemoryLimits(): iterable
    {
        yield 'not a size' => ['lots'];
        yield 'unlimited' => ['-1'];
        yield 'zero' => ['0'];
        yield 'an integer' => [536870912];
    }

    #[DataProvider('invalidImagineMemoryLimits')]
    public function test_an_invalid_imagine_memory_limit_is_rejected(mixed $limit): void
    {
        $config = self::minimalConfig();
        $config['imagine']['memory_limit'] = $limit;

        $this->expectException(InvalidConfigurationException::class);
        $this->process($config);
    }

    public function test_uploads_are_cached_for_a_year_and_their_variants_for_thirty_days_by_default(): void
    {
        self::assertSame(
            ['cache_control' => ['original' => 'public, max-age=31536000, immutable', 'imagine' => 'public, max-age=2592000'], 'image_max_pixels' => 30000000, 'image_max_size' => null, 'profiles' => []],
            $this->process(self::minimalConfig())['uploadable']
        );
    }

    public function test_the_uploaded_image_pixel_limit_can_be_configured_or_set_to_nothing(): void
    {
        $config = self::minimalConfig();
        $config['uploadable']['image_max_pixels'] = 300000;
        self::assertSame(300000, $this->process($config)['uploadable']['image_max_pixels']);

        $config['uploadable']['image_max_pixels'] = 1;
        self::assertSame(1, $this->process($config)['uploadable']['image_max_pixels']);

        $config['uploadable']['image_max_pixels'] = null;
        self::assertNull($this->process($config)['uploadable']['image_max_pixels']);
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function invalidImageMaxPixels(): iterable
    {
        yield 'zero' => [0];
        yield 'negative' => [-1];
        yield 'string' => ['30M'];
        yield 'float' => [1.5];
    }

    #[DataProvider('invalidImageMaxPixels')]
    public function test_an_uploaded_image_pixel_limit_that_is_not_a_positive_integer_is_rejected(mixed $value): void
    {
        $config = self::minimalConfig();
        $config['uploadable']['image_max_pixels'] = $value;

        $this->expectException(InvalidConfigurationException::class);
        $this->process($config);
    }

    public function test_the_uploaded_image_size_limit_can_be_configured_or_set_to_nothing(): void
    {
        $config = self::minimalConfig();
        $config['uploadable']['image_max_size'] = '20M';
        self::assertSame('20M', $this->process($config)['uploadable']['image_max_size']);

        $config['uploadable']['image_max_size'] = 1048576;
        self::assertSame(1048576, $this->process($config)['uploadable']['image_max_size']);

        $config['uploadable']['image_max_size'] = null;
        self::assertNull($this->process($config)['uploadable']['image_max_size']);
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function invalidMaxSizes(): iterable
    {
        yield 'zero' => [0];
        yield 'negative' => [-1];
        yield 'an unknown unit' => ['20T'];
        yield 'a decimal' => ['1.5M'];
        yield 'empty' => [''];
        yield 'float' => [1.5];
        yield 'boolean' => [true];
    }

    #[DataProvider('invalidMaxSizes')]
    public function test_an_uploaded_image_size_limit_symfony_cannot_read_is_rejected(mixed $value): void
    {
        $config = self::minimalConfig();
        $config['uploadable']['image_max_size'] = $value;

        $this->expectException(InvalidConfigurationException::class);
        $this->process($config);
    }

    public function test_upload_profiles_are_named_with_an_optional_size_and_types(): void
    {
        $config = self::minimalConfig();
        $config['uploadable']['profiles'] = [
            'document' => ['max_size' => '10M', 'mime_types' => ['application/pdf']],
            'hero_image_2' => ['mime_types' => ['image/*']],
            'anything' => [],
        ];

        self::assertSame([
            'document' => ['max_size' => '10M', 'mime_types' => ['application/pdf']],
            'hero_image_2' => ['mime_types' => ['image/*'], 'max_size' => null],
            'anything' => ['max_size' => null, 'mime_types' => []],
        ], $this->process($config)['uploadable']['profiles']);
    }

    #[DataProvider('invalidMaxSizes')]
    public function test_an_upload_profile_size_symfony_cannot_read_is_rejected(mixed $value): void
    {
        $config = self::minimalConfig();
        $config['uploadable']['profiles'] = ['document' => ['max_size' => $value]];

        $this->expectException(InvalidConfigurationException::class);
        $this->process($config);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function invalidProfileNames(): iterable
    {
        yield 'upper case' => ['Document'];
        yield 'a dash' => ['hero-image'];
        yield 'a leading digit' => ['2d'];
    }

    #[DataProvider('invalidProfileNames')]
    public function test_an_upload_profile_name_that_is_not_lower_case_letters_digits_and_underscores_is_rejected(string $name): void
    {
        $config = self::minimalConfig();
        $config['uploadable']['profiles'] = [$name => ['max_size' => '1M']];

        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('An upload profile name must start with a lower-case letter');
        $this->process($config);
    }

    public function test_an_upload_profile_with_an_unknown_option_is_rejected(): void
    {
        $config = self::minimalConfig();
        $config['uploadable']['profiles'] = ['document' => ['maxSize' => '1M']];

        $this->expectException(InvalidConfigurationException::class);
        $this->process($config);
    }

    public function test_the_upload_cache_control_can_be_configured_or_set_to_nothing(): void
    {
        $config = self::minimalConfig();
        $config['uploadable']['cache_control'] = ['original' => null, 'imagine' => 'public, max-age=600'];

        self::assertSame(['original' => null, 'imagine' => 'public, max-age=600'], $this->process($config)['uploadable']['cache_control']);
    }

    /**
     * @return iterable<string, array{string, mixed}>
     */
    public static function invalidCacheControls(): iterable
    {
        yield 'empty original' => ['original', ''];
        yield 'blank imagine' => ['imagine', ' '];
        yield 'integer' => ['original', 3600];
        yield 'boolean' => ['imagine', false];
    }

    #[DataProvider('invalidCacheControls')]
    public function test_a_cache_control_that_is_not_a_header_value_is_rejected(string $key, mixed $value): void
    {
        $config = self::minimalConfig();
        $config['uploadable']['cache_control'][$key] = $value;

        $this->expectException(InvalidConfigurationException::class);
        $this->process($config);
    }

    public function test_orphaned_resource_notifications_have_no_recipients_by_default(): void
    {
        self::assertSame(
            [
                'recipients' => [],
                'admin_page_path' => '/_cwa/orphaned',
                'subject' => 'Orphaned resources changed on {{ website_name }}',
            ],
            $this->process(self::minimalConfig())['health_check']['content']['notify']
        );
    }

    public function test_orphaned_resource_notifications_can_be_configured(): void
    {
        $config = self::minimalConfig();
        $config['health_check']['content']['notify'] = [
            'recipients' => ['admin@example.com', 'ops@example.com'],
            'admin_page_path' => '/admin/orphans',
            'subject' => 'Orphans',
        ];

        self::assertSame(
            ['recipients' => ['admin@example.com', 'ops@example.com'], 'admin_page_path' => '/admin/orphans', 'subject' => 'Orphans'],
            $this->process($config)['health_check']['content']['notify']
        );
    }

    public function test_an_orphaned_resource_notification_recipient_that_is_not_an_email_address_is_rejected(): void
    {
        $config = self::minimalConfig();
        $config['health_check']['content']['notify']['recipients'] = ['admin@example.com', 'not an email'];

        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('not an email');
        $this->process($config);
    }

    public function test_null_orphaned_resource_notification_recipients_mean_no_recipients(): void
    {
        $config = self::minimalConfig();
        $config['health_check']['content']['notify']['recipients'] = null;

        self::assertSame([], $this->process($config)['health_check']['content']['notify']['recipients']);
    }

    public function test_orphaned_resource_notification_recipients_may_be_one_comma_separated_string(): void
    {
        $config = self::minimalConfig();
        $config['health_check']['content']['notify']['recipients'] = 'admin@example.com, ops@example.com';

        self::assertSame('admin@example.com, ops@example.com', $this->process($config)['health_check']['content']['notify']['recipients']);
    }

    public function test_an_invalid_address_in_a_comma_separated_recipients_string_is_rejected(): void
    {
        $config = self::minimalConfig();
        $config['health_check']['content']['notify']['recipients'] = 'admin@example.com,not an email';

        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('not an email');
        $this->process($config);
    }

    #[DataProvider('namedRecipientsProvider')]
    public function test_orphaned_resource_notification_recipients_may_carry_a_display_name(array|string $recipients): void
    {
        $config = self::minimalConfig();
        $config['health_check']['content']['notify']['recipients'] = $recipients;

        self::assertSame($recipients, $this->process($config)['health_check']['content']['notify']['recipients']);
    }

    public static function namedRecipientsProvider(): iterable
    {
        yield 'a bare address' => ['website@website.com'];
        yield 'a name and address' => ['My Website <website@website.com>'];
        yield 'a list mixing both' => [['website@website.com', 'My Website <website@website.com>']];
        yield 'a comma-separated string mixing both' => ['admin@example.com, My Website <website@website.com>'];
        yield 'a quoted name containing a comma' => ['"Smith, Jane" <jane@example.com>, admin@example.com'];
    }

    #[DataProvider('invalidNamedRecipientsProvider')]
    public function test_an_invalid_named_orphaned_resource_notification_recipient_is_rejected(array|string $recipients): void
    {
        $config = self::minimalConfig();
        $config['health_check']['content']['notify']['recipients'] = $recipients;

        $this->expectException(InvalidConfigurationException::class);
        $this->process($config);
    }

    public static function invalidNamedRecipientsProvider(): iterable
    {
        yield 'a name with an invalid address' => ['My Website <not an email>'];
        yield 'an unquoted name containing a comma' => ['Smith, Jane <jane@example.com>'];
        yield 'an invalid address in a list with a named one' => [['My Website <website@website.com>', 'not an email']];
    }

    public function test_orphaned_resource_notification_recipients_from_an_environment_variable_are_left_to_run_time(): void
    {
        BaseNode::setPlaceholderUniquePrefix('env_orphan_test');
        try {
            $config = self::minimalConfig();
            $config['health_check']['content']['notify']['recipients'] = 'env_orphan_test_RECIPIENTS';

            $recipients = $this->process($config)['health_check']['content']['notify']['recipients'];
        } finally {
            BaseNode::resetPlaceholders();
        }

        self::assertSame('env_orphan_test_RECIPIENTS', $recipients);
    }

    #[DataProvider('invalidRecipientsProvider')]
    public function test_orphaned_resource_notification_recipients_that_are_not_strings_are_rejected(mixed $recipients): void
    {
        $config = self::minimalConfig();
        $config['health_check']['content']['notify']['recipients'] = $recipients;

        $this->expectException(InvalidConfigurationException::class);
        $this->process($config);
    }

    public static function invalidRecipientsProvider(): iterable
    {
        yield 'a number' => [5];
        yield 'a list holding a list' => [[['admin@example.com']]];
    }

    public function test_an_empty_orphaned_resource_notification_subject_is_rejected(): void
    {
        $config = self::minimalConfig();
        $config['health_check']['content']['notify']['subject'] = '';

        $this->expectException(InvalidConfigurationException::class);
        $this->process($config);
    }

    public function test_an_empty_orphaned_resource_admin_page_path_is_rejected(): void
    {
        $config = self::minimalConfig();
        $config['health_check']['content']['notify']['admin_page_path'] = '';

        $this->expectException(InvalidConfigurationException::class);
        $this->process($config);
    }

    public function test_emails_are_sent_from_mailer_email_and_show_the_bundle_logo_at_its_own_width_by_default(): void
    {
        self::assertSame(
            ['from' => '%env(default::MAILER_EMAIL)%', 'logo' => '@CwaApi/assets/images/email_logo.png', 'logo_width' => null],
            $this->process(self::minimalConfig())['emails']
        );
    }

    public function test_the_email_logo_and_its_width_can_be_configured(): void
    {
        $config = self::minimalConfig();
        $config['emails'] = ['from' => 'My Website <website@example.com>', 'logo' => 'emails/logo.png', 'logo_width' => 200];

        self::assertSame(['from' => 'My Website <website@example.com>', 'logo' => 'emails/logo.png', 'logo_width' => 200], $this->process($config)['emails']);
    }

    /**
     * @return iterable<string, array{string, mixed}>
     */
    public static function invalidEmailLogos(): iterable
    {
        yield 'an empty logo' => ['logo', ''];
        yield 'a null logo' => ['logo', null];
        yield 'a zero width' => ['logo_width', 0];
        yield 'a negative width' => ['logo_width', -1];
        yield 'a width with a unit' => ['logo_width', '200px'];
    }

    #[DataProvider('invalidEmailLogos')]
    public function test_an_invalid_email_logo_is_rejected(string $key, mixed $value): void
    {
        $config = self::minimalConfig();
        $config['emails'][$key] = $value;

        $this->expectException(InvalidConfigurationException::class);
        $this->process($config);
    }

    public function test_passwords_need_fifteen_characters_and_no_breach_and_sign_ins_are_throttled_by_default(): void
    {
        $user = $this->process(self::minimalConfig())['user'];

        self::assertSame(['min_length' => 15, 'not_compromised' => true], $user['password_policy']);
        self::assertSame(['enabled' => true, 'user_limit' => 5, 'network_limit' => 50], $user['login_throttling']);
        self::assertSame(['network_limit' => 10], $user['email_request_limit']);
    }

    public function test_a_user_may_delete_their_own_account_by_default(): void
    {
        self::assertSame(['enabled' => true], $this->process(self::minimalConfig())['user']['self_delete']);
    }

    public function test_an_idle_admin_session_ends_after_30_minutes_by_default(): void
    {
        self::assertSame(['default_minutes' => 30, 'roles' => ['ROLE_CMS_EDITOR', 'ROLE_CMS_ADMIN', 'ROLE_USER_ADMIN']], $this->process(self::minimalConfig())['user']['idle_timeout']);
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function idleDefaultsOutOfBounds(): iterable
    {
        yield 'under five minutes' => [4];
        yield 'over a day' => [1441];
        yield 'not a number' => ['soon'];
    }

    #[DataProvider('idleDefaultsOutOfBounds')]
    public function test_an_idle_default_outside_five_minutes_to_a_day_is_refused(mixed $minutes): void
    {
        $config = self::minimalConfig();
        $config['user']['idle_timeout']['default_minutes'] = $minutes;

        $this->expectException(InvalidConfigurationException::class);
        $this->process($config);
    }

    public function test_no_idle_default_is_allowed(): void
    {
        $config = self::minimalConfig();
        $config['user']['idle_timeout']['default_minutes'] = null;

        self::assertNull($this->process($config)['user']['idle_timeout']['default_minutes']);
    }

    public function test_a_session_ends_seven_days_after_its_sign_in_by_default(): void
    {
        self::assertSame(7, $this->process(self::minimalConfig())['user']['session_max_age_days']);
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function sessionMaxAgesOutOfBounds(): iterable
    {
        yield 'no days' => [0];
        yield 'over a year' => [366];
        yield 'not a number' => ['week'];
    }

    #[DataProvider('sessionMaxAgesOutOfBounds')]
    public function test_a_session_maximum_age_outside_a_day_to_a_year_is_refused(mixed $days): void
    {
        $config = self::minimalConfig();
        $config['user']['session_max_age_days'] = $days;

        $this->expectException(InvalidConfigurationException::class);
        $this->process($config);
    }

    /**
     * @return iterable<string, array{?int}>
     */
    public static function sessionMaxAges(): iterable
    {
        yield 'one day' => [1];
        yield 'a year' => [365];
        yield 'no limit' => [null];
    }

    #[DataProvider('sessionMaxAges')]
    public function test_a_session_maximum_age_from_a_day_to_a_year_or_none_is_allowed(?int $days): void
    {
        $config = self::minimalConfig();
        $config['user']['session_max_age_days'] = $days;

        self::assertSame($days, $this->process($config)['user']['session_max_age_days']);
    }

    /**
     * @return iterable<string, array{int}>
     */
    public static function passwordMinimumsOutOfBounds(): iterable
    {
        yield 'seven characters' => [7];
        yield 'more than the maximum' => [4097];
    }

    #[DataProvider('passwordMinimumsOutOfBounds')]
    public function test_a_password_minimum_out_of_bounds_is_refused(int $minLength): void
    {
        $config = self::minimalConfig();
        $config['user']['password_policy']['min_length'] = $minLength;

        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('cwa_api.user.password_policy.min_length');
        $this->process($config);
    }

    public function test_the_audit_log_keeps_entries_a_year_and_client_addresses_ninety_days(): void
    {
        $config = $this->process(self::minimalConfig())['audit_log'];
        unset($config['alerts']);

        self::assertSame(['max_age_days' => 365, 'client_address_max_age_days' => 90], $config);
    }

    public function test_every_audit_log_alert_is_on_by_default_and_sent_to_the_user_admins(): void
    {
        self::assertSame([
            'recipients' => null,
            'admin_page_path' => '/_cwa/settings#security',
            'subject' => 'Security alert on {{ website_name }}',
            'failed_sign_ins' => ['enabled' => true, 'window_minutes' => 15, 'threshold' => 10],
            'admin_role_granted' => ['enabled' => true, 'window_minutes' => 15],
            'two_factor_reset' => ['enabled' => true, 'window_minutes' => 15],
            'impersonation_started' => ['enabled' => true, 'window_minutes' => 15],
        ], $this->process(self::minimalConfig())['audit_log']['alerts']);
    }

    public function test_audit_log_alert_recipients_may_be_a_list_or_one_string_of_addresses(): void
    {
        self::assertSame(['a@example.com', 'B <b@example.com>'], $this->process(['audit_log' => ['alerts' => ['recipients' => ['a@example.com', 'B <b@example.com>']]]] + self::minimalConfig())['audit_log']['alerts']['recipients']);
        self::assertSame('a@example.com, b@example.com', $this->process(['audit_log' => ['alerts' => ['recipients' => 'a@example.com, b@example.com']]] + self::minimalConfig())['audit_log']['alerts']['recipients']);
    }

    public function test_an_audit_log_alert_recipient_that_is_not_an_email_address_is_refused(): void
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('The audit log alert recipients');
        $this->process(['audit_log' => ['alerts' => ['recipients' => 'a@example.com, not an email']]] + self::minimalConfig());
    }

    /**
     * @return iterable<string, array{string, string, int}>
     */
    public static function auditLogAlertSettingsOutOfBounds(): iterable
    {
        yield 'no failures' => ['failed_sign_ins', 'threshold', 0];
        yield 'more than ten thousand failures' => ['failed_sign_ins', 'threshold', 10001];
        yield 'no minutes' => ['two_factor_reset', 'window_minutes', 0];
        yield 'more than a day' => ['admin_role_granted', 'window_minutes', 1441];
    }

    #[DataProvider('auditLogAlertSettingsOutOfBounds')]
    public function test_an_audit_log_alert_setting_out_of_bounds_is_refused(string $rule, string $key, int $value): void
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('cwa_api.audit_log.alerts.' . $rule . '.' . $key);
        $this->process(['audit_log' => ['alerts' => [$rule => [$key => $value]]]] + self::minimalConfig());
    }

    /**
     * @return iterable<string, array{string, int}>
     */
    public static function auditLogLimitsOutOfBounds(): iterable
    {
        yield 'no days' => ['max_age_days', 0];
        yield 'more than ten years' => ['max_age_days', 3651];
        yield 'no days for addresses' => ['client_address_max_age_days', 0];
        yield 'more than ten years for addresses' => ['client_address_max_age_days', 3651];
    }

    #[DataProvider('auditLogLimitsOutOfBounds')]
    public function test_an_audit_log_limit_out_of_bounds_is_refused(string $key, int $value): void
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('cwa_api.audit_log.' . $key);
        $this->process(['audit_log' => [$key => $value]] + self::minimalConfig());
    }

    public function test_the_bin_keeps_thirty_days_unless_told_otherwise_from_one_to_ten_years(): void
    {
        self::assertSame(['max_age_days' => 30], $this->process(self::minimalConfig())['bin']);
        foreach ([1, 3650] as $days) {
            self::assertSame(['max_age_days' => $days], $this->process(['bin' => ['max_age_days' => $days]] + self::minimalConfig())['bin']);
        }
        foreach ([0, 3651] as $days) {
            try {
                $this->process(['bin' => ['max_age_days' => $days]] + self::minimalConfig());
                self::fail('An age out of bounds was kept.');
            } catch (InvalidConfigurationException $exception) {
                self::assertStringContainsString('cwa_api.bin.max_age_days', $exception->getMessage());
            }
        }
    }

    public function test_the_change_history_is_on_by_default_and_keeps_thirty_days_and_ten_thousand_entries(): void
    {
        self::assertSame(['enabled' => true, 'max_age_days' => 30, 'max_entries' => 10000, 'contributors' => ['public_key' => null, 'additional_public_keys' => []]], $this->process(self::minimalConfig())['change_history']);
        self::assertSame(['enabled' => false, 'max_age_days' => 30, 'max_entries' => 10000, 'contributors' => ['public_key' => null, 'additional_public_keys' => []]], $this->process(['change_history' => false] + self::minimalConfig())['change_history']);
    }

    /**
     * @return iterable<string, array{string, int}>
     */
    public static function changeHistoryLimitsOutOfBounds(): iterable
    {
        yield 'no days' => ['max_age_days', 0];
        yield 'more than sixty days' => ['max_age_days', 61];
        yield 'fewer than a hundred entries' => ['max_entries', 99];
        yield 'more than fifty thousand entries' => ['max_entries', 50001];
    }

    #[DataProvider('changeHistoryLimitsOutOfBounds')]
    public function test_a_change_history_limit_out_of_bounds_is_refused(string $key, int $value): void
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('cwa_api.change_history.' . $key);
        $this->process(['change_history' => [$key => $value]] + self::minimalConfig());
    }

    /**
     * @return iterable<string, array{string, int}>
     */
    public static function changeHistoryLimitsAtTheBounds(): iterable
    {
        yield 'one day' => ['max_age_days', 1];
        yield 'sixty days' => ['max_age_days', 60];
        yield 'a hundred entries' => ['max_entries', 100];
        yield 'fifty thousand entries' => ['max_entries', 50000];
    }

    #[DataProvider('changeHistoryLimitsAtTheBounds')]
    public function test_a_change_history_limit_at_its_bounds_is_kept(string $key, int $value): void
    {
        self::assertSame($value, $this->process(['change_history' => [$key => $value]] + self::minimalConfig())['change_history'][$key]);
    }

    public function test_sso_is_off_with_the_default_paths(): void
    {
        $sso = $this->process(self::minimalConfig())['sso'];

        self::assertSame([null, null, '/login', '/'], [$sso['api_origin'], $sso['front_end_origin'], $sso['login_path'], $sso['default_redirect_path']]);
        self::assertSame(['enabled' => false, 'client_id' => null, 'client_secret' => null, 'allowed_domains' => []], $sso['google']);
        self::assertSame(['enabled' => false, 'client_id' => null, 'client_secret' => null], $sso['github']);
        self::assertSame(['enabled' => false, 'client_id' => null, 'client_secret' => null, 'allowed_domains' => [], 'tenant' => 'organizations', 'allowed_tenants' => []], $sso['microsoft']);
        self::assertSame([], $sso['oidc']);
        self::assertFalse(Configuration::isSsoEnabled($sso));
    }

    public function test_an_oidc_provider_takes_the_documented_defaults_and_turns_sso_on(): void
    {
        $sso = $this->process(['sso' => ['api_origin' => 'https://api.a.test', 'oidc' => ['my-idp_2' => ['label' => 'Company', 'issuer' => 'https://idp.a.test', 'client_id' => 'id', 'client_secret' => 'key']]]] + self::minimalConfig())['sso'];

        self::assertSame(['my-idp_2' => [
            'label' => 'Company',
            'issuer' => 'https://idp.a.test',
            'client_id' => 'id',
            'client_secret' => 'key',
            'enabled' => true,
            'scopes' => ['openid', 'email', 'profile'],
            'claims' => ['subject' => 'sub', 'email' => 'email', 'email_verified' => 'email_verified'],
            'allowed_domains' => [],
            'auto_link' => true,
            'trust_email_without_verified_claim' => false,
        ]], $sso['oidc']);
        self::assertTrue(Configuration::isSsoEnabled($sso));
    }

    public function test_a_disabled_oidc_provider_needs_nothing_and_leaves_sso_off(): void
    {
        $sso = $this->process(['sso' => ['oidc' => ['okta' => false]]] + self::minimalConfig())['sso'];

        self::assertFalse($sso['oidc']['okta']['enabled']);
        self::assertFalse(Configuration::isSsoEnabled($sso));
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string}>
     */
    public static function invalidOidc(): iterable
    {
        $complete = ['label' => 'Company', 'issuer' => 'https://idp.a.test', 'client_id' => 'id', 'client_secret' => 'key'];
        yield 'a preset name' => [['google' => $complete], 'sso.oidc.google: a provider name must match ^[a-z][a-z0-9_-]{0,31}$ and must not be google, microsoft or github.'];
        yield 'an upper case name' => [['Okta' => $complete], 'sso.oidc.Okta: a provider name'];
        yield 'a name starting with a digit' => [['1okta' => $complete], 'sso.oidc.1okta: a provider name'];
        yield 'a name of 33 characters' => [[str_repeat('a', 33) => $complete], 'a provider name must match'];
        yield 'no label' => [['okta' => array_diff_key($complete, ['label' => true])], 'An sso.oidc provider needs label, issuer, client_id and client_secret.'];
        yield 'no issuer' => [['okta' => array_diff_key($complete, ['issuer' => true])], 'An sso.oidc provider needs label, issuer, client_id and client_secret.'];
        yield 'no client id' => [['okta' => array_diff_key($complete, ['client_id' => true])], 'An sso.oidc provider needs label, issuer, client_id and client_secret.'];
        yield 'no client secret' => [['okta' => array_diff_key($complete, ['client_secret' => true])], 'An sso.oidc provider needs label, issuer, client_id and client_secret.'];
        yield 'a plain http issuer' => [['okta' => ['issuer' => 'http://idp.a.test'] + $complete], 'sso.oidc.okta.issuer": "http:\\/\\/idp.a.test" is not an https URL.'];
        yield 'scopes without openid' => [['okta' => ['scopes' => ['email']] + $complete], 'The scopes of an sso.oidc provider must include openid.'];
        yield 'an enabled switch from the environment' => [['okta' => ['enabled' => '%env(bool:X)%'] + $complete], 'sso.oidc.<name>.enabled is fixed when the container is compiled'];
        yield 'a provider switched from the environment' => [['okta' => '%env(bool:X)%'], 'sso.oidc.<name>.enabled is fixed when the container is compiled'];
    }

    /**
     * @param array<string, mixed> $oidc
     */
    #[DataProvider('invalidOidc')]
    public function test_an_invalid_oidc_provider_is_refused(array $oidc, string $message): void
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage($message);

        $this->process(['sso' => ['api_origin' => 'https://api.a.test', 'oidc' => $oidc]] + self::minimalConfig());
    }

    public function test_a_name_of_32_characters_is_accepted(): void
    {
        $name = 'a' . str_repeat('-', 30) . '9';

        self::assertSame([$name], array_keys($this->process(['sso' => ['oidc' => [$name => false]]] + self::minimalConfig())['sso']['oidc']));
    }

    public function test_an_enabled_provider_turns_sso_on(): void
    {
        $sso = $this->process(['sso' => ['api_origin' => 'https://api.a.test', 'github' => ['client_id' => 'id', 'client_secret' => 'secret']]] + self::minimalConfig())['sso'];

        self::assertTrue($sso['github']['enabled']);
        self::assertTrue(Configuration::isSsoEnabled($sso));
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string}>
     */
    public static function invalidSso(): iterable
    {
        yield 'no api origin' => [['google' => ['client_id' => 'id', 'client_secret' => 'secret']], 'sso needs sso.api_origin'];
        yield 'no client id' => [['api_origin' => 'https://a.test', 'google' => ['client_secret' => 'secret']], 'sso.google needs client_id and client_secret.'];
        yield 'no client secret' => [['api_origin' => 'https://a.test', 'microsoft' => ['client_id' => 'id']], 'sso.microsoft needs client_id and client_secret.'];
        yield 'an unknown tenant' => [['microsoft' => ['tenant' => 'contoso.com']], 'is not `organizations`, `common`, `consumers` or a tenant id.'];
        yield 'an enabled switch from the environment' => [['github' => ['enabled' => '%env(bool:X)%']], 'sso.github.enabled is fixed when the container is compiled'];
        yield 'github domains, even empty' => [['github' => ['allowed_domains' => []]], 'sso.github.allowed_domains is not supported'];
        yield 'github domains' => [['github' => ['allowed_domains' => ['example.com']]], 'sso.github.allowed_domains is not supported: GitHub can still call an email address verified after its owner has lost it, so a GitHub account is only ever linked by its user while signed in.'];
        yield 'a provider switched from the environment' => [['github' => '%env(bool:X)%'], 'sso.github.enabled is fixed when the container is compiled'];
    }

    /**
     * @param array<string, mixed> $sso
     */
    #[DataProvider('invalidSso')]
    public function test_an_incomplete_sso_configuration_is_refused(array $sso, string $message): void
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage($message);

        $this->process(['sso' => $sso] + self::minimalConfig());
    }

    public function test_a_later_list_of_domains_or_tenants_replaces_an_earlier_one(): void
    {
        $sso = (new Processor())->processConfiguration(new Configuration(), [
            self::minimalConfig() + ['sso' => ['google' => ['enabled' => false, 'allowed_domains' => ['a.test']], 'microsoft' => ['enabled' => false, 'allowed_tenants' => ['x']]]],
            ['sso' => ['google' => ['enabled' => false, 'allowed_domains' => []], 'microsoft' => ['enabled' => false, 'allowed_tenants' => ['y']]]],
        ])['sso'];

        self::assertSame([[], ['y']], [$sso['google']['allowed_domains'], $sso['microsoft']['allowed_tenants']]);
    }
}
