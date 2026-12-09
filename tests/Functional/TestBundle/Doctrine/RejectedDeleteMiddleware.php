<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Tests\Functional\TestBundle\Doctrine;

use Doctrine\DBAL\Driver;
use Doctrine\DBAL\Driver\Connection;
use Doctrine\DBAL\Driver\Middleware;
use Doctrine\DBAL\Driver\Middleware\AbstractConnectionMiddleware;
use Doctrine\DBAL\Driver\Middleware\AbstractDriverMiddleware;
use Doctrine\DBAL\Driver\Result;
use Doctrine\DBAL\Driver\Statement;

final class RejectedDeleteMiddleware implements Middleware
{
    public const MESSAGE = 'rejected-delete-test-double: the database refused the delete';

    public const INSERT_MESSAGE = 'rejected-insert-test-double: the database refused the insert';

    private static bool $rejectDeletes = false;
    private static ?string $rejectInsertsInto = null;

    public static function setRejectDeletes(bool $rejectDeletes): void
    {
        self::$rejectDeletes = $rejectDeletes;
    }

    public static function setRejectInsertsInto(?string $table): void
    {
        self::$rejectInsertsInto = $table;
    }

    public static function throwWhenRejected(string $sql): void
    {
        $statement = strtoupper(ltrim($sql));
        if (self::$rejectDeletes && str_starts_with($statement, 'DELETE')) {
            throw new RejectedDeleteException(self::MESSAGE);
        }
        if (null !== self::$rejectInsertsInto && str_starts_with($statement, 'INSERT INTO ' . strtoupper(self::$rejectInsertsInto) . ' ')) {
            throw new RejectedDeleteException(self::INSERT_MESSAGE);
        }
    }

    public function wrap(Driver $driver): Driver
    {
        return new class($driver) extends AbstractDriverMiddleware {
            public function connect(array $params): Connection
            {
                return new class(parent::connect($params)) extends AbstractConnectionMiddleware {
                    public function prepare(string $sql): Statement
                    {
                        RejectedDeleteMiddleware::throwWhenRejected($sql);

                        return parent::prepare($sql);
                    }

                    public function query(string $sql): Result
                    {
                        RejectedDeleteMiddleware::throwWhenRejected($sql);

                        return parent::query($sql);
                    }

                    public function exec(string $sql): int|string
                    {
                        RejectedDeleteMiddleware::throwWhenRejected($sql);

                        return parent::exec($sql);
                    }
                };
            }
        };
    }
}
