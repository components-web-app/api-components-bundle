<?php

/*
 * This file is part of the CWA API Bundle
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Cwa\ApiBundle\DependencyInjection;

use Cwa\ApiBundle\ApiResource\ResourceManifest;
use Cwa\ApiBundle\Command\PurgeBinCommand;
use Cwa\ApiBundle\DependencyInjection\Config\EnvAwareScalarNodeDefinition;
use Cwa\ApiBundle\DependencyInjection\Config\EnvPlaceholder;
use Cwa\ApiBundle\Entity\Core\RoutableInterface;
use Cwa\ApiBundle\Entity\Core\Route;
use Cwa\ApiBundle\Entity\Core\SiteConfigParameter;
use Cwa\ApiBundle\EventListener\Api\CacheHeadersEventListener;
use Cwa\ApiBundle\Factory\AuditLog\AuditLogAlertEmailFactory;
use Cwa\ApiBundle\Fixture\Asset\FixtureAssetStoreFactory;
use Cwa\ApiBundle\Helper\AuditLog\Alert\AuditLogAlerter;
use Cwa\ApiBundle\Helper\AuditLog\Alert\AuditLogAlertMailer;
use Cwa\ApiBundle\Helper\AuditLog\AuditLogLimits;
use Cwa\ApiBundle\Helper\ChangeHistory\ChangeHistoryLimits;
use Cwa\ApiBundle\Helper\ChangeHistory\ContributorsClaim;
use Cwa\ApiBundle\Helper\ComponentBin\BinRetention;
use Cwa\ApiBundle\Helper\Login\EmailRequestLimiter;
use Cwa\ApiBundle\Helper\RefererUrlResolver;
use Cwa\ApiBundle\Helper\RichText\RichTextCleaner;
use Cwa\ApiBundle\Helper\Session\IdleTimeout;
use Cwa\ApiBundle\Helper\Session\SessionMaxAge;
use Cwa\ApiBundle\Helper\Sso\Oidc\OidcConfiguration;
use Cwa\ApiBundle\Helper\Sso\Provider\MicrosoftProvider;
use Cwa\ApiBundle\Helper\Sso\Provider\OidcProvider;
use Cwa\ApiBundle\Helper\Sso\SsoProviders;
use Cwa\ApiBundle\Helper\TwoFactor\TwoFactorPolicy;
use Cwa\ApiBundle\Helper\TwoFactor\TwoFactorSetupSkip;
use Cwa\ApiBundle\Helper\Uploadable\UploadLimits;
use Cwa\ApiBundle\HttpCache\HttpCachePurger;
use Cwa\ApiBundle\Imagine\PhpMemoryLimit;
use Cwa\ApiBundle\Mcp\SignIn\AssistantHost;
use Cwa\ApiBundle\Message\WarmHttpCacheMessage;
use Cwa\ApiBundle\MessageHandler\WarmHttpCacheHandler;
use Cwa\ApiBundle\Security\AdminRoles;
use Cwa\ApiBundle\Security\ClientIpAddressResolver;
use Cwa\ApiBundle\Security\EventListener\LoginThrottleListener;
use Cwa\ApiBundle\Utility\EmailRecipientList;
use Cwa\ApiBundle\Validator\Constraints\PasswordPolicy;
use Cwa\ApiBundle\Validator\Constraints\UploadedImage;
use Symfony\Component\Config\Definition\Builder\ArrayNodeDefinition;
use Symfony\Component\Config\Definition\Builder\NodeBuilder;
use Symfony\Component\Config\Definition\Builder\NodeDefinition;
use Symfony\Component\Config\Definition\Builder\TreeBuilder;
use Symfony\Component\Config\Definition\ConfigurationInterface;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Exception\InvalidArgumentException as MimeInvalidArgumentException;
use Symfony\Component\Mime\Exception\RfcComplianceException;

/**
 * @author Daniel West <daniel@silverback.is>
 */
class Configuration implements ConfigurationInterface
{
    public const array SCHEDULED_EXPIRY_RESOURCE_CLASSES = [Route::class, RoutableInterface::class, ResourceManifest::class];
    public const array PURGE_RENDERED_HTML_CLASSES = [SiteConfigParameter::class];

    private const string DOCTRINE_REFRESH_TOKEN_STORAGE = 'cwa_api.refresh_token.storage.doctrine';

    public function getConfigTreeBuilder(): TreeBuilder
    {
        $treeBuilder = new TreeBuilder('cwa_api', 'array', self::nodeBuilder());
        $rootNode = $treeBuilder->getRootNode();
        $this->addWebsiteNameNode($rootNode);
        $rootNode
            ->children()
                ->scalarNode('table_prefix')->defaultValue('_acb_')->end()
                ->scalarNode('metadata_key')->defaultValue('_metadata')->end()
                ->arrayNode('emails')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->scalarNode('from')
                            ->info('The sender, bare or `Name <address>`, of every email sent with no From of its own, the application\'s included. Null sets none.')
                            ->defaultValue('%env(default::MAILER_EMAIL)%')
                        ->end()
                        ->scalarNode('logo')
                            ->info('The Twig path of the logo at the top of every email the bundle sends.')
                            ->cannotBeEmpty()
                            ->defaultValue('@CwaApi/assets/images/email_logo.png')
                        ->end()
                        ->append(self::positiveIntegerOrNullNode('logo_width', 'The width in pixels the logo is shown at, so a 2x image renders sharp. Null shows it at its own width.'))
                    ->end()
                ->end()
                ->scalarNode('client_address_resolver')
                    ->info('The id of a service implementing ClientAddressResolverInterface, which gives the visitor address the assistant sign-in and two-factor limits count by. The default is the client IP Symfony trusts, so `framework.trusted_proxies` must be right; behind a CDN whose edge addresses many visitors share, name a service that reads the visitor address the CDN forwards.')
                    ->cannotBeEmpty()
                    ->defaultValue(ClientIpAddressResolver::SERVICE_ID)
                    ->beforeNormalization()->ifTrue(static fn (mixed $id): bool => EnvPlaceholder::isIn($id) || (\is_string($id) && str_contains($id, '%env(')))->then(self::refuseEnvironmentVariable('client_address_resolver'))->end()
                ->end()
            ->end();

        $this->addMercureNode($rootNode);
        $this->addRealtimeNode($rootNode);
        $this->addMcpNode($rootNode);
        $this->addTwoFactorNode($rootNode);
        $this->addSsoNode($rootNode);
        $this->addRouteSecurityNode($rootNode);
        $this->addRoutableSecurityNode($rootNode);
        $this->addRefreshTokenNode($rootNode);
        $this->addPublishableNode($rootNode);
        $this->addEnabledComponentsNode($rootNode);
        $this->addUserNode($rootNode);
        $this->addHttpCacheNode($rootNode);
        $this->addHealthCheckNode($rootNode);
        $this->addImagineNode($rootNode);
        $this->addUploadableNode($rootNode);
        $this->addFixturesNode($rootNode);
        $this->addUuidUriVariablesNode($rootNode);
        $this->addChangeHistoryNode($rootNode);
        $this->addBinNode($rootNode);
        $this->addAuditLogNode($rootNode);

        return $treeBuilder;
    }

    public function getPrependTreeBuilder(): TreeBuilder
    {
        $treeBuilder = new TreeBuilder('cwa_api');
        $rootNode = $treeBuilder->getRootNode();
        $rootNode->ignoreExtraKeys();
        $this->addWebsiteNameNode($rootNode);
        $this->addRealtimeNode($rootNode);
        $rootNode
            ->children()
                ->arrayNode('mercure')
                    ->addDefaultsIfNotSet()
                    ->ignoreExtraKeys()
                    ->children()
                        ->append(self::mercureHubNameNode())
                    ->end()
                ->end()
            ->end();
        $this->addMcpNode($rootNode, false);
        $rootNode
            ->children()
                ->arrayNode('user')
                    ->isRequired()
                    ->ignoreExtraKeys()
                    ->children()
                        ->scalarNode('class_name')
                            ->cannotBeEmpty()
                            ->isRequired()
                        ->end()
                    ->end()
                ->end()
            ->end();

        return $treeBuilder;
    }

    private function addWebsiteNameNode(ArrayNodeDefinition $rootNode): void
    {
        $rootNode
            ->children()
                ->scalarNode('website_name')->isRequired()->end()
            ->end();
    }

    private static function refuseEnvironmentVariable(string $path): \Closure
    {
        return static fn (): never => throw new InvalidConfigurationException(\sprintf('%s is fixed when the container is compiled, so it cannot be an environment variable.', $path));
    }

