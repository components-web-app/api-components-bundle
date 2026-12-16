<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Cwa\ApiBundle\Tests\Functional\Sso;

use Cwa\ApiBundle\Action\Sso\SsoRouteLoader;
use Cwa\ApiBundle\Entity\Sso\SsoAuthorizationRequest;
use Cwa\ApiBundle\Entity\Sso\SsoIdentity;
use Cwa\ApiBundle\Tests\Functional\FunctionalTestCase;

final class SsoMappingTest extends FunctionalTestCase
{
    public function test_the_sso_entities_are_in_the_schema_with_every_provider_off(): void
    {
        static::bootKernel(['bundleConfig' => ['sso' => ['google' => ['enabled' => false], 'microsoft' => ['enabled' => false], 'github' => ['enabled' => false], 'oidc' => ['acme' => ['enabled' => false]]]]]);
        $manager = static::getEntityManager();

        self::assertFalse(static::getContainer()->getParameter(SsoRouteLoader::ENABLED_PARAMETER));
        $mapped = array_map(static fn ($metadata): string => $metadata->getName(), $manager->getMetadataFactory()->getAllMetadata());
        self::assertContains(SsoIdentity::class, $mapped);
        self::assertContains(SsoAuthorizationRequest::class, $mapped);
        $tables = array_map(static fn ($metadata): string => $metadata->getTableName(), $manager->getMetadataFactory()->getAllMetadata());
        self::assertContains('_acb_sso_identity', $tables);
        self::assertContains('_acb_sso_authorization_request', $tables);
    }
}
