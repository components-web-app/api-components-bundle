<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Tests\Functional\Mercure;

use Silverback\ApiComponentsBundle\Tests\Functional\FunctionalTestCase;
use Silverback\ApiComponentsBundle\Tests\Functional\TestBundle\Stub\HubStub;
use Silverback\ApiComponentsBundle\Tests\Functional\Trait\ApiRequestTrait;
use Silverback\ApiComponentsBundle\Tests\Functional\Trait\AuthenticationTrait;
use Silverback\ApiComponentsBundle\Tests\Functional\Trait\MercureTrait;
use Silverback\ApiComponentsBundle\Tests\Functional\Trait\PublishableTrait;
use Symfony\Component\HttpFoundation\Request;

final class ForwardedPrefixTest extends FunctionalTestCase
{
    use ApiRequestTrait;
    use AuthenticationTrait;
    use MercureTrait;
    use PublishableTrait;

    private array $trustedProxies;
    private int $trustedHeaderSet;

    protected function setUp(): void
    {
        parent::setUp();
        $this->trustedProxies = Request::getTrustedProxies();
        $this->trustedHeaderSet = Request::getTrustedHeaderSet();
        Request::setTrustedProxies(['127.0.0.1'], Request::HEADER_X_FORWARDED_TRAEFIK);
    }

    protected function tearDown(): void
    {
        Request::setTrustedProxies($this->trustedProxies, $this->trustedHeaderSet);
        parent::tearDown();
    }

    public function test_a_write_behind_a_proxy_that_strips_a_prefix_publishes_the_public_update(): void
    {
        $client = static::createClient();
        self::loginAsAdmin($client);
        $iri = self::iriOf(self::createPublishable(new \DateTimeImmutable('-1 day')));
        HubStub::clearPublished();

        self::requestJsonLd($client, 'PATCH', $iri . '?published=true', ['reference' => 'updated'], ['X-Forwarded-Prefix' => '/shop']);

        self::assertResponseStatusCodeSame(200);
        $update = self::mercureUpdateFor('/shop' . $iri, false);
        self::assertSame('updated', self::mercureUpdateData($update)['reference']);
        self::assertSame(['http://example.com/shop' . $iri], $update->getTopics());
    }

    public function test_a_refused_if_match_behind_a_proxy_that_strips_a_prefix_returns_the_current_resource(): void
    {
        $client = static::createClient();
        self::loginAsAdmin($client);
        $iri = self::iriOf(self::createPublishable(new \DateTimeImmutable('-1 day')));

        $response = self::requestJsonLd($client, 'PATCH', $iri . '?published=true', ['reference' => 'mine'], ['If-Match' => '"9"', 'X-Forwarded-Prefix' => '/shop']);

        self::assertResponseStatusCodeSame(412);
        self::assertSame('/shop' . $iri, $response->toArray(false)['@id']);
    }
}