    private static function mercureHubNameNode(): NodeDefinition
    {
        return (new EnvAwareScalarNodeDefinition('hub_name'))->defaultNull()->beforeNormalization()->ifTrue(EnvPlaceholder::isIn(...))->then(self::refuseEnvironmentVariable('mercure.hub_name'))->end();
    }

    private static function positiveIntegerOrNullNode(string $name, string $info, ?int $default = null): NodeDefinition
    {
        return (new EnvAwareScalarNodeDefinition($name))
            ->info($info)
            ->defaultValue($default)
            ->validate()
                ->ifTrue(static fn (mixed $value): bool => null !== $value && (!\is_int($value) || $value < 1))
                ->thenInvalid('The value must be a positive integer, or null for none; got %s.')
            ->end();
    }

    private function addFixturesNode(ArrayNodeDefinition $rootNode): void
    {
        $rootNode
            ->children()
                ->arrayNode('fixtures')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->arrayNode('assets')
                            ->info('Where generate-fixtures stores uploaded files by content hash and where a scaffold loads them from. Unset, generate-fixtures writes readable copies beside the scaffold.')
                            ->canBeEnabled()
                            ->children()
                                ->scalarNode('store')
                                    ->info('local (a folder) or flysystem (one of the application\'s filesystem adapters).')
                                    ->defaultValue(FixtureAssetStoreFactory::LOCAL)
                                    ->validate()
                                        ->ifTrue(static fn (mixed $store): bool => !\in_array($store, [FixtureAssetStoreFactory::LOCAL, FixtureAssetStoreFactory::FLYSYSTEM], true))
                                        ->thenInvalid(\sprintf('The fixture asset store %%s is not one of "%s" or "%s".', FixtureAssetStoreFactory::LOCAL, FixtureAssetStoreFactory::FLYSYSTEM))
                                    ->end()
                                ->end()
                                ->scalarNode('path')
                                    ->info('The local store\'s folder. Null is an assets folder beside the scaffold class.')
                                    ->defaultNull()
                                ->end()
                                ->scalarNode('adapter')
                                    ->info('The flysystem store\'s filesystem adapter alias.')
                                    ->defaultNull()
                                ->end()
                                ->scalarNode('prefix')
                                    ->info('The flysystem store\'s folder within the adapter.')
                                    ->defaultValue('')
                                ->end()
                            ->end()
                            ->validate()
                                ->ifTrue(static fn (array $assets): bool => FixtureAssetStoreFactory::FLYSYSTEM === $assets['store'] && \in_array($assets['adapter'], [null, ''], true))
                                ->thenInvalid('The flysystem fixture asset store needs an adapter.')
                            ->end()
                        ->end()
                    ->end()
                ->end()
            ->end();
    }

    /**
     * @param list<string> $defaults
     */
    private static function additiveListInfo(array $defaults): string
    {
        return \sprintf('The CWA defaults (%s) always apply; configured classes are added to them, from the application or from any bundle that prepends this list.', implode(', ', array_map(static fn (string $class): string => '`' . $class . '`', $defaults)));
    }

    /**
     * @param list<string>  $defaults
     * @param array<string> $classes
     *
     * @return list<string>
     */
    private static function withDefaults(array $defaults, array $classes): array
    {
        return array_values(array_unique([...$defaults, ...$classes]));
    }

    private function addHttpCacheNode(ArrayNodeDefinition $rootNode): void
    {
        $rootNode
            ->children()
                ->arrayNode('http_cache')
                    ->addDefaultsIfNotSet()
                    ->info('Cache lifetimes for anonymous responses, and the resource classes whose writes invalidate the front end\'s rendered HTML. A response to a signed-in caller is always `private, no-store`, unless its operation sets the extra property `' . CacheHeadersEventListener::AUTHENTICATED_SHARED_CACHE_EXTRA_PROPERTY . '` to true.')
                    ->children()
                        ->arrayNode('scheduled_expiry_resource_classes')
                            ->info('Resource classes whose anonymous GET responses have `s-maxage` and `max-age` capped to the soonest future route go-live date, so a shared cache cannot serve them past a scheduled publication. ' . self::additiveListInfo(self::SCHEDULED_EXPIRY_RESOURCE_CLASSES))
                            ->scalarPrototype()->end()
                            ->defaultValue(self::SCHEDULED_EXPIRY_RESOURCE_CLASSES)
                            ->validate()->always(static fn (array $classes): array => self::withDefaults(self::SCHEDULED_EXPIRY_RESOURCE_CLASSES, $classes))->end()
                        ->end()
                        ->arrayNode('purge_rendered_html_classes')
                            ->info('Resource classes whose writes also purge the `' . HttpCachePurger::RENDERED_HTML_TAG . '` surrogate key, dropping every cached page the front end has rendered. Purging this key drops the whole HTML cache at once, so keep the list short and deliberate, and list only leaf resources that are not reachable as an association of another resource. ' . self::additiveListInfo(self::PURGE_RENDERED_HTML_CLASSES))
                            ->scalarPrototype()->end()
                            ->defaultValue(self::PURGE_RENDERED_HTML_CLASSES)
                            ->validate()->always(static fn (array $classes): array => self::withDefaults(self::PURGE_RENDERED_HTML_CLASSES, $classes))->end()
                        ->end()
                        ->arrayNode('warm_after_purge')
                            ->info('After a successful purge of the whole HTTP cache (`POST /_/http_cache/purge` with `{"all": true}`, `purge-http-cache --all`, a fixture load), and never after a purge of given paths or tags, dispatch a bounded warm of the public routes, shortest first, once with `Accept-Encoding: gzip` and once with `br`, as `' . WarmHttpCacheMessage::class . '` messages on `messenger.default_bus`. Route that message to an async transport: without one the warm runs inside the request or command that purged.')
                            ->canBeEnabled()
                            ->children()
                                ->scalarNode('base_url')
                                    ->info('The URL of the HTTP cache in front of the API, as `warm-http-cache --base-url`.')
                                    ->defaultValue('http://localhost')
                                    ->validate()
                                        ->ifTrue(static fn (mixed $value): bool => !\is_string($value) || !WarmHttpCacheHandler::isBaseUrl($value))
                                        ->thenInvalid('The warm base URL must be an http or https URL, got %s.')
                                    ->end()
                                ->end()
                                ->floatNode('max_time')
                                    ->beforeNormalization()->ifTrue(static fn (mixed $value): bool => \is_int($value))->then(static fn (int $value): float => (float) $value)->end()
                                    ->info('Seconds after which each warm stops starting requests; requests in flight still finish, so a warm can run up to max_time + timeout.')
                                    ->min(0.001)
                                    ->defaultValue(60.0)
                                ->end()
                                ->integerNode('concurrency')
                                    ->info('The most warm requests in flight at once.')
                                    ->min(1)
                                    ->defaultValue(2)
                                ->end()
                                ->floatNode('timeout')
                                    ->beforeNormalization()->ifTrue(static fn (mixed $value): bool => \is_int($value))->then(static fn (int $value): float => (float) $value)->end()
                                    ->info('The most seconds one warm request may take.')
                                    ->min(0.001)
                                    ->defaultValue(30.0)
                                ->end()
                                ->append(self::positiveIntegerOrNullNode('limit', 'Warm at most this many routes, shortest paths first; null warms every public route until the maximum time.'))
                                ->append(self::positiveIntegerOrNullNode('requests_per_connection', 'Send `Connection: close` on every Nth warm request, as `warm-http-cache --requests-per-connection`, so a Kubernetes Service, which balances per connection, spreads the warm across its pods; 1 opens a new connection for every request; null keeps connections alive.'))
                            ->end()
                        ->end()
                    ->end()
                ->end()
            ->end();
    }

