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

use Cwa\ApiBundle\Exception\AuditLogQueryException;

final readonly class AuditLogQuery
{
    public const int MAX_VALUES = 20;
    public const int MAX_SEARCH_LENGTH = 200;
    public const int MAX_SEARCH_WORDS = 10;

    private const array FIELDS = ['event' => 'event', 'outcome' => 'outcome', 'source' => 'source', 'actor' => 'actorId', 'target' => 'targetIri', 'clientAddress' => 'clientAddress', 'userAgent' => 'userAgent'];
    private const array ALLOWED = ['event' => AuditLog::EVENTS, 'outcome' => AuditLog::OUTCOMES, 'source' => AuditLog::SOURCES];

    public function __construct(private AuditLogReader $reader)
    {
    }

    /**
     * @param array<array-key, mixed> $query
     */
    public function filters(array $query): AuditLogFilters
    {
        $not = $query['not'] ?? [];
        if (!\is_array($not)) {
            throw new AuditLogQueryException('not', \sprintf('not takes only %s.', implode(', ', array_keys(self::FIELDS))));
        }
        foreach (array_keys($not) as $name) {
            if (!isset(self::FIELDS[$name])) {
                throw new AuditLogQueryException(\sprintf('not[%s]', $name), \sprintf('not takes only %s.', implode(', ', array_keys(self::FIELDS))));
            }
        }
        [$after, $before] = self::dates($query['createdAt'] ?? null);

        return new AuditLogFilters($this->values($query, '%s'), $this->values($not, 'not[%s]'), self::words($query), $after, $before, $this->position($query, 'upTo'), $this->position($query, 'newerThan'));
    }

    /**
     * @param array<array-key, mixed> $query
     */
    public static function integer(array $query, string $name, int $default, int $max): int
    {
        $value = self::single($query, $name) ?? (string) $default;
        if (1 !== preg_match('/\A[1-9][0-9]{0,5}\z/', $value) || (int) $value > $max) {
            throw new AuditLogQueryException($name, \sprintf('%s must be an integer from 1 to %d.', $name, $max));
        }

        return (int) $value;
    }

    /**
     * @param array<array-key, mixed> $query
     *
     * @return array<string, list<string>>
     */
    private function values(array $query, string $pattern): array
    {
        $filters = [];
        foreach (self::FIELDS as $name => $field) {
            $parameter = \sprintf($pattern, $name);
            $given = $query[$name] ?? [];
            $values = [];
            foreach (\is_array($given) ? $given : [$given] as $value) {
                $value = self::text($value, $parameter);
                if ('' !== $value) {
                    $values[] = $this->value($name, $value, $parameter);
                }
            }
            $values = array_values(array_unique($values));
            if (\count($values) > self::MAX_VALUES) {
                throw new AuditLogQueryException($parameter, \sprintf('%s takes at most %d values.', $parameter, self::MAX_VALUES));
            }
            if ([] !== $values) {
                $filters[$field] = $values;
            }
        }

        return $filters;
    }

    private function value(string $name, string $value, string $parameter): string
    {
        $allowed = self::ALLOWED[$name] ?? null;
        if (null !== $allowed && !\in_array($value, $allowed, true)) {
            throw new AuditLogQueryException($parameter, \sprintf('%s must be one of %s.', $parameter, implode(', ', $allowed)));
        }

        return 'actor' !== $name ? $value : $this->reader->userIdFromIri($value) ?? throw new AuditLogQueryException($parameter, \sprintf('%s must be the IRI of a user.', $parameter));
    }

    /**
     * @param array<array-key, mixed> $query
     *
     * @return list<string>
     */
    private static function words(array $query): array
    {
        $search = self::single($query, 'q') ?? '';
        if (mb_strlen($search) > self::MAX_SEARCH_LENGTH) {
            throw new AuditLogQueryException('q', \sprintf('q must be at most %d characters.', self::MAX_SEARCH_LENGTH));
        }
        $words = array_values(array_unique(preg_split('/\s+/u', $search, -1, \PREG_SPLIT_NO_EMPTY) ?: []));
        if (\count($words) > self::MAX_SEARCH_WORDS) {
            throw new AuditLogQueryException('q', \sprintf('q must be at most %d words.', self::MAX_SEARCH_WORDS));
        }

        return $words;
    }

    /**
     * @param array<array-key, mixed> $query
     *
     * @return array{int, string}|null
     */
    private function position(array $query, string $name): ?array
    {
        $id = self::single($query, $name);

        return null === $id ? null : $this->reader->position($id) ?? throw new AuditLogQueryException($name, \sprintf('%s must be the id of an entry in the log.', $name));
    }

    /**
     * @return array{?\DateTimeImmutable, ?\DateTimeImmutable}
     */
    private static function dates(mixed $value): array
    {
        if (null === $value || '' === $value) {
            return [null, null];
        }
        if (!\is_array($value) || [] !== array_diff(array_keys($value), ['after', 'before'])) {
            throw new AuditLogQueryException('createdAt', 'createdAt takes only after and before.');
        }

        return [self::date($value, 'after'), self::date($value, 'before')];
    }

    /**
     * @param array<array-key, mixed> $dates
     */
    private static function date(array $dates, string $bound): ?\DateTimeImmutable
    {
        $value = self::single($dates, $bound, \sprintf('createdAt[%s]', $bound));
        if (null === $value) {
            return null;
        }
        $format = str_contains($value, '.') ? 'Y-m-d\\TH:i:s.uP' : 'Y-m-d\\TH:i:sP';
        $date = 1 === preg_match('/\A\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d{1,6})?(?:Z|[+-]\d{2}:\d{2})\z/', $value) ? \DateTimeImmutable::createFromFormat('!' . $format, $value) : false;
        $errors = \DateTimeImmutable::getLastErrors();
        if (false === $date || (false !== $errors && ($errors['warning_count'] > 0 || $errors['error_count'] > 0))) {
            throw new AuditLogQueryException(\sprintf('createdAt[%s]', $bound), \sprintf('createdAt[%s] must be an RFC 3339 date and time.', $bound));
        }

        return $date;
    }

    /**
     * @param array<array-key, mixed> $values
     */
    private static function single(array $values, string $name, ?string $parameter = null): ?string
    {
        $parameter ??= $name;
        $value = $values[$name] ?? null;
        if (\is_array($value)) {
            throw new AuditLogQueryException($parameter, \sprintf('%s must be a single value.', $parameter));
        }
        $value = self::text($value ?? '', $parameter);

        return '' === $value ? null : $value;
    }

    private static function text(mixed $value, string $parameter): string
    {
        if (!\is_string($value)) {
            throw new AuditLogQueryException($parameter, \sprintf('%s must be a value or a list of values.', $parameter));
        }
        if (!mb_check_encoding($value, 'UTF-8') || str_contains($value, "\0")) {
            throw new AuditLogQueryException($parameter, \sprintf('%s must be valid text.', $parameter));
        }

        return $value;
    }
}
