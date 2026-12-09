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
use Silverback\ApiComponentsBundle\Tests\Functional\Mcp\SignInTrait;
use Silverback\ApiComponentsBundle\Tests\Functional\Trait\AuthenticationTrait;
use Silverback\ApiComponentsBundle\Tests\Functional\Trait\ResourceTrait;

final class PersonalDataExportAssistantTest extends FunctionalTestCase
{
    use AuthenticationTrait;
    use ResourceTrait;
    use SignInTrait;

    public function test_the_export_lists_assistant_connections_and_never_their_tokens(): void
    {
        $client = self::createSignInClient();
        $secret = bin2hex(random_bytes(8));
        self::signInAs($client, self::createUser(['ROLE_CMS_ADMIN'], 'new_user', 'new_user@example.com', $secret));
        $tokens = self::connect($client);

        $client->request('POST', '/me/export', ['json' => ['password' => $secret]]);

        self::assertResponseIsSuccessful();
        $export = $client->getResponse()->toArray();
        self::assertSame(['Claude'], array_column($export['assistantConnections'], 'clientName'));
        $body = (string) $client->getResponse()->getContent();
        self::assertStringNotContainsString($tokens['access_token'], $body);
        self::assertStringNotContainsString($tokens['refresh_token'], $body);
    }
}