    private function addHealthCheckNode(ArrayNodeDefinition $rootNode): void
    {
        $rootNode
            ->children()
                ->arrayNode('health_check')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->arrayNode('content')
                            ->addDefaultsIfNotSet()
                            ->children()
                                ->arrayNode('notify')
                                    ->addDefaultsIfNotSet()
                                    ->info('Emails sent by `cwa:api:check-content-health` when its result differs from the last stored report. No recipients means no emails.')
                                    ->children()
                                        ->variableNode('recipients')
                                            ->info('Email addresses, bare or `Name <address>`: a list, or one comma-separated string so that an environment variable can supply them. Quote a name containing a comma.')
                                            ->defaultValue([])
                                            ->beforeNormalization()
                                                ->ifNull()
                                                ->thenEmptyArray()
                                            ->end()
                                            ->validate()
                                                ->ifTrue(static fn (mixed $recipients): bool => !self::areEmailAddresses($recipients))
                                                ->thenInvalid('The content health check notification recipients %s must be email addresses.')
                                            ->end()
                                        ->end()
                                        ->scalarNode('admin_page_path')
                                            ->info('The front-end path of the admin page listing orphaned resources, linked from the email on the `user.email_links.default_origin`.')
                                            ->cannotBeEmpty()
                                            ->defaultValue('/_cwa/orphaned')
                                        ->end()
                                        ->scalarNode('subject')->cannotBeEmpty()->defaultValue('Orphaned resources changed on {{ website_name }}')->end()
                                    ->end()
                                ->end()
                            ->end()
                        ->end()
                        ->arrayNode('uploadable')
                            ->addDefaultsIfNotSet()
                            ->info('The orphaned files report: stored files under an uploadable field\'s filesystem and prefix that no uploadable row references.')
                            ->children()
                                ->integerNode('minimum_age')
                                    ->info('Seconds since a file was last modified before it can be reported. An upload is stored before its row is flushed, so a younger file may be one being uploaded now.')
                                    ->min(0)
                                    ->defaultValue(3600)
                                ->end()
                                ->arrayNode('excluded_paths')
                                    ->info('Path prefixes never listed or reported on any scanned filesystem, for anything else the application stores beside its uploads. Imagine cache prefixes are excluded without being listed here.')
                                    ->scalarPrototype()->end()
                                    ->defaultValue([])
                                ->end()
                            ->end()
                        ->end()
                    ->end()
                ->end()
            ->end();
    }

    private function addUuidUriVariablesNode(ArrayNodeDefinition $rootNode): void
    {
        $rootNode
            ->children()
                ->arrayNode('uuid_uri_variables')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->arrayNode('accept_any_identifier')
                            ->info('Resource classes, matched exactly, whose item identifier is passed to their provider as it is when it is not a UUID, instead of a 404. The provider must resolve the string, or return null for one it cannot. Route, ComponentGroup and Form are always included.')
                            ->scalarPrototype()->end()
                            ->defaultValue([])
                        ->end()
                    ->end()
                ->end()
            ->end();
    }

    private function addImagineNode(ArrayNodeDefinition $rootNode): void
    {
        $rootNode
            ->children()
                ->arrayNode('imagine')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->scalarNode('memory_limit')
                            ->info('The PHP memory limit an imagine filter is generated under, raised only for the generation and restored after it, in PHP shorthand (e.g. "512M"). A filter whose estimated cost does not fit under it is skipped and logged. A higher memory_limit is kept; null generates under the current limit.')
                            ->defaultValue('320M')
                            ->validate()
                                ->ifTrue(static fn (mixed $value): bool => null !== $value && (!\is_string($value) || null === PhpMemoryLimit::parse($value)))
                                ->thenInvalid('The imagine memory_limit must be a positive size in PHP shorthand such as "512M", or null; got %s.')
                            ->end()
                        ->end()
                    ->end()
                ->end()
            ->end();
    }

    private function addUploadableNode(ArrayNodeDefinition $rootNode): void
    {
        $rootNode
            ->children()
                ->arrayNode('uploadable')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->arrayNode('cache_control')
                            ->addDefaultsIfNotSet()
                            ->info('The Cache-Control written on stored files, on Google Cloud Storage and S3 adapters only. A field overrides either value with `cacheControl:` or `imagineCacheControl:` on its #[UploadableField], and `false` there writes none. null writes none.')
                            ->children()
                                ->append($this->cacheControlNode('original', 'public, max-age=31536000, immutable', 'For an uploaded file. A stored name is never reused, so it can be immutable.'))
                                ->append($this->cacheControlNode('imagine', 'public, max-age=2592000', 'For an imagine variant, which is rewritten at the same path when its filter is regenerated.'))
                            ->end()
                        ->end()
                        ->append(self::positiveIntegerOrNullNode('image_max_pixels', 'The pixel limit of a #[UploadedImage] constraint that sets no maxPixels, on upload and in the orphaned files report. 30 megapixels fits the default imagine memory_limit. null sets no limit.', UploadedImage::DEFAULT_MAX_PIXELS))
                        ->append(self::maxSizeNode('image_max_size', 'The size limit of a #[UploadedImage] constraint that sets no maxSize, on upload and in the orphaned files report, as Symfony\'s File maxSize takes it: bytes, or a number with k, M, G, Ki, Mi or Gi, such as "20M". null sets no limit.'))
                        ->arrayNode('profiles')
                            ->info('Named upload profiles for #[UploadedFile(profile: \'<name>\')], on upload and in the orphaned files report. A profile\'s value applies only where the constraint does not set that option itself.')
                            ->useAttributeAsKey('name')
                            ->normalizeKeys(false)
                            ->validate()
                                ->ifTrue(static fn (array $profiles): bool => [] !== array_filter(array_keys($profiles), static fn (int|string $name): bool => 1 !== preg_match(UploadLimits::NAME_PATTERN, (string) $name)))
                                ->thenInvalid('An upload profile name must start with a lower-case letter and hold only lower-case letters, digits and underscores; got %s.')
                            ->end()
                            ->arrayPrototype()
                                ->children()
                                    ->append(self::maxSizeNode('max_size', 'The size limit, as Symfony\'s File maxSize takes it, such as "10M". null sets none.'))
                                    ->arrayNode('mime_types')
                                        ->info('The allowed media types, such as application/pdf or image/*. Empty allows any.')
                                        ->scalarPrototype()->end()
                                        ->defaultValue([])
                                    ->end()
                                ->end()
                            ->end()
                        ->end()
                    ->end()
                ->end()
            ->end();
    }

    private static function maxSizeNode(string $name, string $info): NodeDefinition
    {
        return (new EnvAwareScalarNodeDefinition($name))
            ->info($info)
            ->defaultNull()
            ->validate()
                ->ifTrue(static fn (mixed $value): bool => null !== $value && !UploadLimits::isMaxSize($value))
                ->thenInvalid('A maximum size must be a positive number of bytes or a size such as "20M", or null for none; got %s.')
            ->end();
    }

    private function cacheControlNode(string $name, string $default, string $info): NodeDefinition
    {
        return (new EnvAwareScalarNodeDefinition($name))
            ->info($info)
            ->defaultValue($default)
            ->validate()
                ->ifTrue(static fn (mixed $value): bool => null !== $value && (!\is_string($value) || '' === trim($value)))
                ->thenInvalid('A Cache-Control must be a header value such as "public, max-age=3600", or null for none; got %s.')
            ->end();
    }

    private static function areEmailAddresses(mixed $recipients): bool
    {
        if (\is_string($recipients)) {
            $recipients = EmailRecipientList::split($recipients);
        }
        if (!\is_array($recipients)) {
            return false;
        }
        foreach ($recipients as $recipient) {
            if (!\is_string($recipient)) {
                return false;
            }
            $recipient = trim($recipient);
            if ('' !== $recipient && !EnvPlaceholder::isIn($recipient) && !self::isEmailAddress($recipient)) {
                return false;
            }
        }

        return true;
    }

    private static function isEmailAddress(string $value): bool
    {
        try {
            Address::create($value);
        } catch (RfcComplianceException|MimeInvalidArgumentException) {
            return false;
        }

        return true;
    }

    private function addMercureNode(ArrayNodeDefinition $rootNode): void
    {
        $rootNode
            ->children()
                ->arrayNode('mercure')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->append(self::mercureHubNameNode())
                        ->booleanNode('secure_subscriptions')
                            ->defaultFalse()
                            ->info('When true, subscriber JWT tokens only include topics for resources the current user can access. Requires class-level security expressions (i.e. no "object" variable) on API operations to be evaluated at subscription time.')
                        ->end()
                        ->arrayNode('cookie')
                            ->addDefaultsIfNotSet()
                            ->children()
                                 ->scalarNode('samesite')->defaultValue(Cookie::SAMESITE_STRICT)
                                ->end()
                            ->end()
                        ->end()
                    ->end()
                ->end()
            ->end();
    }

