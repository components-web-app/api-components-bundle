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

final readonly class AuditLogCsv
{
    private const string BYTE_ORDER_MARK = "\u{FEFF}";
    private const array COLUMNS = ['id', 'createdAt', 'event', 'outcome', 'reason', 'source', 'actor', 'actorIri', 'assistant', 'targetType', 'target', 'targetIri', 'clientAddress', 'userAgent', 'impersonatedBy', 'attemptFingerprint'];
    private const array FORMULA_STARTS = ['=', '+', '-', '@', "\t", "\r", "\n", '＝', '＋', '－', '＠'];

    public function __construct(
        private AuditLogReader $reader,
        private int $limit = AuditLogReader::EXPORT_LIMIT,
    ) {
    }

    public function create(AuditLogFilters $filters): AuditLogCsvFile
    {
        $file = fopen('php://temp', 'w+') ?: throw new \RuntimeException('The security log could not be exported: no temporary file could be opened.');
        fwrite($file, self::BYTE_ORDER_MARK);
        self::write($file, self::COLUMNS);
        $count = 0;
        $truncated = false;
        foreach ($this->reader->newest($filters, $this->limit + 1) as $entry) {
            if ($count === $this->limit) {
                self::write($file, [\sprintf('Cut short: only the newest %d entries are in this file. Use the filters to export the others.', $this->limit)]);
                $truncated = true;
                break;
            }
            self::write($file, [
                $entry['id'],
                $entry['createdAt'],
                $entry['event'],
                $entry['outcome'],
                $entry['reason'],
                $entry['source'],
                $entry['actor']['username'] ?? null,
                $entry['actor']['@id'] ?? null,
                $entry['assistant']['name'] ?? null,
                $entry['target']['type'] ?? null,
                $entry['target']['label'] ?? null,
                $entry['target']['@id'] ?? null,
                $entry['clientAddress'],
                $entry['userAgent'],
                $entry['impersonatedBy']['label'] ?? null,
                $entry['attemptFingerprint'],
            ]);
            ++$count;
        }
        rewind($file);
        $content = (string) stream_get_contents($file);
        fclose($file);

        return new AuditLogCsvFile($content, $count, $truncated);
    }

    /**
     * @param resource      $file
     * @param list<?string> $cells
     */
    private static function write($file, array $cells): void
    {
        if (false === fputcsv($file, array_map(self::cell(...), $cells), ',', '"', '', "\r\n")) {
            throw new \RuntimeException('The security log could not be exported: its temporary file could not be written.');
        }
    }

    private static function cell(?string $value): string
    {
        $value ??= '';

        return array_any(self::FORMULA_STARTS, static fn (string $start): bool => str_starts_with($value, $start)) ? "'" . $value : $value;
    }
}
