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

use Silverback\ApiComponentsBundle\Helper\Realtime\LastWriteResolver;
use Silverback\ApiComponentsBundle\Tests\Functional\ChangeHistory\ChangeHistoryTrait;
use Silverback\ApiComponentsBundle\Tests\Functional\FunctionalTestCase;
use Silverback\ApiComponentsBundle\Tests\Functional\TestBundle\Entity\DummyPublishableComponent;
use Silverback\ApiComponentsBundle\Tests\Functional\TestBundle\Stub\HubStub;
use Silverback\ApiComponentsBundle\Tests\Functional\Trait\ApiRequestTrait;
use Silverback\ApiComponentsBundle\Tests\Functional\Trait\AuthenticationTrait;
use Silverback\ApiComponentsBundle\Tests\Functional\Trait\MercureTrait;
use Silverback\ApiComponentsBundle\Tests\Functional\Trait\SiteTrait;

final class MercureRestoreLastWriteTest extends FunctionalTestCase
{
    use ApiRequestTrait;
    use AuthenticationTrait;
    use ChangeHistoryTrait;
    use MercureTrait;
    use SiteTrait;

    private const string CLIENT_ID = '0b9f7a3e-2c4d-4e5f-8a6b-7c8d9e0f1a2b';

    public function test_a_restore_carrying_a_client_id_echoes_it_in_the_private_update_of_the_restored_draft(): void
    {
        $client = self::createHistoryClient();
        self::loginAsAdmin($client);
        $component = self::iriOf(self::createRoutedPageWithComponent('/restore-echo', new DummyPublishableComponent())['component']);
        self::clearHistory();
        static::rebootKernel();
        self::requestJsonLd($client, 'PATCH', $component, ['reference' => 'first']);
        $first = self::entriesFor($client, $component)[0];
        $admin = self::loginWithRoles($client, ['ROLE_ADMIN'], 'someone_else', 'else@example.com');
        self::requestJsonLd($client, 'PATCH', $component, ['reference' => 'second']);
        HubStub::clearPublished();

        $response = $client->request('POST', '/_/change_history_entries/' . $first['id'] . '/restore', ['json' => [], 'headers' => [LastWriteResolver::HEADER => self::CLIENT_ID]]);

        self::assertSame(200, $response->getStatusCode(), $response->getContent(false));
        $private = self::mercureUpdateData(self::mercureUpdateFor($component, true));
        self::assertSame(['clientId' => self::CLIENT_ID, 'userId' => self::iriOf($admin)], array_intersect_key($private['_metadata']['lastWrite'] ?? [], ['clientId' => true, 'userId' => true]));
        self::assertSame('first', $private['reference'] ?? null);
        self::assertNoPublicMercureUpdateContains(self::CLIENT_ID);
    }
}