    private function addRealtimeNode(ArrayNodeDefinition $rootNode): void
    {
        $rootNode
            ->children()
                ->arrayNode('realtime')
                    ->info('The admin real-time channel, POST /_/realtime. Disabled, the endpoint is a 404 and no subscriber cookie grants its topic. Fixed when the container is compiled: `enabled` must be a literal boolean, never an environment variable.')
                    ->canBeDisabled()
                    ->beforeNormalization()
                        ->ifTrue(static fn (mixed $value): bool => \is_string($value) || (\is_array($value) && \is_string($value['enabled'] ?? null)))
                        ->then(static fn (): never => throw new InvalidConfigurationException('realtime.enabled is fixed when the container is compiled, so it must be a literal boolean, not an environment variable.'))
                    ->end()
                    ->children()
                        ->scalarNode('hub')
                            ->info('The mercure-bundle hub the channel publishes through. Unset, the bundle adds a `cwa_realtime` hub copying `mercure.hub_name`, else the default hub, whose HTTP client gives up after 1 second with no retries. Fixed when the container is compiled.')
                            ->defaultNull()
                            ->beforeNormalization()->ifTrue(EnvPlaceholder::isIn(...))->then(self::refuseEnvironmentVariable('realtime.hub'))->end()
                        ->end()
                    ->end()
                ->end()
            ->end();
    }

    private function addAuditLogNode(ArrayNodeDefinition $rootNode): void
    {
        $rootNode
            ->children()
                ->arrayNode('audit_log')
                    ->info('An append-only record of security events, readable by user admins. Needs a migration for its table.')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->integerNode('max_age_days')
                            ->info(\sprintf('Days an entry is kept before the purge command removes it, from %d to %d.', AuditLogLimits::MIN_AGE_DAYS, AuditLogLimits::MAX_AGE_DAYS))
                            ->min(AuditLogLimits::MIN_AGE_DAYS)
                            ->max(AuditLogLimits::MAX_AGE_DAYS)
                            ->defaultValue(AuditLogLimits::DEFAULT_AGE_DAYS)
                        ->end()
                        ->integerNode('client_address_max_age_days')
                            ->info(\sprintf('Days an entry keeps its client address before the purge command clears it, from %d to %d.', AuditLogLimits::MIN_AGE_DAYS, AuditLogLimits::MAX_AGE_DAYS))
                            ->min(AuditLogLimits::MIN_AGE_DAYS)
                            ->max(AuditLogLimits::MAX_AGE_DAYS)
                            ->defaultValue(AuditLogLimits::DEFAULT_CLIENT_ADDRESS_AGE_DAYS)
                        ->end()
                        ->append($this->auditLogAlertsNode())
                    ->end()
                ->end()
            ->end();
    }

    private function auditLogAlertsNode(): NodeDefinition
    {
        $node = new ArrayNodeDefinition('alerts');
        $node->setBuilder(self::nodeBuilder());
        $children = $node
            ->info('Emails to user admins when a security event in the audit log matches a rule. Each rule sends at most one email per subject in its window.')
            ->addDefaultsIfNotSet()
            ->children()
                ->variableNode('recipients')
                    ->info('Email addresses, bare or `Name <address>`: a list, or one comma-separated string so that an environment variable can supply them. None means every enabled user who reaches ROLE_USER_ADMIN.')
                    ->defaultNull()
                    ->validate()
                        ->ifTrue(static fn (mixed $recipients): bool => null !== $recipients && !self::areEmailAddresses($recipients))
                        ->thenInvalid('The audit log alert recipients %s must be email addresses.')
                    ->end()
                ->end()
                ->scalarNode('admin_page_path')
                    ->info('The front-end path of the security log, linked from the email on the `user.email_links.default_origin`.')
                    ->cannotBeEmpty()
                    ->defaultValue(AuditLogAlertMailer::DEFAULT_ADMIN_PAGE_PATH)
                ->end()
                ->scalarNode('subject')->cannotBeEmpty()->defaultValue(AuditLogAlertEmailFactory::DEFAULT_SUBJECT)->end();
        $children->append(self::auditLogAlertRuleNode(AuditLogAlerter::FAILED_SIGN_INS, 'Failed sign-ins for one account, or from one network (an IPv6 /64), reaching `threshold` within `window_minutes`.', true));
        $children->append(self::auditLogAlertRuleNode(AuditLogAlerter::ADMIN_ROLE_GRANTED, 'An account given a role that reaches an admin role it did not reach before, when created or changed.'));
        $children->append(self::auditLogAlertRuleNode(AuditLogAlerter::TWO_FACTOR_RESET, 'Two-factor sign-in turned off for an account by anyone other than its owner.'));
        $children->append(self::auditLogAlertRuleNode(AuditLogAlerter::IMPERSONATION_STARTED, 'A user starting to act as another account (`switch_user`), once for each user and account in `window_minutes`.'));

        return $node;
    }

    private static function nodeBuilder(): NodeBuilder
    {
        return (new NodeBuilder())->setNodeClass('scalar', EnvAwareScalarNodeDefinition::class);
    }

    private static function auditLogAlertRuleNode(string $rule, string $info, bool $hasThreshold = false): NodeDefinition
    {
        $node = new ArrayNodeDefinition($rule);
        $node->setBuilder(self::nodeBuilder());
        $children = $node
            ->info($info)
            ->addDefaultsIfNotSet()
            ->children()
                ->booleanNode('enabled')->defaultTrue()->end()
                ->integerNode('window_minutes')
                    ->info(\sprintf('Minutes in each window, from 1 to %d.', AuditLogAlerter::MAX_WINDOW_MINUTES))
                    ->min(1)
                    ->max(AuditLogAlerter::MAX_WINDOW_MINUTES)
                    ->defaultValue(AuditLogAlerter::DEFAULT_WINDOW_MINUTES)
                ->end();
        if ($hasThreshold) {
            $children
                ->integerNode('threshold')
                    ->info('Failures in one window that send the alert.')
                    ->min(1)
                    ->max(10000)
                    ->defaultValue(AuditLogAlerter::DEFAULT_THRESHOLD)
                ->end();
        }

        return $node;
    }

    private function addBinNode(ArrayNodeDefinition $rootNode): void
    {
        $rootNode
            ->children()
                ->arrayNode('bin')
                    ->info('The bin holding components removed from a page until they are restored or deleted for good.')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->integerNode('max_age_days')
                            ->info(\sprintf('Days a component stays in the bin before `%s` deletes it for good, from %d to %d.', PurgeBinCommand::NAME, BinRetention::MIN_AGE_DAYS, BinRetention::MAX_AGE_DAYS))
                            ->min(BinRetention::MIN_AGE_DAYS)
                            ->max(BinRetention::MAX_AGE_DAYS)
                            ->defaultValue(BinRetention::DEFAULT_AGE_DAYS)
                        ->end()
                    ->end()
                ->end()
            ->end();
    }

    private function addChangeHistoryNode(ArrayNodeDefinition $rootNode): void
    {
        $rootNode
            ->children()
                ->arrayNode('change_history')
                    ->info('A site-wide history of content changes, readable by whoever may edit drafts; a restore needs the permission of the write it makes. On by default and needs a migration for its table. `enabled` is fixed when the container is compiled, so it must be a literal boolean.')
                    ->canBeDisabled()
                    ->beforeNormalization()
                        ->ifTrue(static fn (mixed $value): bool => \is_string($value) || (\is_array($value) && \is_string($value['enabled'] ?? null)))
                        ->then(self::refuseEnvironmentVariable('change_history.enabled'))
                    ->end()
                    ->children()
                        ->integerNode('max_age_days')
                            ->info(\sprintf('Days an entry is kept before the purge command removes it, from %d to %d.', ChangeHistoryLimits::MIN_AGE_DAYS, ChangeHistoryLimits::MAX_AGE_DAYS))
                            ->min(ChangeHistoryLimits::MIN_AGE_DAYS)
                            ->max(ChangeHistoryLimits::MAX_AGE_DAYS)
                            ->defaultValue(ChangeHistoryLimits::DEFAULT_AGE_DAYS)
                        ->end()
                        ->integerNode('max_entries')
                            ->info(\sprintf('The most entries the purge command keeps, oldest removed first, from %d to %d. The latest publish of each component is always kept, so the history can exceed it by one entry per published component.', ChangeHistoryLimits::MIN_ENTRIES, ChangeHistoryLimits::MAX_ENTRIES))
                            ->min(ChangeHistoryLimits::MIN_ENTRIES)
                            ->max(ChangeHistoryLimits::MAX_ENTRIES)
                            ->defaultValue(ChangeHistoryLimits::DEFAULT_ENTRIES)
                        ->end()
                        ->arrayNode('contributors')
                            ->info(\sprintf('Who typed a save, vouched for by a trusted co-editing service in a signed %s header (an ES256 JWT) and recorded on the entry beside who saved it.', ContributorsClaim::HEADER))
                            ->addDefaultsIfNotSet()
                            ->children()
                                ->scalarNode('public_key')
                                    ->info('The co-editing service\'s P-256 public key in PEM. Null records no contributors and ignores the header.')
                                    ->defaultNull()
                                ->end()
                                ->arrayNode('additional_public_keys')
                                    ->info('Further P-256 public keys in PEM a claim may be signed with, such as the previous key while rotating. Used only when public_key is set.')
                                    ->scalarPrototype()->end()
                                    ->defaultValue([])
                                ->end()
                            ->end()
                        ->end()
                    ->end()
                ->end()
            ->end();
    }

