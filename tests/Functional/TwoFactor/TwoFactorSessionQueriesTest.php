<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Tests\Functional\TwoFactor;

use Silverback\ApiComponentsBundle\Security\Http\ProblemResponses;
use Silverback\ApiComponentsBundle\Tests\Functional\FunctionalTestCase;
use Silverback\ApiComponentsBundle\Tests\Functional\TestBundle\Doctrine\QueryCountingMiddleware;
use Silverback\ApiComponentsBundle\Tests\Functional\Trait\AuthenticationTrait;
use Silverback\ApiComponentsBundle\Tests\Functional\Trait\CookieTrait;

final class TwoFactorSessionQueriesTest extends FunctionalTestCase
{
    use AuthenticationTrait;
    use CookieTrait;
    use TwoFactorTrait;

    private const array REQUIRED = ['bundleConfig' => ['two_factor' => ['required_roles' => ['ROLE_CMS_ADMIN']]]];

    public function test_a_session_sent_to_set_up_reads_the_user_once_with_its_session(): void
    {
        static::bootKernel(self::REQUIRED);
        $client = static::createClient();
        self::loginWithRoles($client, ['ROLE_ADMIN']);

        QueryCountingMiddleware::reset();
        $client->request('GET', self::BASE . '/_/pages');

        self::assertResponseStatusCodeSame(403);
        self::assertSame(ProblemResponses::ENROLMENT_REQUIRED, $client->getResponse()->toArray(false)['reason']);
        self::assertCount(1, QueryCountingMiddleware::queriesOnTable('_acb_user'));
        self::assertCount(1, QueryCountingMiddleware::queriesOnTable('_acb_refresh_token'));
    }

    public function test_a_session_whose_set_up_was_skipped_reads_the_user_once_with_its_session(): void
    {
        static::bootKernel(self::REQUIRED);
        $client = static::createClient();
        self::createUser(['ROLE_ADMIN']);
        self::signIn($client);
        $client->request('POST', self::BASE . '/2fa/skip', ['headers' => ['Content-Type' => 'application/json']]);
        self::assertResponseStatusCodeSame(204);

        QueryCountingMiddleware::reset();
        $client->request('GET', self::BASE . '/_/pages');

        self::assertResponseIsSuccessful();
        self::assertCount(1, QueryCountingMiddleware::queriesOnTable('_acb_user'));
    }
}
