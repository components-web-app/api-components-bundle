<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Tests\Functional\Publishable;

use ApiPlatform\Test\Client;
use PHPUnit\Framework\Attributes\DataProvider;
use Silverback\ApiComponentsBundle\Helper\Publishable\DraftWriteGuard;
use Silverback\ApiComponentsBundle\Tests\Functional\FunctionalTestCase;
use Silverback\ApiComponentsBundle\Tests\Functional\TestBundle\Entity\DummyPublishableComponent;
use Silverback\ApiComponentsBundle\Tests\Functional\Trait\ApiRequestTrait;
use Silverback\ApiComponentsBundle\Tests\Functional\Trait\AuthenticationTrait;
use Silverback\ApiComponentsBundle\Tests\Functional\Trait\JsonTrait;
use Silverback\ApiComponentsBundle\Tests\Functional\Trait\ResourceTrait;
use Silverback\ApiComponentsBundle\Tests\Functional\Trait\SiteTrait;

final class InvalidPublicationDateTest extends FunctionalTestCase
{
    use ApiRequestTrait;
    use AuthenticationTrait;
    use JsonTrait;
    use ResourceTrait;
    use SiteTrait;

    /**
     * @return iterable<string, array{?string, string}>
     */
    public static function invalidDates(): iterable
    {
        foreach (['a published component' => '-1 day', 'a scheduled component' => '+1 year', 'a draft' => null] as $state => $publishedAt) {
            yield 'a word for ' . $state => [$publishedAt, '"banana"'];
            yield 'a list for ' . $state => [$publishedAt, '["2020-01-01"]'];
            yield 'a number for ' . $state => [$publishedAt, '1'];
        }
    }

    #[DataProvider('invalidDates')]
    public function test_an_admin_sending_an_invalid_publication_date_is_refused_as_any_invalid_date_is(?string $publishedAt, string $sent): void
    {
        $client = static::createClient();
        self::loginAsAdmin($client);
        [$status, $detail] = self::invalidRouteLiveAtResponse($client, $sent);
        $iri = self::componentIri($publishedAt);

        self::requestJsonLd($client, 'PATCH', $iri, '{"publishedAt": ' . $sent . '}');

        self::assertResponseStatusCodeSame($status);
        self::assertSame($detail, self::jsonNode('detail'));
        self::assertCount(1, static::getEntityManager()->getRepository(DummyPublishableComponent::class)->findAll());
    }

    #[DataProvider('invalidDates')]
    public function test_an_editor_sending_an_invalid_publication_date_is_refused_as_any_change_of_it_is(?string $publishedAt, string $sent): void
    {
        $client = static::createClient();
        self::loginWithRoles($client, ['ROLE_CMS_EDITOR'], 'editor', 'editor@example.com');
        $iri = self::componentIri($publishedAt);

        self::requestJsonLd($client, 'PATCH', $iri, '{"publishedAt": ' . $sent . '}');

        self::assertResponseStatusCodeSame(403);
        self::assertJsonContains(['detail' => DraftWriteGuard::PUBLICATION_DATE, 'reason' => 'publish_permission_publish']);
    }

    public function test_publishing_now_still_publishes(): void
    {
        $client = static::createClient();
        self::loginAsAdmin($client);
        $iri = self::componentIri(null);

        self::requestJsonLd($client, 'PATCH', $iri, '{"publishedAt": "now"}');

        self::assertResponseStatusCodeSame(200);
        self::assertTrue(self::jsonNode('_metadata.publishable.published'));
    }

    /**
     * @return array{int, string}
     */
    private static function invalidRouteLiveAtResponse(Client $client, string $sent): array
    {
        $route = self::iriOf(self::createRouteWithPage('/reference'));
        $response = self::requestJsonLd($client, 'PATCH', $route, '{"liveAt": ' . $sent . '}');

        return [$response->getStatusCode(), $response->toArray(false)['detail']];
    }

    private static function componentIri(?string $publishedAt): string
    {
        $component = new DummyPublishableComponent();
        $component->setPublishedAt(null === $publishedAt ? null : new \DateTime($publishedAt));
        self::persistAndFlush($component);

        return self::iriOf($component);
    }
}