    private function addSsoNode(ArrayNodeDefinition $rootNode): void
    {
        $sso = $rootNode
            ->children()
                ->arrayNode('sso')
                    ->info('Sign-in with Google, Microsoft, GitHub or any OpenID Connect provider for users who already have an account. It never creates one. Needs symfony/http-client.')
                    ->addDefaultsIfNotSet()
                    ->validate()
                        ->ifTrue(static fn (array $sso): bool => self::isSsoEnabled($sso) && null === $sso['api_origin'])
                        ->thenInvalid('sso needs sso.api_origin, the public origin of this API, which providers send the browser back to.')
                    ->end()
                    ->children()
                        ->scalarNode('api_origin')
                            ->info('The public origin of this API, such as https://www.example.com. The redirect URI registered with each provider is this origin and the callback route, never anything from a request.')
                            ->defaultNull()
                        ->end()
                        ->scalarNode('front_end_origin')
                            ->info('The origin of the front end a sign-in returns to. Null uses `user.email_links.default_origin`.')
                            ->defaultNull()
                        ->end()
                        ->scalarNode('login_path')
                            ->info('The front end path of the login page, where a sign-in that needs a second factor or that failed lands.')
                            ->cannotBeEmpty()
                            ->defaultValue('/login')
                        ->end()
                        ->scalarNode('default_redirect_path')
                            ->info('The front end path a sign-in lands on when it was given no `redirect`, or one that is not a plain internal path.')
                            ->cannotBeEmpty()
                            ->defaultValue('/')
                        ->end()
                    ->end();
        foreach (SsoProviders::PRESETS as $preset => $name) {
            $provider = $sso->children()->arrayNode($preset);
            $provider
                ->info(\sprintf('Sign-in with %s. `enabled` is fixed when the container is compiled, so it is a literal boolean; the client id and secret may come from the environment.', $name))
                ->canBeEnabled()
                ->beforeNormalization()
                    ->ifTrue(static fn (mixed $value): bool => \is_string($value) || (\is_array($value) && \is_string($value['enabled'] ?? null)))
                    ->then(self::refuseEnvironmentVariable(\sprintf('sso.%s.enabled', $preset)))
                ->end()
                ->beforeNormalization()
                    ->ifTrue(static fn (mixed $value): bool => SsoProviders::GITHUB === $preset && \is_array($value) && \array_key_exists('allowed_domains', $value))
                    ->then(static fn (): never => throw new InvalidConfigurationException('sso.github.allowed_domains is not supported: GitHub can still call an email address verified after its owner has lost it, so a GitHub account is only ever linked by its user while signed in.'))
                ->end()
                ->validate()
                    ->ifTrue(static fn (array $config): bool => $config['enabled'] && (null === $config['client_id'] || null === $config['client_secret']))
                    ->thenInvalid(\sprintf('sso.%s needs client_id and client_secret.', $preset))
                ->end();
            $children = $provider->children();
            $children
                ->scalarNode('client_id')->defaultNull()->end()
                ->scalarNode('client_secret')->defaultNull()->end();
            if (SsoProviders::GITHUB === $preset) {
                continue;
            }
            $children
                ->arrayNode('allowed_domains')
                    ->info('Email domains whose users may link this provider on their first sign-in with it, when the provider vouches for the address and it is the verified email address of a user who reaches no admin role. Empty links nobody automatically.')
                    ->performNoDeepMerging()
                    ->scalarPrototype()->end()
                    ->defaultValue([])
                ->end();
            if (SsoProviders::MICROSOFT === $preset) {
                $children
                    ->scalarNode('tenant')
                        ->info('The Microsoft identity platform tenant: `organizations` (any work or school account), `common`, `consumers`, or one tenant id. Add the `auth_time` optional claim to the app registration: reauthenticating an SSO-only user needs it.')
                        ->defaultValue('organizations')
                        ->validate()
                            ->ifTrue(static fn (mixed $tenant): bool => !EnvPlaceholder::isIn($tenant) && !MicrosoftProvider::isTenant($tenant))
                            ->thenInvalid('%s is not `organizations`, `common`, `consumers` or a tenant id.')
                        ->end()
                    ->end()
                    ->arrayNode('allowed_tenants')
                        ->info('Tenant ids whose accounts may sign in. Empty allows every tenant `tenant` allows. Listing a tenant trusts its administrators, who control the email addresses of its accounts: only an account of a listed tenant whose ID token carries `xms_edov: true` has its `email` treated as verified, so add the `xms_edov` optional claim to the app registration.')
                        ->performNoDeepMerging()
                        ->scalarPrototype()->end()
                        ->defaultValue([])
                    ->end();
            }
        }
        self::addOidcNode($sso);
    }

    private static function addOidcNode(ArrayNodeDefinition $sso): void
    {
        $provider = $sso->children()
            ->arrayNode('oidc')
                ->info('Sign-in with any OpenID Connect provider (Okta, a single Entra tenant, Keycloak, Authentik), keyed by its name, which is stored with each linked account and appears in the provider routes. A name matches `^[a-z][a-z0-9_-]{0,31}$` and is never a preset\'s.')
                ->useAttributeAsKey('name')
                ->normalizeKeys(false)
                ->validate()
                    ->always(static function (array $providers): array {
                        foreach (array_keys($providers) as $name) {
                            if (!OidcProvider::isName($name)) {
                                throw new InvalidConfigurationException(\sprintf('sso.oidc.%s: a provider name must match ^[a-z][a-z0-9_-]{0,31}$ and must not be google, microsoft or github.', $name));
                            }
                        }

                        return $providers;
                    })
                ->end()
                ->arrayPrototype();
        $provider
            ->canBeDisabled()
            ->beforeNormalization()
                ->ifTrue(static fn (mixed $value): bool => \is_string($value) || (\is_array($value) && \is_string($value['enabled'] ?? null)))
                ->then(self::refuseEnvironmentVariable('sso.oidc.<name>.enabled'))
            ->end()
            ->validate()
                ->ifTrue(static fn (array $config): bool => $config['enabled'] && (null === $config['label'] || null === $config['issuer'] || null === $config['client_id'] || null === $config['client_secret']))
                ->thenInvalid('An sso.oidc provider needs label, issuer, client_id and client_secret.')
            ->end()
            ->children()
                ->scalarNode('label')
                    ->info('The name the sign-in button and the account emails show.')
                    ->defaultNull()
                ->end()
                ->scalarNode('issuer')
                    ->info('The issuer, exactly as the provider\'s ID tokens state it. The endpoints and signing keys come from `<issuer>/.well-known/openid-configuration`, whose `issuer` must be the same string; it is cached for an hour, and a failed fetch for a minute.')
                    ->defaultNull()
                    ->validate()
                        ->ifTrue(static fn (mixed $issuer): bool => null !== $issuer && !EnvPlaceholder::isIn($issuer) && !OidcConfiguration::isHttpsUrl($issuer))
                        ->thenInvalid('%s is not an https URL.')
                    ->end()
                ->end()
                ->scalarNode('client_id')->defaultNull()->end()
                ->scalarNode('client_secret')->defaultNull()->end()
                ->arrayNode('scopes')
                    ->performNoDeepMerging()
                    ->scalarPrototype()->end()
                    ->defaultValue(OidcProvider::DEFAULT_SCOPES)
                    ->validate()
                        ->ifTrue(static fn (array $scopes): bool => !\in_array('openid', $scopes, true))
                        ->thenInvalid('The scopes of an sso.oidc provider must include openid.')
                    ->end()
                ->end()
                ->arrayNode('claims')
                    ->info('The ID token claims that hold the account\'s stable subject, its email address and whether that address is verified.')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->scalarNode('subject')->cannotBeEmpty()->defaultValue(OidcProvider::DEFAULT_CLAIMS['subject'])->end()
                        ->scalarNode('email')->cannotBeEmpty()->defaultValue(OidcProvider::DEFAULT_CLAIMS['email'])->end()
                        ->scalarNode('email_verified')->cannotBeEmpty()->defaultValue(OidcProvider::DEFAULT_CLAIMS['email_verified'])->end()
                    ->end()
                ->end()
                ->arrayNode('allowed_domains')
                    ->info('Email domains whose users may link this provider on their first sign-in with it, when the provider vouches for the address and it is the verified email address of a user who reaches no admin role. Empty links nobody automatically.')
                    ->performNoDeepMerging()
                    ->scalarPrototype()->end()
                    ->defaultValue([])
                ->end()
                ->booleanNode('auto_link')
                    ->info('Whether a first sign-in may link an account by its email address at all. False leaves linking to the user while signed in.')
                    ->defaultTrue()
                ->end()
                ->booleanNode('trust_email_without_verified_claim')
                    ->info('Treat the email address as verified when the ID token has no `email_verified` claim, for a provider whose administrators control every address it issues. An explicit `email_verified: false` is never trusted.')
                    ->defaultFalse()
                ->end()
            ->end();
    }

