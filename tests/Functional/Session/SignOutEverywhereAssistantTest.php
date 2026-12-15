<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Tests\Functional\Session;

use Silverback\ApiComponentsBundle\Helper\AuditLog\AuditLog;
use Silverback\ApiComponentsBundle\Mcp\SignIn\Connections;
use Silverback\ApiComponentsBundle\Tests\Functional\FunctionalTestCase;
use Silverback\ApiComponentsBundle\Tests\Functional\Mcp\SignInTrait;
use Silverback\ApiComponentsBundle\Tests\Functional\Trait\AuditLogTrait;
use Silverback\ApiComponentsBundle\Tests\Functional\Trait\AuthenticationTrait;
use Silverback\ApiComponentsBundle\Tests\Functional\Trait\ResourceTrait;

final class SignOutEverywhereAssistantTest extends FunctionalTestCase
{
    use AuditLogTrait;
    use AuthenticationTrait;
    use ResourceTrait;
    use SignInTrait;

    public function test_signing_out_everywhere_disconnects_every_assistant(): void
    {
        $client = self::createSignInClient();
        self::signIn($client);
        $tokens = self::connect($client);
        self::assertSame(200, self::callEndpoint($client, $tokens['access_token'])->getStatusCode());

        self::assertSame(204, $client->request('POST', '/me/sign_out_everywhere')->getStatusCode());
        $client->getKernelBrowser()->getCookieJar()->clear();

        self::assertSame(401, self::callEndpoint($client, $tokens['access_token'])->getStatusCode());
        self::assertOAuthError('invalid_grant', self::requestToken($client, ['grant_type' => 'refresh_token', 'refresh_token' => $tokens['refresh_token']]));
        $row = self::assertOneAuditRow(AuditLog::ASSISTANT_DISCONNECTED);
        self::assertSame(Connections::REASON_SIGNED_OUT_EVERYWHERE, $row['reason']);
    }
}
