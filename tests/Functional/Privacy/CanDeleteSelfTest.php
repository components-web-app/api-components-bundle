<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Tests\Functional\Privacy;

use Silverback\ApiComponentsBundle\Tests\Functional\FunctionalTestCase;
use Silverback\ApiComponentsBundle\Tests\Functional\User\UserTrait;

final class CanDeleteSelfTest extends FunctionalTestCase
{
    use UserTrait;

    public function test_me_says_a_user_may_delete_their_own_account_by_default(): void
    {
        $client = static::createClient();
        self::loginAsUser($client);

        self::requestJsonLd($client, 'GET', '/me');

        self::assertResponseStatusCodeSame(200);
        self::assertJsonNodeSame('canDeleteSelf', true);
    }

    public function test_me_says_a_user_may_not_delete_their_own_account_when_self_deletion_is_off(): void
    {
        static::bootKernel(['bundleConfig' => ['user' => ['self_delete' => ['enabled' => false]]]]);
        $client = static::createClient();
        self::loginAsUser($client);

        self::requestJsonLd($client, 'GET', '/me');

        self::assertResponseStatusCodeSame(200);
        self::assertJsonNodeSame('canDeleteSelf', false);
    }

    public function test_a_user_reading_their_own_record_by_iri_is_told_whether_they_may_delete_it(): void
    {
        $client = static::createClient();
        $iri = self::iriOf(self::loginAsUser($client));

        self::requestJsonLd($client, 'GET', $iri);

        self::assertResponseStatusCodeSame(200);
        self::assertJsonNodeSame('canDeleteSelf', true);
    }

    public function test_another_users_record_and_the_users_collection_never_carry_it(): void
    {
        $client = static::createClient();
        self::loginAsSuperAdmin($client);
        $other = self::createUserWithRole('other_user', self::generatedSecret(), 'ROLE_USER', 'other@example.com');

        self::requestJsonLd($client, 'GET', self::iriOf($other));
        self::assertResponseStatusCodeSame(200);
        self::assertJsonNodeNotExists('canDeleteSelf');

        $members = self::requestJsonLd($client, 'GET', '/users')->toArray()['member'];
        self::assertResponseStatusCodeSame(200);
        foreach ($members as $member) {
            self::assertArrayNotHasKey('canDeleteSelf', $member);
        }
    }
}