    /**
     * @param array<string, mixed> $sso
     */
    public static function isSsoEnabled(array $sso): bool
    {
        return array_any(array_keys(SsoProviders::PRESETS), static fn (string $preset): bool => true === ($sso[$preset]['enabled'] ?? false))
            || array_any($sso['oidc'] ?? [], static fn (mixed $provider): bool => \is_array($provider) && true === ($provider['enabled'] ?? false));
    }

    private function addTwoFactorNode(ArrayNodeDefinition $rootNode): void
    {
        $rootNode
            ->children()
                ->arrayNode('two_factor')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->arrayNode('required_roles')
                            ->info('Users who reach any of these roles must set up two-factor sign-in: their password alone signs them in only to set it up. By default every editor, CMS admin, user admin, admin and super admin. Empty requires it of nobody.')
                            ->scalarPrototype()->end()
                            ->defaultValue(TwoFactorPolicy::DEFAULT_REQUIRED_ROLES)
                        ->end()
                        ->booleanNode('enforce_required_roles')
                            ->info('Whether `required_roles` applies. False requires two-factor sign-in of nobody, whatever `required_roles` says; read at run time, so an environment variable can switch it, such as for a demo site.')
                            ->defaultTrue()
                        ->end()
                        ->append(
                            (new EnvAwareScalarNodeDefinition('setup_skip_days'))
                                ->info(\sprintf('How many days a user in `required_roles` who has not set up two-factor sign-in may skip setting it up for. 0 allows no skip; null means a skip never ends. The `%s` site setting (whole days from 0 to %d, or "%s") replaces it.', TwoFactorSetupSkip::SITE_CONFIG_KEY, TwoFactorSetupSkip::MAX_SITE_CONFIG_DAYS, TwoFactorSetupSkip::SITE_CONFIG_NEVER))
                                ->defaultValue(TwoFactorSetupSkip::DEFAULT_DAYS)
                                ->validate()
                                    ->ifTrue(static fn (mixed $value): bool => null !== $value && (!\is_int($value) || $value < 0))
                                    ->thenInvalid('The value must be a whole number of days from 0, or null for a skip that never ends; got %s.')
                                ->end()
                        )
                        ->booleanNode('enforce_setup_deadline')
                            ->info('Whether skipping setting up two-factor sign-in ends for good. True keeps the date of the first skip while two-factor sign-in stays off, and once that skip ends no further skip is allowed, so the user must set it up; false lets a user skip again whenever a skip ends. Read at run time, so an environment variable can switch it.')
                            ->defaultFalse()
                        ->end()
                        ->arrayNode('trusted_device')
                            ->info('Lets a user skip the second factor on a browser they choose to trust, until the lifetime ends or their password or two-factor settings change.')
                            ->canBeDisabled()
                            ->children()
                                ->integerNode('lifetime_days')->min(1)->max(365)->defaultValue(30)->end()
                                ->booleanNode('required_roles')
                                    ->info('Whether users in `required_roles` may trust a browser too. Off by default.')
                                    ->defaultFalse()
                                ->end()
                            ->end()
                        ->end()
                        ->arrayNode('passkeys')
                            ->info('Passkeys as a second factor. Each defaults from `user.email_links.default_origin`; with neither set nor a default origin, passkeys are off.')
                            ->addDefaultsIfNotSet()
                            ->children()
                                ->scalarNode('rp_id')
                                    ->info('The relying party id: the front end\'s registrable domain, such as example.com. Null uses the host of `user.email_links.default_origin`.')
                                    ->defaultNull()
                                ->end()
                                ->arrayNode('allowed_origins')
                                    ->info('The origins a passkey ceremony may come from, such as https://www.example.com; never the API host unless the front end is served from it. Empty uses `user.email_links.default_origin`.')
                                    ->scalarPrototype()->end()
                                    ->defaultValue([])
                                ->end()
                            ->end()
                        ->end()
                    ->end()
                ->end()
            ->end();
    }

    private function addMcpNode(ArrayNodeDefinition $rootNode, bool $areValuesResolved = true): void
    {
        $rootNode
            ->children()
                ->arrayNode('mcp')
                    ->info('Experimental. MCP tools that let an admin\'s assistant read the site and prepare content as drafts, with that admin\'s permissions. Needs symfony/mcp-bundle, mcp/sdk, symfony/html-sanitizer, symfony/object-mapper and a PSR-17 implementation. Fixed when the container is compiled: `enabled` must be a literal boolean, never an environment variable.')
                    ->canBeEnabled()
                    ->beforeNormalization()
                        ->ifTrue(static fn (mixed $value): bool => \is_string($value) || (\is_array($value) && \is_string($value['enabled'] ?? null)))
                        ->then(static fn (): never => throw new InvalidConfigurationException('mcp.enabled is fixed when the container is compiled, so it must be a literal boolean, not an environment variable.'))
                    ->end()
                    ->validate()
                        ->ifTrue(static fn (array $mcp): bool => $mcp['enabled'] && $mcp['sign_in']['enabled'] && null === $mcp['api_origin'])
                        ->thenInvalid('mcp.sign_in needs mcp.api_origin, the public origin of this API.')
                    ->end()
                    ->children()
                        ->scalarNode('api_origin')
                            ->info('The public origin of this API, such as https://www.example.com. Assistants are sent to it, so it never comes from a request. Its host is also allowed by the `cwa` MCP server\'s DNS rebinding protection, besides any `mcp.servers.cwa.http.allowed_hosts`.')
                            ->defaultNull()
                        ->end()
                        ->scalarNode('front_end_origin')
                            ->info('The origin of the front end, whose connect page approves an assistant. Null uses `user.email_links.default_origin`.')
                            ->defaultNull()
                        ->end()
                        ->arrayNode('image_hosts')
                            ->info('More hosts, such as a CDN or storage bucket, whose images a tool may put in HTML. Relative images, `api_origin` and the front end origin are always allowed; any other image is removed.')
                            ->scalarPrototype()
                                ->validate()
                                    ->ifTrue(static fn (mixed $host): bool => $areValuesResolved && (!\is_string($host) || 1 === preg_match('~[/\\\\@?#*\s]~', $host) || null === RichTextCleaner::normaliseHost($host)))
                                    ->thenInvalid('%s is not a host such as cdn.example.com.')
                                ->end()
                            ->end()
                            ->defaultValue([])
                        ->end()
                        ->arrayNode('sign_in')
                            ->info('Lets an assistant connect with OAuth, each admin approving their own. Needs league/oauth2-server, symfony/http-client, a firewall for the MCP endpoint and a migration. Once enabled the endpoint accepts nothing else. Sign-in requests are limited per network only, by the address `client_address_resolver` gives.')
                            ->canBeEnabled()
                            ->beforeNormalization()
                                ->ifTrue(static fn (mixed $value): bool => \is_string($value) || (\is_array($value) && \is_string($value['enabled'] ?? null)))
                                ->then(self::refuseEnvironmentVariable('mcp.sign_in.enabled'))
                            ->end()
                            ->beforeNormalization()
                                ->ifTrue(static fn (mixed $value): bool => \is_array($value) && \is_string($value['live_changes'] ?? null))
                                ->then(self::refuseEnvironmentVariable('mcp.sign_in.live_changes'))
                            ->end()
                            ->children()
                                ->booleanNode('live_changes')
                                    ->info('Lets an admin who can publish allow one of their assistants to publish, schedule, make pages live and change live pages, after entering their password. Never deletes. Off by default; a literal boolean.')
                                    ->defaultFalse()
                                ->end()
                                ->scalarNode('connect_path')
                                    ->info('The path of the front end page that asks the admin to approve an assistant.')
                                    ->cannotBeEmpty()
                                    ->defaultValue('/_cwa/connect')
                                ->end()
                                ->arrayNode('built_in_hosts')
                                    ->info('The hosts an approved assistant may be sent back to without the admin adding them.')
                                    ->scalarPrototype()
                                        ->validate()
                                            ->ifTrue(static fn (mixed $host): bool => $areValuesResolved && (!\is_string($host) || AssistantHost::normalise($host) !== $host))
                                            ->thenInvalid('%s is not a host such as assistant.example.')
                                        ->end()
                                    ->end()
                                    ->defaultValue(['claude.ai', 'claude.com', 'chatgpt.com'])
                                ->end()
                            ->end()
                        ->end()
                    ->end()
                ->end()
            ->end();
    }

