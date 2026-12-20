<?php

/*
 * This file is part of the CWA API Bundle
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Cwa\ApiBundle\Tests\Functional\Security;

use Cwa\ApiBundle\Security\Http\CrossSiteGuard;
use Cwa\ApiBundle\Tests\Functional\FunctionalTestCase;
use Symfony\Component\Routing\RouterInterface;

final class CrossSiteRoutesTest extends FunctionalTestCase
{
    public function test_every_two_factor_post_and_every_account_action_with_a_body_requires_json_from_another_site(): void
    {
        static::bootKernel();
        $routes = static::getContainer()->get(RouterInterface::class)->getRouteCollection();

        $jsonOnly = [];
        foreach ($routes->all() as $name => $route) {
            if (CrossSiteGuard::JSON_ONLY === $route->getDefault(CrossSiteGuard::ROUTE_ATTRIBUTE)) {
                $jsonOnly[] = $name;
                self::assertSame(['POST'], $route->getMethods(), $name);
            }
        }
        sort($jsonOnly);

        self::assertSame([
            'api_components_audit_log_export',
            'api_components_delete_self',
            'api_components_personal_data_export',
            'api_components_sign_out_everywhere',
            'api_components_two_factor_disable',
            'api_components_two_factor_passkey_creation_options',
            'api_components_two_factor_passkey_delete',
            'api_components_two_factor_passkey_options',
            'api_components_two_factor_passkeys',
            'api_components_two_factor_recovery_codes',
            'api_components_two_factor_reset',
            'api_components_two_factor_skip',
            'api_components_two_factor_totp',
            'api_components_two_factor_totp_confirm',
            'api_components_two_factor_verify',
            'api_components_user_forget',
            'api_components_user_personal_data_export',
            'api_components_user_sign_out_everywhere',
        ], $jsonOnly);
    }
}
