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

use PHPUnit\Framework\Attributes\DataProvider;
use Silverback\ApiComponentsBundle\Mercure\MercureAuthorization;
use Silverback\ApiComponentsBundle\Tests\Functional\FunctionalTestCase;
use Silverback\ApiComponentsBundle\Tests\Functional\TestBundle\Stub\HubStub;
use Silverback\ApiComponentsBundle\Tests\Functional\Trait\ApiRequestTrait;
use Silverback\ApiComponentsBundle\Tests\Functional\Trait\AuthenticationTrait;
use Silverback\ApiComponentsBundle\Tests\Functional\Trait\CookieTrait;
use Silverback\ApiComponentsBundle\Tests\Functional\Trait\MercureTrait;
use Silverback\ApiComponentsBundle\Tests\Functional\Trait\SiteTrait;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;

final class MercureRouteGrantTest extends FunctionalTestCase
{
    use ApiRequestTrait;
    use AuthenticationTrait;
    use CookieTrait;
    use MercureTrait;
    use SiteTrait;

    #[DataProvider('routes')]
    public function test_the_private_update_of_a_route_is_published_on_a_topic_holding_its_path(string $routePrefix, string $path): void
    {
        static::bootKernel(['routePrefix' => $routePrefix]);
        $client = static::createClient();
        self::loginAsAdmin($client);
        $routeIri = self::iriOf(self::createRouteWithPage($path));
        HubStub::clearPublished();

        self::requestJsonLd($client, 'PATCH', $routeIri, '{"liveAt": "2999-01-01T00:00:00+00:00"}');

        self::assertResponseStatusCodeSame(200);
        self::assertSame(['http://example.com' . $routePrefix . '/_/routes/' . $path . '?draft=1'], self::mercureUpdateFor($routeIri, true)->getTopics());
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function routes(): iterable
    {
        foreach (['' => 'with no import prefix', '/_api' => 'under /_api'] as $routePrefix => $description) {
            yield 'the home page ' . $description => [$routePrefix, '/'];
            yield 'a top level route ' . $description => [$routePrefix, '/blog'];
            yield 'a nested route ' . $description => [$routePrefix, '/blog/article'];
            yield 'a route ending in /children ' . $description => [$routePrefix, '/blog/children'];
            yield 'a route ending in /redirects ' . $description => [$routePrefix, '/blog/redirects'];
        }
    }

    public function test_a_cms_admins_cookie_grants_the_draft_topic_of_every_route_path(): void
    {
        $client = static::createClient();
        self::createUser(['ROLE_CMS_ADMIN']);

        self::requestJsonLd($client, 'POST', '/login', ['username' => 'new_user', 'password' => 'password']);

        self::assertMercureCookieGrantsTopic('http://example.com/_/routes//?draft=1');
        self::assertMercureCookieGrantsTopic('http://example.com/_/routes//blog?draft=1');
        self::assertMercureCookieGrantsTopic('http://example.com/_/routes//blog/article?draft=1');
    }

    public function test_a_signed_in_user_who_is_not_an_admin_is_granted_no_draft_topic_and_no_route_path(): void
    {
        $client = static::createClient();
        self::createUser(['ROLE_USER']);

        self::requestJsonLd($client, 'POST', '/login', ['username' => 'new_user', 'password' => 'password']);

        self::assertFalse(self::mercureCookieGrantsDrafts());
        self::assertMercureCookieDoesNotGrantTopic('http://example.com/_/routes//blog');
        self::assertMercureCookieDoesNotGrantTopic('http://example.com/_/routes//blog?draft=1');
    }

    public function test_the_route_path_grant_includes_the_import_prefix(): void
    {
        static::bootKernel(['routePrefix' => '/_api']);
        $user = self::createUser(['ROLE_CMS_ADMIN']);
        self::getContainer()->get('security.token_storage')->setToken(new UsernamePasswordToken($user, 'main', $user->getRoles()));

        $topics = self::getContainer()->get(MercureAuthorization::class)->getSubscribeTopics();

        self::assertCount(1, preg_grep('{^https?://[^/]+/_api/_/routes//\\*\\\\\\?draft=1$}', $topics), implode(', ', $topics));
    }
}