    private function addRouteSecurityNode(ArrayNodeDefinition $rootNode): void
    {
        $rootNode
            ->children()
                ->arrayNode('route_security')
                    ->arrayPrototype()
                        ->children()
                            ->scalarNode('route')->end()
                            ->scalarNode('security')->end()
                        ->end()
                    ->end()
                ->end()
            ->end();
    }

    private function addRoutableSecurityNode(ArrayNodeDefinition $rootNode): void
    {
        $rootNode
            ->children()
                ->scalarNode('routable_security')
                    ->info('The expression granting read access to a page or page data that no live route reaches. Null makes every such page public. Unset, it is the draft permission.')
                ->end()
            ->end();
    }

    private function addRefreshTokenNode(ArrayNodeDefinition $rootNode): void
    {
        $rootNode
            ->children()
                ->arrayNode('refresh_token')
                    ->isRequired()
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->scalarNode('handler_id')->cannotBeEmpty()->isRequired()->beforeNormalization()->ifTrue(EnvPlaceholder::isIn(...))->then(self::refuseEnvironmentVariable('refresh_token.handler_id'))->end()->end()
                        ->arrayNode('options')
                            ->useAttributeAsKey('key')
                            ->prototype('variable')->end()
                        ->end()
                        ->scalarNode('cookie_name')->cannotBeEmpty()->isRequired()->beforeNormalization()->ifTrue(EnvPlaceholder::isIn(...))->then(self::refuseEnvironmentVariable('refresh_token.cookie_name'))->end()->end()
                        ->integerNode('ttl')->info('Seconds a refresh token and the Mercure subscriber cookie last.')->isRequired()->min(1)->end()
                        ->scalarNode('database_user_provider')->cannotBeEmpty()->isRequired()->beforeNormalization()->ifTrue(EnvPlaceholder::isIn(...))->then(self::refuseEnvironmentVariable('refresh_token.database_user_provider'))->end()->end()
                    ->end()
                    ->validate()
                        ->ifTrue(static fn (array $v): bool => self::DOCTRINE_REFRESH_TOKEN_STORAGE === $v['handler_id'] && empty($v['options']['class']))
                        ->thenInvalid('"cwa_api.refresh_token.options.class" must name your RefreshToken entity when using the doctrine storage handler.')
                    ->end()
                ->end()
            ->end();
    }

    private function addPublishableNode(ArrayNodeDefinition $rootNode): void
    {
        $rootNode
            ->children()
                ->arrayNode('publishable')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->scalarNode('permission')
                            ->info('The default of publish_permission.')
                            ->cannotBeEmpty()
                            ->defaultValue(AdminRoles::CMS_ADMIN_SECURITY)
                        ->end()
                        ->scalarNode('draft_permission')
                            ->info('The expression granting reading and editing drafts of publishable components, adding a new draft component to a group and creating an empty group. The publish permission also grants it.')
                            ->cannotBeEmpty()
                            ->defaultValue(AdminRoles::CMS_EDITOR_SECURITY)
                        ->end()
                        ->scalarNode('publish_permission')
                            ->info('The expression granting publishing and every other CWA content write: anything visitors would see at once. Defaults to permission.')
                            ->defaultNull()
                            ->validate()->ifTrue(static fn (mixed $v): bool => '' === $v)->thenInvalid('The publish permission cannot be empty.')->end()
                        ->end()
                    ->end()
                ->end()
            ->end();
    }

    private function addEnabledComponentsNode(ArrayNodeDefinition $rootNode): void
    {
        $rootNode
            ->children()
                ->arrayNode('enabled_components')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->booleanNode('form')->defaultValue(true)->beforeNormalization()->ifTrue(EnvPlaceholder::isIn(...))->then(self::refuseEnvironmentVariable('enabled_components.form'))->end()->end()
                        ->booleanNode('collection')->defaultValue(true)->beforeNormalization()->ifTrue(EnvPlaceholder::isIn(...))->then(self::refuseEnvironmentVariable('enabled_components.collection'))->end()->end()
                    ->end()
                ->end()
            ->end();
    }

