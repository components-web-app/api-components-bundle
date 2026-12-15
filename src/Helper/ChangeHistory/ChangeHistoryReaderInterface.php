<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Helper\ChangeHistory;

interface ChangeHistoryReaderInterface
{
    /**
     * @return array{totalItems: int, entries: list<array<string, mixed>>}
     */
    public function list(?string $resource, ?string $userIri, ?string $kind, int $page, ?string $q = null, ?\DateTimeImmutable $after = null, ?\DateTimeImmutable $before = null): array;

    /**
     * @return array<string, mixed>|null
     */
    public function find(string $id, bool $unfiltered = false): ?array;

    /**
     * @return array<string, mixed>|null
     */
    public function latest(string $iri): ?array;

    /**
     * @param list<string> $fields
     *
     * @return array<string, mixed>
     */
    public function versionAt(string $iri, ?string $resourceId, int $sequence, string $id, array $fields): array;
}
