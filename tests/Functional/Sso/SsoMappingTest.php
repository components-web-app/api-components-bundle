<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Tests\Functional\Sso;

use Silverback\ApiComponentsBundle\Action\Sso\SsoRouteLoader;
use Silverback\ApiComponentsBundle\Entity\Sso\SsoAuthorizationRequest;
use Silverback\ApiComponentsBundle\Entity\Sso\SsoIdentity;
use Silverback\ApiComponentsBundle\Tests\Functional\FunctionalTestCase;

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