    private function addUserNode(ArrayNodeDefinition $rootNode): void
    {
        $rootNode
            ->children()
                ->arrayNode('user')
                    ->isRequired()
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->scalarNode('class_name')
                            ->cannotBeEmpty()
                            ->isRequired()
                        ->end()
                        ->arrayNode('password_policy')
                            ->addDefaultsIfNotSet()
                            ->children()
                                ->integerNode('min_length')
                                    ->info(\sprintf('The fewest characters a new password may have, from %d to %d; %d by default, the NIST SP 800-63B-4 minimum for a password that is the only factor. Only a password being set is checked, so a stored shorter password still signs in.', PasswordPolicy::LOWEST_MIN_LENGTH, PasswordPolicy::MAX_LENGTH, PasswordPolicy::DEFAULT_MIN_LENGTH))
                                    ->min(PasswordPolicy::LOWEST_MIN_LENGTH)
                                    ->max(PasswordPolicy::MAX_LENGTH)
                                    ->defaultValue(PasswordPolicy::DEFAULT_MIN_LENGTH)
                                ->end()
                                ->booleanNode('not_compromised')
                                    ->info('Refuse a new password found in a data breach (Have I Been Pwned). Only the first five characters of its SHA-1 hash leave the server; an unreachable service lets the password through.')
                                    ->defaultTrue()
                                ->end()
                            ->end()
                        ->end()
                        ->arrayNode('login_throttling')
                            ->info('Refuse a password sign-in after too many wrong passwords for one user from one network, or from one network for any username, in 15 minutes, counted in the database.')
                            ->addDefaultsIfNotSet()
                            ->children()
                                ->booleanNode('enabled')->defaultTrue()->end()
                                ->integerNode('user_limit')
                                    ->info('Wrong passwords allowed for one user from one network in 15 minutes.')
                                    ->min(1)
                                    ->defaultValue(LoginThrottleListener::USER_LIMIT)
                                ->end()
                                ->integerNode('network_limit')
                                    ->info('Wrong passwords allowed from one network, for any username, in 15 minutes. Raise it for many users behind one address.')
                                    ->min(1)
                                    ->defaultValue(LoginThrottleListener::NETWORK_LIMIT)
                                ->end()
                            ->end()
                        ->end()
                        ->arrayNode('email_request_limit')
                            ->addDefaultsIfNotSet()
                            ->children()
                                ->integerNode('network_limit')
                                    ->info('Password reset and verification email requests allowed from one network in 15 minutes.')
                                    ->min(1)
                                    ->defaultValue(EmailRequestLimiter::LIMIT)
                                ->end()
                            ->end()
                        ->end()
                        ->arrayNode('self_delete')
                            ->info('Let a signed-in user delete their own account with POST /me/delete, confirmed with their password and second factor.')
                            ->addDefaultsIfNotSet()
                            ->children()
                                ->booleanNode('enabled')->defaultTrue()->end()
                            ->end()
                        ->end()
                        ->arrayNode('idle_timeout')
                            ->info('Refuse to refresh a session left idle for longer than its limit: the user\'s own idleTimeoutMinutes, else default_minutes for a user reaching any of roles.')
                            ->addDefaultsIfNotSet()
                            ->children()
                                ->append(
                                    (new EnvAwareScalarNodeDefinition('default_minutes'))
                                        ->info(\sprintf('Minutes from %d to %d, or null for no default limit.', IdleTimeout::MIN_MINUTES, IdleTimeout::MAX_MINUTES))
                                        ->defaultValue(IdleTimeout::DEFAULT_MINUTES)
                                        ->validate()
                                            ->ifTrue(static fn (mixed $value): bool => null !== $value && (!\is_int($value) || $value < IdleTimeout::MIN_MINUTES || $value > IdleTimeout::MAX_MINUTES))
                                            ->thenInvalid(\sprintf('The value must be an integer from %d to %d, or null for none; got %%s.', IdleTimeout::MIN_MINUTES, IdleTimeout::MAX_MINUTES))
                                        ->end()
                                )
                                ->arrayNode('roles')
                                    ->info('The default applies to a user reaching any of these roles, unless the idleTimeoutRoles site setting names others.')
                                    ->scalarPrototype()->end()
                                    ->defaultValue(IdleTimeout::DEFAULT_ROLES)
                                ->end()
                            ->end()
                        ->end()
                        ->append(
                            (new EnvAwareScalarNodeDefinition('session_max_age_days'))
                                ->info(\sprintf('End a session this many days after its sign-in, however active it is: from %d to %d, or null for no limit.', SessionMaxAge::MIN_DAYS, SessionMaxAge::MAX_DAYS))
                                ->defaultValue(SessionMaxAge::DEFAULT_DAYS)
                                ->validate()
                                    ->ifTrue(static fn (mixed $value): bool => null !== $value && (!\is_int($value) || $value < SessionMaxAge::MIN_DAYS || $value > SessionMaxAge::MAX_DAYS))
                                    ->thenInvalid(\sprintf('The value must be an integer from %d to %d, or null for none; got %%s.', SessionMaxAge::MIN_DAYS, SessionMaxAge::MAX_DAYS))
                                ->end()
                        )
                        ->arrayNode('email_verification')
                            ->canBeDisabled()
                            ->addDefaultsIfNotSet()
                            ->children()
                                ->arrayNode('email')
                                    ->addDefaultsIfNotSet()
                                    ->children()
                                        ->scalarNode('redirect_path_query')->defaultNull()->end()
                                        ->scalarNode('default_redirect_path')->defaultNull()->end()
                                        ->scalarNode('subject')->cannotBeEmpty()->defaultValue('Please verify your email')->end()
                                    ->end()
                                ->end()
                                ->booleanNode('default_value')->defaultFalse()->end()
                                ->booleanNode('verify_on_change')->defaultFalse()->end()
                                ->booleanNode('verify_on_register')->defaultFalse()->end()
                                ->booleanNode('deny_unverified_login')->defaultFalse()->end()
                                ->integerNode('repeat_ttl_seconds')->defaultValue(300)->end()
                            ->end()
                            ->validate()
                                ->ifTrue(static fn (array $v): bool => ($v['enabled'] ?? true)
                                    && ($v['verify_on_register'] || $v['verify_on_change'])
                                    && null === $v['email']['default_redirect_path']
                                    && null === $v['email']['redirect_path_query'])
                                ->thenInvalid('One of "cwa_api.user.email_verification.email.default_redirect_path" or "…email.redirect_path_query" must be set to send verification emails.')
                            ->end()
                        ->end()
                        ->arrayNode('new_email_confirmation')
                            ->addDefaultsIfNotSet()
                            ->children()
                                ->arrayNode('email')
                                    ->addDefaultsIfNotSet()
                                    ->children()
                                        ->scalarNode('redirect_path_query')->defaultNull()->end()
                                        ->scalarNode('default_redirect_path')->defaultNull()->end()
                                        ->scalarNode('subject')->cannotBeEmpty()->defaultValue('Please confirm your new email address')->end()
                                    ->end()
                                ->end()
                                ->integerNode('request_timeout_seconds')->defaultValue(86400)->end()
                                ->integerNode('repeat_ttl_seconds')->defaultValue(300)->end()
                            ->end()
                        ->end()
                        ->arrayNode('password_reset')
                            ->addDefaultsIfNotSet()
                            ->children()
                                ->arrayNode('email')
                                    ->addDefaultsIfNotSet()
                                    ->children()
                                        ->scalarNode('redirect_path_query')->defaultNull()->end()
                                        ->scalarNode('default_redirect_path')->defaultNull()->end()
                                        ->scalarNode('subject')->cannotBeEmpty()->defaultValue('Your password reset request')->end()
                                    ->end()
                                ->end()
                                ->integerNode('repeat_ttl_seconds')->defaultValue(86400)->end()
                                ->integerNode('request_timeout_seconds')->defaultValue(3600)->end()
                            ->end()
                        ->end()
                        ->arrayNode('email_links')
                            ->addDefaultsIfNotSet()
                            ->children()
                                ->arrayNode('allowed_origins')
                                    ->defaultValue([])
                                    ->scalarPrototype()
                                        ->validate()
                                            ->ifTrue(static fn (mixed $pattern): bool => !\is_string($pattern) || false === @preg_match(RefererUrlResolver::allowedOriginRegex($pattern), ''))
                                            ->thenInvalid('The allowed origin pattern %s for links in emails is not a valid regular expression.')
                                        ->end()
                                    ->end()
                                ->end()
                                ->scalarNode('default_origin')
                                    ->defaultNull()
                                    ->validate()
                                        ->ifTrue(static fn (mixed $origin): bool => !\in_array($origin, [null, ''], true) && (!\is_string($origin) || null === RefererUrlResolver::normaliseOrigin($origin)))
                                        ->thenInvalid('The default origin %s for links in emails must be a scheme and host with an optional port.')
                                    ->end()
                                ->end()
                            ->end()
                        ->end()
                        ->arrayNode('emails')
                            ->addDefaultsIfNotSet()
                            ->children()
                                ->arrayNode('welcome')
                                    ->canBeDisabled()
                                    ->addDefaultsIfNotSet()
                                    ->children()
                                        ->scalarNode('subject')->cannotBeEmpty()->defaultValue('Welcome to {{ website_name }}')->end()
                                    ->end()
                                ->end()
                                ->arrayNode('user_enabled')
                                    ->canBeDisabled()
                                    ->addDefaultsIfNotSet()
                                    ->children()
                                        ->scalarNode('subject')->cannotBeEmpty()->defaultValue('Your account has been enabled')->end()
                                        ->scalarNode('default_redirect_path')->cannotBeEmpty()->defaultValue('/login')->end()
                                    ->end()
                                ->end()
                                ->arrayNode('username_changed')
                                    ->canBeDisabled()
                                    ->addDefaultsIfNotSet()
                                    ->children()
                                        ->scalarNode('subject')->cannotBeEmpty()->defaultValue('Your username has been updated')->end()
                                    ->end()
                                ->end()
                                ->arrayNode('password_changed')
                                    ->canBeDisabled()
                                    ->addDefaultsIfNotSet()
                                    ->children()
                                        ->scalarNode('subject')->cannotBeEmpty()->defaultValue('Your password has been changed')->end()
                                    ->end()
                                ->end()
                                ->arrayNode('change_email_notice')
                                    ->canBeDisabled()
                                    ->addDefaultsIfNotSet()
                                    ->children()
                                        ->scalarNode('subject')->cannotBeEmpty()->defaultValue('Your email address is being changed')->end()
                                    ->end()
                                ->end()
                                ->arrayNode('two_factor_reset')
                                    ->canBeDisabled()
                                    ->addDefaultsIfNotSet()
                                    ->children()
                                        ->scalarNode('subject')->cannotBeEmpty()->defaultValue('Two-factor sign-in has been reset')->end()
                                    ->end()
                                ->end()
                                ->arrayNode('two_factor_blocked')
                                    ->canBeDisabled()
                                    ->addDefaultsIfNotSet()
                                    ->children()
                                        ->scalarNode('subject')->cannotBeEmpty()->defaultValue('Two-factor sign-in has been blocked')->end()
                                    ->end()
                                ->end()
                                ->arrayNode('sso_linked')
                                    ->canBeDisabled()
                                    ->addDefaultsIfNotSet()
                                    ->children()
                                        ->scalarNode('subject')->cannotBeEmpty()->defaultValue('An account was linked to your sign-in')->end()
                                    ->end()
                                ->end()
                                ->arrayNode('sso_unlinked')
                                    ->canBeDisabled()
                                    ->addDefaultsIfNotSet()
                                    ->children()
                                        ->scalarNode('subject')->cannotBeEmpty()->defaultValue('An account was removed from your sign-in')->end()
                                    ->end()
                                ->end()
                            ->end()
                        ->end()
                    ->end()
                ->end()
            ->end();
    }
}
