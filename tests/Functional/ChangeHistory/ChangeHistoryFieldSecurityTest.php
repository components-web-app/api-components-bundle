<?php

/*
 * This file is part of the CWA API Bundle
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Cwa\ApiBundle\Tests\Functional\ChangeHistory;

use Cwa\ApiBundle\Tests\Functional\FunctionalTestCase;
use Cwa\ApiBundle\Tests\Functional\TestBundle\Entity\DummyHtmlContent;
use Cwa\ApiBundle\Tests\Functional\TestBundle\Entity\DummyPublishableWithSecurityGroups;
use Cwa\ApiBundle\Tests\Functional\Trait\ApiRequestTrait;
use Cwa\ApiBundle\Tests\Functional\Trait\AuthenticationTrait;
use Cwa\ApiBundle\Tests\Functional\Trait\ResourceTrait;
use Cwa\ApiBundle\Tests\Functional\Trait\SiteTrait;

final class ChangeHistoryFieldSecurityTest extends FunctionalTestCase
{
    use ApiRequestTrait;
    use AuthenticationTrait;
    use ChangeHistoryTrait;
    use ResourceTrait;
    use SiteTrait;

    public function test_a_field_is_shown_and_restored_only_for_a_reader_its_own_security_grants(): void
    {
        $client = self::createHistoryClient(['publishable' => ['permission' => "is_granted('ROLE_PUBLISHER')"], 'change_history' => ['max_age_days' => 45]]);
        $route = self::iriOf(self::createRoutedPageWithComponent('/secured')['route']);
        self::setRouteLiveAt('/secured', null);
        self::clearHistory();
        static::rebootKernel();
        $past = gmdate(\DATE_ATOM, time() - 3600);
        self::loginWithRoles($client, ['ROLE_CMS_ADMIN', 'ROLE_PUBLISHER'], 'admin', 'admin@example.com');
        self::requestJsonLd($client, 'PATCH', $route, ['name' => 'first-name']);
        self::assertResponseIsSuccessful();
        self::requestJsonLd($client, 'PATCH', $route, ['name' => 'secured-renamed', 'liveAt' => $past]);
        self::assertResponseIsSuccessful();
        $admin = $client->getKernelBrowser()->getCookieJar()->get('api_components');

        self::loginWithRoles($client, ['ROLE_PUBLISHER'], 'publisher', 'publisher@example.com');
        [$publish, $first] = self::entriesFor($client, $route);
        self::assertSame(['publish', ['name' => 'first-name'], ['name' => 'secured-renamed'], true], [$publish['kind'], $publish['before'], $publish['after'], $publish['canRestore']]);
        self::assertSame([$publish['before'], $publish['after']], [($read = $client->request('GET', $publish['@id'])->toArray())['before'], $read['after']]);
        $list = $client->request('GET', '/_/change_history_entries?values=false&resource=' . urlencode($route))->toArray();
        self::assertSame([45, [['name'], ['name']]], [$list['maxAgeDays'], array_column($list['entries'], 'fields')]);
        self::assertSame(['name' => ['now' => 'secured-renamed', 'restored' => 'first-name']], self::previewRestore($client, $first['id'])->toArray()['changes']);
        self::assertSame(200, self::restore($client, $first['id'])->getStatusCode());
        self::assertSame(['first-name', $past], [self::routeAt('/secured')->getName(), self::routeAt('/secured')->getLiveAt()?->setTimezone(new \DateTimeZone('UTC'))->format(\DATE_ATOM)]);

        $client->getKernelBrowser()->getCookieJar()->set($admin);
        self::assertContains('liveAt', $client->request('GET', '/_/change_history_entries?values=false&kind=publish&resource=' . urlencode($route))->toArray()['entries'][0]['fields']);
        self::assertSame(['liveAt' => ['now' => $past, 'restored' => null]], self::previewRestore($client, $first['id'])->toArray()['changes']);
        self::assertSame(200, self::restore($client, $first['id'])->getStatusCode());
        self::assertSame(['first-name', null], [self::routeAt('/secured')->getName(), self::routeAt('/secured')->getLiveAt()]);
    }

    public function test_an_entry_is_listed_read_and_restored_only_by_a_reader_granted_its_own_class_publishable_permission(): void
    {
        $client = self::createHistoryClient(['publishable' => ['permission' => "is_granted('ROLE_PUBLISHER')"]]);
        $writer = static::getContainer()->get('cwa_api.change_history.writer');
        $author = ['userId' => null, 'username' => null, 'agentId' => null, 'agentName' => null];
        foreach ([DummyHtmlContent::class => '/component/dummy_html_contents/x', DummyPublishableWithSecurityGroups::class => '/component/dummy_publishable_with_security_groups/x'] as $class => $iri) {
            $writer->write([['resourceIri' => $iri, 'resourceClass' => $class, 'kind' => 'update', 'label' => null, 'before' => ['reference' => 'a'], 'after' => ['reference' => 'b']]], $author, false);
        }
        static::rebootKernel();

        self::loginWithRoles($client, ['ROLE_PUBLISHER'], 'publisher', 'publisher@example.com');
        $response = $client->request('GET', '/_/change_history_entries')->toArray();
        self::assertSame([1, ['/component/dummy_html_contents/x']], [$response['totalItems'], array_column($response['entries'], 'resource')]);
        $hidden = self::entryId('/component/dummy_publishable_with_security_groups/x');
        self::assertSame(404, $client->request('GET', '/_/change_history_entries/' . $hidden)->getStatusCode());
        self::assertSame(404, self::restore($client, $hidden)->getStatusCode());
        self::assertSame(404, self::previewRestore($client, $hidden)->getStatusCode());

        self::loginWithRoles($client, ['ROLE_PUBLISHER', 'ROLE_USER'], 'user_publisher', 'user.publisher@example.com');
        self::assertSame(2, $client->request('GET', '/_/change_history_entries')->toArray()['totalItems']);
        self::assertSame(200, $client->request('GET', '/_/change_history_entries/' . $hidden)->getStatusCode());
    }

    private static function entryId(string $iri): string
    {
        [$connection, $table, $columns] = static::getContainer()->get('cwa_api.repository.change_history_entry')->table();

        return strtolower((string) $connection->fetchOne(\sprintf('SELECT %s FROM %s WHERE %s = ?', $columns['id'], $table, $columns['resourceIri']), [$iri]));
    }
}
