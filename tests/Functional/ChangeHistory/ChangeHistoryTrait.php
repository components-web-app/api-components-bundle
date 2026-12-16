<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Tests\Functional\ChangeHistory;

use ApiPlatform\Test\Client;
use Symfony\Contracts\HttpClient\ResponseInterface;

trait ChangeHistoryTrait
{
    /**
     * @param array<string, mixed> $bundleConfig
     */
    protected static function createHistoryClient(array $bundleConfig = []): Client
    {
        static::bootKernel([] === $bundleConfig ? [] : ['bundleConfig' => $bundleConfig]);

        return static::createClient();
    }

    protected static function clearHistory(): void
    {
        [$connection, $table] = static::getContainer()->get('silverback.api_components.repository.change_history_entry')->table();
        $connection->executeStatement('DELETE FROM ' . $table);
    }

    /**
     * @param array<string, string> $query
     *
     * @return list<array<string, mixed>>
     */
    protected static function historyEntries(Client $client, array $query = []): array
    {
        $response = $client->request('GET', '/_/change_history_entries' . ([] === $query ? '' : '?' . http_build_query($query)));
        self::assertSame(200, $response->getStatusCode(), $response->getContent(false));

        return $response->toArray()['entries'];
    }

    /**
     * @return list<array<string, mixed>>
     */
    protected static function entriesFor(Client $client, string $iri): array
    {
        return self::historyEntries($client, ['resource' => $iri]);
    }

    protected static function restore(Client $client, string $id): ResponseInterface
    {
        return $client->request('POST', '/_/change_history_entries/' . $id . '/restore', ['json' => []]);
    }

    protected static function previewRestore(Client $client, string $id): ResponseInterface
    {
        return $client->request('GET', '/_/change_history_entries/' . $id . '/restore');
    }

    protected static function versionBefore(string $iri): string
    {
        return self::writeEntry($iri, 'update', []);
    }

    /**
     * @param array<string, mixed> $after
     */
    protected static function writeEntry(string $iri, string $kind, array $after): string
    {
        $writer = static::getContainer()->get('silverback.api_components.change_history.writer');
        $resource = self::findByIri($iri);
        $class = self::getEntityManager()->getClassMetadata($resource::class)->getName();
        $writer->write([['resourceIri' => $iri, 'resourceId' => (string) $resource->getId(), 'resourceClass' => $class, 'kind' => $kind, 'label' => null, 'before' => [], 'after' => $after]], ['userId' => null, 'username' => null, 'agentId' => null, 'agentName' => null], false);
        [$connection, $table, $columns] = static::getContainer()->get('silverback.api_components.repository.change_history_entry')->table();

        return strtolower((string) $connection->fetchOne(\sprintf('SELECT %s FROM %s WHERE %s = ? ORDER BY %s DESC', $columns['id'], $table, $columns['resourceIri'], $columns['sequence']), [$iri]));
    }
}
