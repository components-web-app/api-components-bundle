<?php

/*
 * This file is part of the CWA API Bundle
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Cwa\ApiBundle\Tests\Repository\Security;

use Cwa\ApiBundle\Repository\Security\IdempotencyKeyRepository;
use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Platforms\MariaDBPlatform;
use Doctrine\DBAL\Platforms\MySQLPlatform;
use Doctrine\DBAL\Platforms\OraclePlatform;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class IdempotencyKeyRepositorySqlTest extends TestCase
{
    /**
     * @return iterable<string, array{AbstractPlatform, string}>
     */
    public static function platforms(): iterable
    {
        yield 'PostgreSQL' => [new PostgreSQLPlatform(), 'INSERT INTO t (k, v) VALUES (?, ?) ON CONFLICT (k) DO NOTHING'];
        yield 'SQLite' => [new SQLitePlatform(), 'INSERT INTO t (k, v) VALUES (?, ?) ON CONFLICT (k) DO NOTHING'];
        yield 'MySQL' => [new MySQLPlatform(), 'INSERT INTO t (k, v) VALUES (?, ?) ON DUPLICATE KEY UPDATE k = k'];
        yield 'MariaDB' => [new MariaDBPlatform(), 'INSERT INTO t (k, v) VALUES (?, ?) ON DUPLICATE KEY UPDATE k = k'];
    }

    #[DataProvider('platforms')]
    public function test_a_new_key_is_inserted_unless_one_is_stored(AbstractPlatform $platform, string $sql): void
    {
        self::assertSame($sql, IdempotencyKeyRepository::insertUnlessStoredSql($platform, 't', ['k', 'v'], 'k'));
    }

    public function test_any_other_database_is_refused(): void
    {
        $this->expectExceptionObject(new \LogicException('Idempotency keys cannot be stored on ' . OraclePlatform::class . '.'));

        IdempotencyKeyRepository::insertUnlessStoredSql(new OraclePlatform(), 't', ['k'], 'k');
    }
}
