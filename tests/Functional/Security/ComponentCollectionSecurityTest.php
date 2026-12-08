<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Tests\Functional\Security;

use PHPUnit\Framework\Attributes\DataProvider;
use Silverback\ApiComponentsBundle\Entity\Component\Collection;
use Silverback\ApiComponentsBundle\Tests\Functional\FunctionalTestCase;
use Silverback\ApiComponentsBundle\Tests\Functional\TestBundle\Entity\DummyHtmlContent;
use Silverback\ApiComponentsBundle\Tests\Functional\Trait\ApiRequestTrait;
use Silverback\ApiComponentsBundle\Tests\Functional\Trait\AuthenticationTrait;
use Silverback\ApiComponentsBundle\Tests\Functional\Trait\JsonTrait;
use Silverback\ApiComponentsBundle\Tests\Functional\Trait\SiteTrait;

final class ComponentCollectionSecurityTest extends FunctionalTestCase
{
    use ApiRequestTrait;
    use AuthenticationTrait;
    use JsonTrait;
    use SiteTrait;

    #[DataProvider('componentCollections')]
    public function test_an_anonymous_caller_cannot_list_components(string $url): void
    {
        $client = static::createClient();
        self::persistAndFlush(self::htmlContent());

        self::requestJsonLd($client, 'GET', $url);

        self::assertResponseStatusCodeSame(401);
        self::assertStringNotContainsString('Listed component', (string) $client->getResponse()?->getContent(false));
    }

    #[DataProvider('componentCollections')]
    public function test_a_signed_in_user_without_the_publishable_permission_cannot_list_components(string $url): void
    {
        $client = static::createClient();
        self::loginAsUser($client);

        self::requestJsonLd($client, 'GET', $url);

        self::assertResponseStatusCodeSame(403);
    }

    public static function componentCollections(): iterable
    {
        yield 'an application component' => ['/component/dummy_html_contents'];
        yield 'a filtered page of an application component' => ['/component/dummy_html_contents?page=1'];
        yield 'forms' => ['/component/forms'];
        yield 'collection components' => ['/component/collections'];
    }

    public function test_an_editor_lists_components_and_no_shared_cache_keeps_the_response(): void
    {
        $client = static::createClient();
        self::persistAndFlush(self::htmlContent());
        self::loginWithRoles($client, ['ROLE_CMS_ADMIN']);

        self::requestJsonLd($client, 'GET', '/component/dummy_html_contents');

        self::assertResponseStatusCodeSame(200);
        self::assertJsonNodeSame('member[0].html', 'Listed component');
        $cacheControl = (string) $client->getResponse()?->getHeaders()['cache-control'][0];
        self::assertStringContainsString('private', $cacheControl);
        self::assertStringContainsString('no-store', $cacheControl);
        self::assertStringNotContainsString('public', $cacheControl);
    }

    public function test_a_collection_component_that_lists_components_is_refused_to_visitors_and_readable_by_an_editor(): void
    {
        $client = static::createClient();
        $collection = (new Collection())->setResourceIri('/component/dummy_html_contents');
        self::persistAndFlush(self::htmlContent(), $collection);

        self::requestJsonLd($client, 'GET', self::iriOf($collection));
        self::assertResponseStatusCodeSame(401);

        self::loginWithRoles($client, ['ROLE_CMS_ADMIN']);
        self::requestJsonLd($client, 'GET', self::iriOf($collection));
        self::assertResponseStatusCodeSame(200);
        self::assertJsonNodeSame('collection.member[0].html', 'Listed component');
        self::assertStringContainsString('no-store', (string) $client->getResponse()?->getHeaders()['cache-control'][0]);
    }

    private static function htmlContent(): DummyHtmlContent
    {
        $component = new DummyHtmlContent();
        $component->html = 'Listed component';

        return $component;
    }
}
