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

use PHPUnit\Framework\TestCase;
use Symfony\Component\Config\FileLocator;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Loader\PhpFileLoader;

/**
 * @author Daniel West <daniel@silverback.is>
 */
class ServicesResetterTest extends TestCase
{
    private const MUST_BE_RESETTABLE = [
        'services.php' => [
            'cwa_api.data_collector.data',
            'cwa_api.security.jwt_event_listener',
            'cwa_api.event_listener.console.console_output',
            'cwa_api.event_listener.console.fixture_load',
            'cwa_api.fixture.cwa_fixture_builder',
            'cwa_api.fixture.asset_loader',
            'cwa_api.doctrine.event_listener.uploadable_file_deletion',
            'cwa_api.helper.uploadable.cache_control',
            'cwa_api.helper.uploadable.file_manager',
            'cwa_api.helper.page.template_page_data_counter',
            'cwa_api.helper.route.live_resolver',
            'cwa_api.http_cache.response_expiry',
        ],
        'services_change_history.php' => ['cwa_api.change_history.recorder', 'cwa_api.change_history.requested_deletions'],
        'services_doctrine_orm_mercure_publisher.php' => ['cwa_api.mercure.resource_publisher'],
        'services_doctrine_orm_http_cache_purger.php' => ['cwa_api.http_cache.purger', 'cwa_api.http_cache.public_content_purger'],
        'services_audit_log.php' => ['cwa_api.audit_log.account_listener', 'cwa_api.audit_log.dispatcher'],
        'services_two_factor.php' => ['cwa_api.two_factor.proof', 'cwa_api.two_factor.methods', 'cwa_api.two_factor.setup_skip'],
        'services_sso.php' => ['cwa_api.sso.user_providers'],
        'services_sessions.php' => ['cwa_api.session.idle_timeout_site_setting', 'cwa_api.session.current_session_end', 'cwa_api.privacy.deletion_listener'],
    ];

    public function test_bundle_services_holding_request_state_are_tagged_kernel_reset(): void
    {
        $container = new ContainerBuilder();
        $loader = new PhpFileLoader($container, new FileLocator(__DIR__ . '/../../src/Resources/config'));

        foreach (self::MUST_BE_RESETTABLE as $file => $serviceIds) {
            $loader->load($file);

            foreach ($serviceIds as $serviceId) {
                self::assertTrue(
                    $container->hasDefinition($serviceId),
                    \sprintf('"%s" is not defined in %s — has it been renamed?', $serviceId, $file)
                );
                self::assertTrue(
                    $container->getDefinition($serviceId)->hasTag('kernel.reset'),
                    \sprintf('"%s" holds per-request state but is not tagged kernel.reset, so it would carry that state into the next request in worker mode.', $serviceId)
                );
            }
        }
    }
}
