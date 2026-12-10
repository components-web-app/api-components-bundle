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
use Silverback\ApiComponentsBundle\Tests\Functional\Trait\ApiRequestTrait;
use Silverback\ApiComponentsBundle\Tests\Functional\Trait\AuthenticationTrait;
use Silverback\ApiComponentsBundle\Tests\Functional\Trait\CookieTrait;

final class SecureSubscriptionsTest extends FunctionalTestCase
{
    use ApiRequestTrait;
    use AuthenticationTrait;
    use CookieTrait;

    private const string OBJECT_SECURED_TOPIC = 'http://example.com/dummy_object_secured_mercure_resources/1';
    private const string BROKEN_SECURITY_TOPIC = 'http://example.com/dummy_broken_security_mercure_resources/1';

    public function test_a_topic_whose_security_no_object_could_grant_the_user_is_not_granted(): void
    {
        self::signInWithRoles(['ROLE_USER']);

        self::assertMercureCookieDoesNotGrantTopic(self::OBJECT_SECURED_TOPIC);
    }

    public function test_a_topic_whose_security_depends_on_the_object_is_left_to_the_grant_the_resource_names(): void
    {
        self::signInWithRoles(['ROLE_ADMIN']);

        self::assertMercureCookieGrantsTopic(self::OBJECT_SECURED_TOPIC);
    }

    public function test_a_topic_whose_security_throws_while_it_is_evaluated_is_not_granted(): void
    {
        self::signInWithRoles(['ROLE_USER']);

        self::assertMercureCookieDoesNotGrantTopic(self::BROKEN_SECURITY_TOPIC);
    }

    public function test_a_topic_whose_security_grants_before_the_part_that_throws_is_granted(): void
    {
        self::signInWithRoles(['ROLE_ADMIN']);

        self::assertMercureCookieGrantsTopic(self::BROKEN_SECURITY_TOPIC);
    }

    /**
     * @param list<string> $roles
     */
    private static function signInWithRoles(array $roles): void
    {
        $client = static::createClient();
        self::createUser($roles);

        self::requestJsonLd($client, 'POST', '/login', ['username' => 'new_user', 'password' => 'password']);

        self::assertResponseStatusCodeSame(204);
    }
}
