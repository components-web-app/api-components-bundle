<?php

/*
 * This file is part of the CWA API Bundle
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Cwa\ApiBundle\Helper\AuditLog;

/**
 * @phpstan-type Values array<string, list<string>>
 * @phpstan-type Position array{int, string}
 */
final readonly class AuditLogFilters
{
    /**
     * @param Values       $include   the accepted values of each entry field
     * @param Values       $exclude   the refused values of each entry field
     * @param list<string> $words     each must be in one of the searched fields
     * @param ?Position    $upTo      only this entry and older ones
     * @param ?Position    $newerThan only entries newer than this one
     */
    public function __construct(
        public array $include = [],
        public array $exclude = [],
        public array $words = [],
        public ?\DateTimeImmutable $after = null,
        public ?\DateTimeImmutable $before = null,
        public ?array $upTo = null,
        public ?array $newerThan = null,
    ) {
    }

    public function withoutIncluded(string $field): self
    {
        return new self(array_diff_key($this->include, [$field => true]), $this->exclude, $this->words, $this->after, $this->before, $this->upTo, $this->newerThan);
    }

    /**
     * @param list<string> $values
     */
    public function withIncluded(string $field, array $values): self
    {
        return new self([$field => $values] + $this->include, $this->exclude, $this->words, $this->after, $this->before, $this->upTo, $this->newerThan);
    }
}
